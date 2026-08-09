<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Dataset;

/**
 * A deterministic SHA-256 fingerprint of a dataset's *content* — two
 * datasets (or the same dataset re-fingerprinted later) hash identically
 * if and only if their contracts' fingerprint-relevant fields are the same
 * set, regardless of row insertion order, id values, or when the
 * fingerprint was computed. Used by App\Services\DatasetDatasheetGenerator
 * and (Phase 1 batch 4) App\Services\DatasetReleaseService as a content
 * identity that survives re-export.
 *
 * Deliberately excludes anything administrative or environment-specific:
 * generated_at/timestamps, on-disk paths, export logs, UI status, release
 * package paths. Only genuinely content-defining columns are hashed (see
 * FINGERPRINT_FIELDS).
 */
class DatasetFingerprintService
{
    /**
     * @var list<string>
     */
    private const FINGERPRINT_FIELDS = [
        'address', 'source_hash', 'bytecode_hash', 'compiler_version',
        'license', 'creation_tx_hash', 'creation_block', 'creator_address',
    ];

    /**
     * Streams contracts in a fixed chunk size ordered by lower(address)
     * then id (a stable tie-breaker for two contracts that could ever share
     * a normalized address) — a bounded number of queries regardless of how
     * many contracts the dataset has, never one query per contract.
     */
    public function calculate(Dataset $dataset): string
    {
        $records = [];

        Contract::query()
            ->where('dataset_id', $dataset->id)
            ->selectRaw('LOWER(address) as normalized_address')
            ->addSelect(self::FINGERPRINT_FIELDS)
            ->orderBy('normalized_address')
            ->orderBy('id')
            ->chunk(500, function ($rows) use (&$records) {
                foreach ($rows as $row) {
                    $records[] = $this->canonicalRecord($row);
                }
            });

        return hash('sha256', $this->canonicalJson($records));
    }

    /**
     * @return array<string, mixed>
     */
    private function canonicalRecord(Contract $row): array
    {
        $record = [
            'address' => strtolower((string) $row->address),
            'source_hash' => $row->source_hash,
            'bytecode_hash' => $row->bytecode_hash,
            'compiler_version' => $row->compiler_version,
            'license' => $row->license,
            'creation_tx_hash' => $row->creation_tx_hash,
            'creation_block' => $row->creation_block,
            'creator_address' => $row->creator_address !== null ? strtolower((string) $row->creator_address) : null,
        ];

        ksort($record);

        return $record;
    }

    /**
     * Compact, key-sorted, ASCII-only JSON (matches
     * collect_etherscan.py's own canonical-hashing convention: sort_keys +
     * ensure_ascii — see canonical_source_hash()/canonical_bytecode_hash())
     * so the same logical content always serializes to exactly the same
     * bytes regardless of PHP array order or platform Unicode handling.
     *
     * @param  list<array<string, mixed>>  $records
     */
    private function canonicalJson(array $records): string
    {
        return (string) json_encode($records);
    }
}
