<?php

namespace App\Services\Imports;

use App\Models\ImportSessionContract;
use App\Support\ContractMetadataFields;

/**
 * Classifies every candidate contract record — in the deterministic order
 * ImportRecordCollector produced — into exactly one final preview-time
 * status (section 7). Checks run in this fixed priority order per record:
 * invalid address → duplicate address within this ZIP → duplicate address
 * already in the database (any prior Dataset) → duplicate source_hash
 * within this ZIP → duplicate source_hash already in the database →
 * duplicate bytecode_hash within this ZIP → duplicate bytecode_hash
 * already in the database → missing Solidity sources → missing/invalid ABI
 * → missing bytecode → otherwise valid (pending_next_batch, ready for a
 * future batch import).
 *
 * The "already in the database" checks are what make duplicate detection
 * global instead of session-local: a contract already collected in *any*
 * earlier Dataset (from a previous ZIP import or a real Etherscan
 * collection run) is never re-imported, even from a completely different
 * ZIP file. See App\Services\Imports\GlobalContractDuplicateIndex — the
 * three lookup maps this class receives are built once per preview run
 * with a single bulk query each, never once per candidate contract.
 *
 * Nothing here touches the database or the filesystem outside of reading
 * files already safely extracted under $stagingRoot by DatasetZipInspector
 * — this class only ever returns plain arrays for the caller
 * (ImportSessionPreviewService) to bulk-insert.
 */
class ImportSessionClassifier
{
    private const ADDRESS_PATTERN = '/^0x[a-f0-9]{40}$/';

    /**
     * Record metadata fields safe to carry forward into `details` for a
     * still-pending contract (no filesystem paths among them) — read back
     * by ImportSessionBatchService at actual batch-import time, since
     * import_session_contracts itself only stores address/hashes.
     *
     * @var list<string>
     */
    private const CARRIED_METADATA_FIELDS = [
        'contract_name', 'category', 'network', 'compiler_version', 'license',
        'creation_block', 'creation_tx_hash', 'creator_address',
    ];

    public function __construct(private readonly ContractFileDiscovery $files)
    {
    }

    /**
     * @param  list<array<string, mixed>>  $rawRecords
     * @param  array{by_address?: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>, by_source_hash?: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>, by_bytecode_hash?: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>}  $globalIndex
     * @return list<array{sequence_index: int, address: string, source_hash: ?string, bytecode_hash: ?string, status: string, reason: ?string, details: ?string}>
     */
    public function classify(array $rawRecords, string $stagingRoot, array $globalIndex = []): array
    {
        $byAddress = $globalIndex['by_address'] ?? [];
        $bySourceHash = $globalIndex['by_source_hash'] ?? [];
        $byBytecodeHash = $globalIndex['by_bytecode_hash'] ?? [];

        $rows = [];
        $seenAddresses = [];
        $seenSourceHashes = [];
        $seenBytecodeHashes = [];

        foreach (array_values($rawRecords) as $index => $record) {
            $rawAddress = strtolower(trim((string) ($record['address'] ?? '')));
            $sourceHash = $this->stringOrNull($record['source_hash'] ?? null);
            $bytecodeHash = $this->stringOrNull($record['bytecode_hash'] ?? null);

            if (preg_match(self::ADDRESS_PATTERN, $rawAddress) !== 1) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_INVALID_ADDRESS, 'invalid_address_format');

                continue;
            }

            if (isset($seenAddresses[$rawAddress])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_ADDRESS, 'duplicate_address_in_zip');

