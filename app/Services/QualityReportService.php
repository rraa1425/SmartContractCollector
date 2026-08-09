<?php

namespace App\Services;

use App\Models\Contract;
use App\Models\Dataset;
use App\Support\AtomicFile;
use App\Support\DatasetStoragePath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * The single source of quality_report.json going forward. Before this
 * existed, collect_etherscan.py wrote one raw-statistics shape and
 * App\Services\Imports\DatasetBatchPopulator wrote a completely different,
 * much simpler shape for a ZIP-batch-imported dataset — two competing
 * "final" report formats for the same filename. This service replaces both
 * write paths with one schema-versioned report built from the `contracts`
 * table (the source of truth once import has completed — see
 * App\Services\ContractImportService), never from a JSON file's own
 * numbers.
 *
 * generated_at_utc is informational only — it is deliberately excluded
 * from App\Services\DatasetFingerprintService's hash so regenerating the
 * report never changes a dataset's fingerprint.
 */
class QualityReportService
{
    public const SCHEMA_VERSION = '1.0';

    /**
     * @var list<string>
     */
    private const MISSING_VALUE_FIELDS = [
        'contract_name', 'category', 'compiler_version', 'license',
        'balance_wei', 'transaction_count', 'creation_date_utc',
        'source_hash', 'bytecode_hash', 'creator_address',
        'creation_tx_hash', 'creation_block',
        'optimization_used', 'proxy_status', 'implementation_address',
    ];

