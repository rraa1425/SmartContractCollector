<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Dataset;
use App\Support\ContractMetadataFields;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;

/**
 * Imports the per-contract records collect_etherscan.py writes to
 * dataset.json into the `contracts` table, once RunCollectorJob has
 * confirmed the collector process exited successfully.
 *
 * Before this existed, RunCollectorJob only mirrored aggregate counters
 * (contracts_count/accepted_count, read from quality_report.json) onto the
 * dataset row — the individual contracts were never inserted anywhere, so
 * any view that queries the `contracts` table (e.g. the results page)
 * stayed empty even for a dataset that genuinely completed with accepted
 * contracts on disk.
 */
class ContractImportService
{
    /**
     * Read dataset.json (+ verification_report.json for a real,
     * report-derived verification_status) from $outputPath and upsert one
     * `contracts` row per record, keyed on (dataset_id, address) so
     * re-running the import — e.g. a retried collection — never creates
     * duplicate rows. Returns the number of records processed. A missing
     * or unreadable dataset.json is a Collector-output problem, not
     * something to fabricate rows for, so this returns 0 without touching
     * the database.
     */
    public function import(Dataset $dataset, string $outputPath): int
    {
        $records = $this->readJsonArray($outputPath.'/dataset.json');

        if ($records === null) {
            return 0;
        }

        $flaggedAddresses = $this->flaggedAddresses($outputPath);
        $imported = 0;

        DB::transaction(function () use ($dataset, $records, $flaggedAddresses, &$imported) {
            foreach ($records as $record) {
                if (! is_array($record) || ! isset($record['address'])) {
                    continue;
                }

                $address = strtolower((string) $record['address']);
                $metadataFields = ContractMetadataFields::extract($record);

                Contract::query()->updateOrCreate(
                    [
                        'dataset_id' => $dataset->id,
                        'address' => $address,
                    ],
                    [
                        'contract_name' => $record['contract_name'] ?? null,
                        'category' => $record['category'] ?? null,
                        'network' => $record['network'] ?? null,
                        'compiler_version' => $record['compiler_version'] ?? null,
                        'license' => $record['license'] ?? null,
                        'source_hash' => $record['source_hash'] ?? null,
                        'bytecode_hash' => $record['bytecode_hash'] ?? null,
                        'verification_status' => in_array($address, $flaggedAddresses, true)
                            ? 'Needs Review'
                            : 'Ready',
                        'source_files' => $record['source_files'] ?? null,
                        'bytecode_file' => $record['bytecode_file'] ?? null,
                        'abi_file' => $record['abi_file'] ?? null,
                        'creation_block' => $record['creation_block'] ?? null,
                        'creation_tx_hash' => $record['creation_tx_hash'] ?? null,
                        'creator_address' => isset($record['creator_address'])
                            ? strtolower((string) $record['creator_address'])
                            : null,
                        'collected_at_utc' => $record['collected_at_utc'] ?? null,
                        'balance_wei' => $metadataFields['balance_wei'],
                        'transaction_count' => $metadataFields['transaction_count'],
                        'creation_date_utc' => $metadataFields['creation_date_utc'],
                        'optimization_used' => $metadataFields['optimization_used'],
                        'proxy_status' => $metadataFields['proxy_status'],
                        'implementation_address' => $metadataFields['implementation_address'],
                    ]
                );

                $imported++;
            }
        });

        return $imported;
    }

    /**
     * Lowercased addresses that verification_report.json flags as
     * duplicated or missing a required file — matches the exact vocabulary
     * ("Ready" / "Needs Review") collect_etherscan.py itself uses for the
     * dataset-level status, instead of inventing new terminology. An
     * address not in this list is "Ready". Returns an empty list (every
     * address treated as "Ready") if the report is missing/unreadable —
     * this method never blocks the import, only labels it.
     */
    private function flaggedAddresses(string $outputPath): array
    {
        $report = $this->readJsonArray($outputPath.'/verification_report.json', assoc: true);

        if ($report === null) {
            return [];
        }

        $flagged = array_merge(
            $report['duplicate_contract_addresses'] ?? [],
            $report['missing_solidity_files'] ?? [],
            $report['missing_or_invalid_abi'] ?? [],
            $report['missing_bytecode_files'] ?? []
        );

        return array_map(static fn ($address) => strtolower((string) $address), $flagged);
    }

    /**
     * Read and decode a JSON file, returning null (never an exception) if
     * it does not exist, cannot be read, or is not valid JSON — the caller
     * treats that as "nothing to import/flag", never as a reason to write
     * placeholder data.
     */
    private function readJsonArray(string $path, bool $assoc = true): ?array
    {
        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), $assoc);

        return is_array($decoded) ? $decoded : null;
    }
}