                continue;
            }

            if (isset($byAddress[$rawAddress])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_ADDRESS, 'duplicate_address_in_database', null, $this->duplicateDetails($byAddress[$rawAddress]));

                continue;
            }

            $seenAddresses[$rawAddress] = true;

            if ($sourceHash !== null && isset($seenSourceHashes[$sourceHash])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_SOURCE_HASH, 'duplicate_source_hash_in_zip');

                continue;
            }

            if ($sourceHash !== null && isset($bySourceHash[$sourceHash])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_SOURCE_HASH, 'duplicate_source_hash_in_database', null, $this->duplicateDetails($bySourceHash[$sourceHash]));

                continue;
            }

            if ($bytecodeHash !== null && isset($seenBytecodeHashes[$bytecodeHash])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_BYTECODE_HASH, 'duplicate_bytecode_hash_in_zip');

                continue;
            }

            if ($bytecodeHash !== null && isset($byBytecodeHash[$bytecodeHash])) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_DUPLICATE_BYTECODE_HASH, 'duplicate_bytecode_hash_in_database', null, $this->duplicateDetails($byBytecodeHash[$bytecodeHash]));

                continue;
            }

            if ($sourceHash !== null) {
                $seenSourceHashes[$sourceHash] = true;
            }

            if ($bytecodeHash !== null) {
                $seenBytecodeHashes[$bytecodeHash] = true;
            }

            if ($this->files->sourceFiles($stagingRoot, $rawAddress) === []) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_MISSING_SOLIDITY, 'no_solidity_files_found');

                continue;
            }

            if (! $this->files->abiIsValidJson($stagingRoot, $rawAddress)) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_INVALID_OR_MISSING_ABI, 'abi_missing_or_invalid');

                continue;
            }

            if ($this->files->bytecodeFile($stagingRoot, $rawAddress) === null) {
                $rows[] = $this->row($index, $rawAddress, $sourceHash, $bytecodeHash, ImportSessionContract::STATUS_INVALID_OR_MISSING_BYTECODE, 'bytecode_missing');

                continue;
            }

            $rows[] = $this->row(
                $index,
                $rawAddress,
                $sourceHash,
                $bytecodeHash,
                ImportSessionContract::STATUS_PENDING_NEXT_BATCH,
                null,
                $this->safeMetadata($record)
            );
        }

        return $rows;
    }

    private function row(
        int $sequenceIndex,
        string $address,
        ?string $sourceHash,
        ?string $bytecodeHash,
        string $status,
        ?string $reason,
        ?array $metadata = null,
        ?array $duplicateInfo = null
    ): array {
        $details = $duplicateInfo ?? $metadata;

        return [
            'sequence_index' => $sequenceIndex,
            'address' => $address,
            'source_hash' => $sourceHash,
            'bytecode_hash' => $bytecodeHash,
            'status' => $status,
            'reason' => $reason,
            'details' => $details !== null ? json_encode($details, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) : null,
        ];
    }

    /**
     * Structured (never pre-formatted/translated) info about which
     * already-existing Dataset a globally-duplicate candidate collides
     * with — read back by ImportSessionReportWriter to build a localized
     * "already exists in Dataset #X — name (Batch Y)" line.
     *
     * @param  array{dataset_id:int,dataset_name:string,batch_number:?int}  $info
     * @return array<string, mixed>
     */
    private function duplicateDetails(array $info): array
    {
        return [
            'existing_dataset_id' => $info['dataset_id'],
            'existing_dataset_name' => $info['dataset_name'],
            'existing_batch_number' => $info['batch_number'],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function safeMetadata(array $record): array
    {
        $metadata = [];

        foreach (self::CARRIED_METADATA_FIELDS as $field) {
            $metadata[$field] = $this->stringOrNull($record[$field] ?? null);
        }

        // Normalized (alias-resolved, validated) here rather than carried
        // as a raw string like the fields above — DatasetBatchPopulator
        // writes these straight back into a fresh dataset.json, which
        // ContractImportService then re-reads through the very same
        // App\Support\ContractMetadataFields::extract(), so normalizing
        // once at classification time is equivalent and avoids a second,
        // slightly different parsing pass later.
        return array_merge($metadata, ContractMetadataFields::extract($record));
    }

    private function stringOrNull(mixed $value): ?string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return null;
        }

        $trimmed = trim((string) $value);

        return $trimmed === '' ? null : $trimmed;
    }
}
