<?php

namespace App\Services;

use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The single place responsible for reading verification_report.json — no
 * Controller or Blade view reads that file directly. Reads exactly the
 * keys collect_etherscan.py::build_verification_report() actually writes
 * (see collector/collect_etherscan.py): target, record_count, checks,
 * duplicate_contract_addresses, duplicate_source_hashes,
 * duplicate_bytecode_hashes, missing_solidity_files,
 * missing_or_invalid_abi, missing_bytecode_files, passed, status,
 * generated_at_utc. Never assumes a key that script doesn't actually
 * produce, and never invents a verification system of its own — this only
 * reports what collect_etherscan.py already decided.
 */
class VerificationReportService
{
    public const STATUS_READY = 'ready';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const STATUS_REPORT_MISSING = 'report_missing';

    /**
     * Read and normalize the verification_report.json for dataset $id. The
     * on-disk path is built from the numeric ID only, via
     * App\Support\DatasetStoragePath (already path-traversal safe — never
     * resolves outside storage/app/datasets). Never throws and never
     * writes: a missing file, unreadable file, or malformed/non-array JSON
     * all resolve to the same "report_missing" state instead of a 500
     * error or an assumed "Ready".
     *
     * @return array{
     *     status_key: string,
     *     status_label: string|null,
     *     target: int|null,
     *     record_count: int|null,
     *     passed: bool|null,
     *     checks: array<string, bool>,
     *     duplicate_contract_addresses: list<string>,
     *     duplicate_source_hashes: list<string>,
     *     duplicate_bytecode_hashes: list<string>,
     *     missing_solidity_files: list<string>,
     *     missing_or_invalid_abi: list<string>,
     *     missing_bytecode_files: list<string>,
     *     generated_at_utc: string|null,
     * }
     */
    public function summarize(int $datasetId): array
    {
        $report = $this->read($datasetId);

        if ($report === null) {
            return $this->missingSummary();
        }

        // Only the exact string "Ready" (as written by
        // collect_etherscan.py's build_verification_report()) counts as
        // ready. Anything else — including an unexpected/future value —
        // is treated as needing review, never silently assumed passing.
        $statusLabel = is_string($report['status'] ?? null) ? $report['status'] : null;
        $statusKey = $statusLabel === 'Ready' ? self::STATUS_READY : self::STATUS_NEEDS_REVIEW;

        return [
            'status_key' => $statusKey,
            'status_label' => $statusLabel,
            'target' => $this->intOrNull($report['target'] ?? null),
            'record_count' => $this->intOrNull($report['record_count'] ?? null),
            'passed' => is_bool($report['passed'] ?? null) ? $report['passed'] : null,
            'checks' => is_array($report['checks'] ?? null) ? $report['checks'] : [],
            'duplicate_contract_addresses' => $this->stringList($report['duplicate_contract_addresses'] ?? null),
            'duplicate_source_hashes' => $this->stringList($report['duplicate_source_hashes'] ?? null),
            'duplicate_bytecode_hashes' => $this->stringList($report['duplicate_bytecode_hashes'] ?? null),
            'missing_solidity_files' => $this->stringList($report['missing_solidity_files'] ?? null),
            'missing_or_invalid_abi' => $this->stringList($report['missing_or_invalid_abi'] ?? null),
            'missing_bytecode_files' => $this->stringList($report['missing_bytecode_files'] ?? null),
            'generated_at_utc' => is_string($report['generated_at_utc'] ?? null) ? $report['generated_at_utc'] : null,
        ];
    }

    /**
     * Read + decode verification_report.json for dataset $id. Returns null
     * (never throws) if: the id doesn't resolve to a safe path, the file
     * doesn't exist, it can't be read, or it isn't valid JSON decoding to
     * an array.
     */
    private function read(int $datasetId): ?array
    {
        try {
            $path = DatasetStoragePath::forId($datasetId).'/verification_report.json';
        } catch (RuntimeException) {
            return null;
        }

        if (! is_file($path)) {
            return null;
        }

        try {
            $raw = File::get($path);
        } catch (\Throwable) {
            // Deleted/locked/unreadable between the is_file() check above
            // and this read — treat exactly like "no report", never 500.
            return null;
        }

        if ($raw === '') {
            return null;
        }

        $decoded = json_decode($raw, true);

        return is_array($decoded) ? $decoded : null;
    }

    private function missingSummary(): array
    {
        return [
            'status_key' => self::STATUS_REPORT_MISSING,
            'status_label' => null,
            'target' => null,
            'record_count' => null,
            'passed' => null,
            'checks' => [],
            'duplicate_contract_addresses' => [],
            'duplicate_source_hashes' => [],
            'duplicate_bytecode_hashes' => [],
            'missing_solidity_files' => [],
            'missing_or_invalid_abi' => [],
            'missing_bytecode_files' => [],
            'generated_at_utc' => null,
        ];
    }

    private function intOrNull(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    /**
     * @return list<string>
     */
    private function stringList(mixed $value): array
    {
        return is_array($value) ? array_values(array_map('strval', $value)) : [];
    }
}