    /**
     * Build the unified report from the database (and, for file integrity,
     * the dataset's on-disk folder) — never from an existing
     * quality_report.json.
     *
     * @return array<string, mixed>
     */
    public function build(Dataset $dataset): array
    {
        $contracts = Contract::query()->where('dataset_id', $dataset->id);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'dataset' => [
                'id' => $dataset->id,
                'name' => $dataset->name,
                'network' => $dataset->network,
                'generated_at_utc' => now()->toIso8601String(),
            ],
            'contracts' => [
                'total' => (int) (clone $contracts)->count(),
                'ready' => (int) (clone $contracts)->where('verification_status', 'Ready')->count(),
                'needs_review' => (int) (clone $contracts)->where('verification_status', 'Needs Review')->count(),
                'rejected' => (int) $dataset->rejected_count,
                'duplicates_removed' => (int) $dataset->duplicate_count,
            ],
            'missing_values' => $this->missingValueCounts($dataset->id),
            'distributions' => $this->distributions($dataset->id),
            'integrity' => $this->integrity($dataset),
        ];
    }

    /**
     * build() + atomic write to the dataset's quality_report.json. Returns
     * the full path written.
     */
    public function write(Dataset $dataset): string
    {
        $report = $this->build($dataset);
        $path = DatasetStoragePath::forId($dataset->id).'/quality_report.json';

        AtomicFile::put($path, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE));

        return $path;
    }

    /**
     * Read the dataset's quality_report.json for display/download. Never
     * throws and never writes:
     *   - missing file, unreadable file, or malformed JSON → build() fresh
     *     from the database (more accurate than a best-effort normalize of
     *     nothing);
     *   - a real but pre-1.0 (legacy) report → normalizeLegacy() with the
     *     dataset identity section filled in from $dataset;
     *   - an already-1.0 report → returned as-is.
     * Explicit regeneration (write()) is the only thing that ever rewrites
     * the file on disk.
     *
     * @return array<string, mixed>
     */
    public function read(Dataset $dataset): array
    {
        try {
            $path = DatasetStoragePath::forId($dataset->id).'/quality_report.json';
        } catch (RuntimeException) {
            return $this->build($dataset);
        }

        if (! is_file($path)) {
            return $this->build($dataset);
        }

        $raw = @File::get($path);
        $decoded = $raw !== false ? json_decode($raw, true) : null;

        if (! is_array($decoded)) {
            return $this->build($dataset);
        }

        if (($decoded['schema_version'] ?? null) === self::SCHEMA_VERSION) {
            return $decoded;
        }

        $normalized = $this->normalizeLegacy($decoded);
        $normalized['dataset'] = [
            'id' => $dataset->id,
            'name' => $dataset->name,
            'network' => $dataset->network,
            'generated_at_utc' => $normalized['dataset']['generated_at_utc'] ?? now()->toIso8601String(),
        ];

        return $normalized;
    }

    /**
     * Best-effort, pure transform of an arbitrary legacy report array (the
     * raw collect_etherscan.py shape, or DatasetBatchPopulator's old
     * simplified shape) into the unified v1.0 structure. Never touches the
     * database or filesystem — see read() for the DB-driven identity
     * overlay. Fields the legacy shape simply never had (missing_values,
     * distributions beyond category, integrity) are reported as empty/zero
     * rather than guessed.
     *
     * @param  array<string, mixed>  $report
     * @return array<string, mixed>
     */
    public function normalizeLegacy(array $report): array
    {
        $recordCount = $this->intOrNull($report['record_count'] ?? null) ?? 0;
        $acceptedCount = $this->intOrNull($report['accepted_count'] ?? null);
        $duplicateCount = $this->intOrNull($report['duplicate_count'] ?? null) ?? 0;

        $categoryCounts = is_array($report['category_counts'] ?? null) ? $report['category_counts'] : [];
        $categoryCounts = array_map(static fn ($count) => (int) $count, $categoryCounts);
        ksort($categoryCounts, SORT_STRING);

        return [
            'schema_version' => self::SCHEMA_VERSION,
            'dataset' => [
                'id' => null,
                'name' => null,
                'network' => null,
                'generated_at_utc' => is_string($report['generated_at_utc'] ?? null) ? $report['generated_at_utc'] : null,
            ],
            'contracts' => [
                'total' => $recordCount,
                'ready' => $acceptedCount ?? $recordCount,
                'needs_review' => 0,
                'rejected' => 0,
                'duplicates_removed' => $duplicateCount,
            ],
            'missing_values' => array_fill_keys(self::MISSING_VALUE_FIELDS, 0),
            'distributions' => [
                'category' => $categoryCounts,
                'compiler_version' => [],
                'license' => [],
                'verification_status' => [],
            ],
            'integrity' => $this->emptyIntegrity(),
        ];
    }

    /**
     * One aggregate query (SUM of CASE expressions), not one query per
     * field — MISSING_VALUE_FIELDS is a fixed internal whitelist, never
     * user input, so building the SQL fragment from it is safe.
     *
     * @return array<string, int>
     */
    private function missingValueCounts(int $datasetId): array
    {
        $selects = array_map(
            static fn (string $field) => "SUM(CASE WHEN {$field} IS NULL OR {$field} = '' THEN 1 ELSE 0 END) AS {$field}",
            self::MISSING_VALUE_FIELDS
        );

        $row = DB::table('contracts')
            ->where('dataset_id', $datasetId)
            ->selectRaw(implode(', ', $selects))
            ->first();

        $result = [];

        foreach (self::MISSING_VALUE_FIELDS as $field) {
            $result[$field] = $row !== null ? (int) $row->{$field} : 0;
        }

        return $result;
    }

    /**
     * @return array{category: array<string,int>, compiler_version: array<string,int>, license: array<string,int>, verification_status: array<string,int>}
     */
    private function distributions(int $datasetId): array
    {
        return [
            'category' => $this->groupCounts($datasetId, 'category'),
            'compiler_version' => $this->groupCounts($datasetId, 'compiler_version'),
            'license' => $this->groupCounts($datasetId, 'license'),
            'verification_status' => $this->groupCounts($datasetId, 'verification_status'),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function groupCounts(int $datasetId, string $column): array
    {
        $rows = DB::table('contracts')
            ->where('dataset_id', $datasetId)
            ->whereNotNull($column)
            ->where($column, '!=', '')
            ->groupBy($column)
            ->selectRaw("{$column} as value, COUNT(*) as total")
            ->pluck('total', 'value')
            ->toArray();

        $rows = array_map('intval', $rows);
        ksort($rows, SORT_STRING);

        return $rows;
    }

    /**
     * One query for every contract's registered file references, then a
     * plain filesystem existence check per reference (disk I/O, not a
     * second database round trip per contract).
     *
     * @return array{source_files: array{registered:int,present:int,missing:int}, abi_files: array{registered:int,present:int,missing:int}, bytecode_files: array{registered:int,present:int,missing:int}}
     */
    private function integrity(Dataset $dataset): array
    {
        $datasetPath = null;

        try {
            $datasetPath = DatasetStoragePath::forId($dataset->id);
        } catch (RuntimeException) {
            $datasetPath = null;
        }

        $source = ['registered' => 0, 'present' => 0, 'missing' => 0];
        $abi = ['registered' => 0, 'present' => 0, 'missing' => 0];
        $bytecode = ['registered' => 0, 'present' => 0, 'missing' => 0];

        Contract::query()
            ->where('dataset_id', $dataset->id)
            ->select(['source_files', 'abi_file', 'bytecode_file'])
            ->chunk(500, function ($rows) use (&$source, &$abi, &$bytecode, $datasetPath) {
                foreach ($rows as $row) {
                    $this->tallyFileGroup($source, $row->source_files ?: [], $datasetPath);

                    if ($row->abi_file !== null) {
                        $this->tallyFileGroup($abi, [$row->abi_file], $datasetPath);
                    }

                    if ($row->bytecode_file !== null) {
                        $this->tallyFileGroup($bytecode, [$row->bytecode_file], $datasetPath);
                    }
                }
            });

        return [
            'source_files' => $source,
            'abi_files' => $abi,
            'bytecode_files' => $bytecode,
        ];
    }

    /**
     * @param  array{registered:int,present:int,missing:int}  $tally
     * @param  list<string>  $relativePaths
     */
    private function tallyFileGroup(array &$tally, array $relativePaths, ?string $datasetPath): void
    {
        if ($relativePaths === []) {
            return;
        }

        $tally['registered']++;

        $allPresent = $datasetPath !== null && collect($relativePaths)->every(
            static fn (string $relative) => is_file($datasetPath.DIRECTORY_SEPARATOR.$relative)
        );

        $allPresent ? $tally['present']++ : $tally['missing']++;
    }

    /**
     * @return array{source_files: array{registered:int,present:int,missing:int}, abi_files: array{registered:int,present:int,missing:int}, bytecode_files: array{registered:int,present:int,missing:int}}
     */
    private function emptyIntegrity(): array
    {
        return [
            'source_files' => ['registered' => 0, 'present' => 0, 'missing' => 0],
            'abi_files' => ['registered' => 0, 'present' => 0, 'missing' => 0],
            'bytecode_files' => ['registered' => 0, 'present' => 0, 'missing' => 0],
        ];
    }

    private function intOrNull(mixed $value): ?int
    {
        return is_numeric($value) ? (int) $value : null;
    }
}
