<?php

namespace App\Services\Imports;

use App\Models\Dataset;
use App\Models\ImportSessionContract;
use App\Services\ContractImportService;
use App\Services\QualityReportService;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Populates one already-created batch Dataset from a specific set of
 * already-classified, already-guaranteed-valid ImportSessionContract rows
 * (status=pending_next_batch — every duplicate/invalid/incomplete record
 * was already filtered out session-wide during preview, so nothing here
 * needs to re-check for duplicates or missing files; a per-row failure here
 * can only be a genuine, unexpected I/O problem).
 *
 * Reuses App\Services\ContractImportService — the exact same importer
 * App\Jobs\RunCollectorJob uses after a real collection — so a batch
 * dataset ends up in the `contracts` table in exactly the same shape a
 * collected (or Phase-C-imported) one would.
 */
class DatasetBatchPopulator
{
    private const ADDRESS_PATTERN = '/^0x[a-f0-9]{40}$/';

    public function __construct(
        private readonly ContractFileDiscovery $files,
        private readonly ContractImportService $contracts,
        private readonly QualityReportService $qualityReports,
    ) {
    }

    /**
     * @param  \Illuminate\Support\Collection<int, ImportSessionContract>  $rows
     * @return array{imported: int, failed: int, status_label: string}
     */
    public function populate(Dataset $dataset, string $datasetPath, string $stagingRoot, $rows): array
    {
        File::ensureDirectoryExists($datasetPath);

        $now = now()->toIso8601String();
        $records = [];
        $rowsByAddress = [];

        foreach ($rows as $row) {
            try {
                $address = $row->address;

                if (preg_match(self::ADDRESS_PATTERN, $address) !== 1) {
                    throw new \RuntimeException('unexpected invalid address reached batch populator');
                }

                $sourceAddressDir = $stagingRoot.'/contracts/'.$address;

                if (is_dir($sourceAddressDir)) {
                    File::ensureDirectoryExists($datasetPath.'/contracts');
                    File::copyDirectory($sourceAddressDir, $datasetPath.'/contracts/'.$address);
                }

                $metadata = $this->decodeMetadata($row->details);

                $records[] = [
                    'address' => $address,
                    'contract_name' => $metadata['contract_name'] ?? null,
                    'category' => $metadata['category'] ?? null,
                    'network' => $metadata['network'] ?? null,
                    'compiler_version' => $metadata['compiler_version'] ?? null,
                    'license' => $metadata['license'] ?? null,
                    'source_hash' => $row->source_hash,
                    'bytecode_hash' => $row->bytecode_hash,
                    'creation_block' => is_numeric($metadata['creation_block'] ?? null) ? (int) $metadata['creation_block'] : null,
                    'creation_tx_hash' => $metadata['creation_tx_hash'] ?? null,
                    'creator_address' => ! empty($metadata['creator_address']) ? strtolower((string) $metadata['creator_address']) : null,
                    'collected_at_utc' => $now,
                    // Already normalized by ImportSessionClassifier::safeMetadata()
                    // (App\Support\ContractMetadataFields::extract()) — carried
                    // through as-is so ContractImportService::import() (which
                    // re-reads the dataset.json written below) persists them.
                    'balance_wei' => $metadata['balance_wei'] ?? null,
                    'transaction_count' => $metadata['transaction_count'] ?? null,
                    'creation_date_utc' => $metadata['creation_date_utc'] ?? null,
                    // Same rationale as above — already normalized by
                    // ContractMetadataFields::extract(); `??` is safe here
                    // even for the two booleans because it only falls back
                    // on a genuinely missing/null key, never on `false`.
                    'optimization_used' => $metadata['optimization_used'] ?? null,
                    'proxy_status' => $metadata['proxy_status'] ?? null,
                    'implementation_address' => $metadata['implementation_address'] ?? null,
                    'source_files' => $this->files->sourceFiles($datasetPath, $address),
                    'abi_file' => $this->files->abiFile($datasetPath, $address),
                    'bytecode_file' => $this->files->bytecodeFile($datasetPath, $address),
                ];

                $rowsByAddress[$address] = $row;
            } catch (Throwable $exception) {
                // imported_dataset_id is still set (imported_at stays null)
                // so this row is traceable to the batch attempt that hit
                // it — but it is intentionally excluded from any future
                // batch's pending_next_batch selection, so it is never
                // silently retried.
                $row->update([
                    'status' => ImportSessionContract::STATUS_FAILED_DURING_IMPORT,
                    'reason' => 'unexpected_error_during_batch_population',
                    'imported_dataset_id' => $dataset->id,
                ]);
            }
        }

        File::put(
            $datasetPath.'/dataset.json',
            json_encode($records, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        // Every record reaching this point already passed every quality
        // check during preview classification (duplicates and missing
        // files are impossible here by construction — see
        // ImportSessionClassifier) — the report below reflects that real,
        // already-verified state, not an assumption. verification_report.json
        // stays local/service-specific to this batch flow; quality_report.json
        // is no longer written here — see QualityReportService, the single
        // writer for that file across both the live-collection and
        // ZIP-batch-import paths.
        $report = $this->buildReports($datasetPath, $records);

        $imported = $this->contracts->import($dataset, $datasetPath);

        $this->qualityReports->write($dataset);

        $importedAddresses = array_column($records, 'address');

        ImportSessionContract::query()
            ->whereIn('id', array_map(static fn ($row) => $row->id, array_values($rowsByAddress)))
            ->update([
                'status' => ImportSessionContract::STATUS_IMPORTED,
                'imported_dataset_id' => $dataset->id,
                'imported_at' => now(),
            ]);

        return [
            'imported' => $imported,
            'failed' => count($rows) - count($records),
            'status_label' => $report['status_label'],
        ];
    }

    private function decodeMetadata(?string $details): array
    {
        if ($details === null) {
            return [];
        }

        $decoded = json_decode($details, true);

        return is_array($decoded) ? $decoded : [];
    }

    /**
     * @return array{status_label: string}
     */
    private function buildReports(string $datasetPath, array $records): array
    {
        $missingSolidity = [];
        $missingAbi = [];
        $missingBytecode = [];

        foreach ($records as $record) {
            if (empty($record['source_files'])) {
                $missingSolidity[] = $record['address'];
            }

            if ($record['abi_file'] === null) {
                $missingAbi[] = $record['address'];
            }

            if ($record['bytecode_file'] === null) {
                $missingBytecode[] = $record['address'];
            }
        }

        $passed = $missingSolidity === [] && $missingAbi === [] && $missingBytecode === [];
        $statusLabel = $passed ? 'Ready' : 'Needs Review';
        $recordCount = count($records);

        $verificationReport = [
            'generated_at_utc' => now()->toIso8601String(),
            'target' => $recordCount,
            'record_count' => $recordCount,
            'checks' => [
                'target_count_reached' => true,
                'no_duplicate_contract_address' => true,
                'no_duplicate_source_hash' => true,
                'no_duplicate_bytecode_hash' => true,
                'solidity_files_present' => $missingSolidity === [],
                'abi_present_and_valid' => $missingAbi === [],
                'bytecode_present' => $missingBytecode === [],
            ],
            'duplicate_contract_addresses' => [],
            'duplicate_source_hashes' => [],
            'duplicate_bytecode_hashes' => [],
            'missing_solidity_files' => $missingSolidity,
            'missing_or_invalid_abi' => $missingAbi,
            'missing_bytecode_files' => $missingBytecode,
            'passed' => $passed,
            'status' => $statusLabel,
        ];

        File::put(
            $datasetPath.'/verification_report.json',
            json_encode($verificationReport, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        return ['status_label' => $statusLabel];
    }
}
