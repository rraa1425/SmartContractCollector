<?php

namespace App\Services;

use App\Exceptions\MergedExportException;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\MergedExport;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * Turns a user-selected list of Dataset ids into one deterministic, merged,
 * deduplicated stream of contract rows — the single source of truth
 * App\Http\Controllers\MergedExportController's CSV/JSON/ZIP actions all
 * build from. Reuses App\Services\ExportService::isExportable() for the
 * exact same per-dataset eligibility rule the single-dataset /export
 * downloads already enforce — never a second, looser definition of
 * "exportable".
 *
 * Deterministic order (required so a repeated export of the same
 * selection always produces the same file): datasets ascending by id,
 * then within each dataset contracts ascending by collected_at_utc then
 * id. See plan()/streamRows() below — both iterate in exactly this order,
 * dataset by dataset, contract by contract, via App\Models\Contract's own
 * cursor() (a real streaming DB cursor — the whole `contracts` table for
 * the selection is never loaded into memory at once).
 *
 * Two-pass design: plan() makes one lightweight pass (five narrow columns
 * only: id, dataset_id, address, source_hash, bytecode_hash) to decide,
 * once and deterministically, exactly which contract ids survive
 * deduplication — this is what lets CSV/JSON's streamed output start with
 * an accurate summary (contracts_before_deduplication/contracts_exported/
 * duplicates_removed/conflicts) *before* the first content row is written,
 * without ever buffering the full result set. streamRows() then makes a
 * second pass with full columns, filtering by the first pass's decision,
 * and is what every format (CSV/JSON/ZIP) actually reads from.
 */
class MergedExportService
{
    public const POLICY_ADDRESS = 'address';

    public const POLICY_SOURCE_HASH = 'source_hash';

    public const POLICY_BYTECODE_HASH = 'bytecode_hash';

    public const POLICY_KEEP_ALL = 'keep_all';

    /**
     * Shared column order for the merged CSV — both the standalone CSV
     * download and the ZIP's dataset.csv use this exact list (section 7).
     *
     * @var list<string>
     */
    public const CSV_COLUMNS = [
        'source_dataset_id',
        'source_dataset_name',
        'source_import_session_id',
        'source_import_batch_number',
        'contract_name',
        'address',
        'category',
        'network',
        'compiler_version',
        'license_type',
        'creator_address',
        'creation_tx_hash',
        'source_hash',
        'bytecode_hash',
        'verification_status',
        'collected_at_utc',
        'balance_wei',
        'transaction_count',
        'creation_date_utc',
        'optimization_used',
        'proxy_status',
        'implementation_address',
    ];

    /**
     * @var list<string>
     */
    public const POLICIES = [
        self::POLICY_ADDRESS,
        self::POLICY_SOURCE_HASH,
        self::POLICY_BYTECODE_HASH,
        self::POLICY_KEEP_ALL,
    ];

    public function __construct(private readonly ExportService $exports)
    {
    }

    /**
     * Same rationale as App\Services\ExportService::csvBoolean(): the
     * merged CSV/ZIP dataset.csv builders (App\Http\Controllers\
     * MergedExportController, App\Services\MergedExportZipBuilder) both
     * pipe every yielded row straight through fputcsv() generically via
     * CSV_COLUMNS — a raw PHP `false` would render identically to a missing
     * value there, so it is pre-encoded to the string "0" (and `true` to
     * "1") before it ever reaches streamRows()'s yield.
     */
    private static function csvBoolean(?bool $value): ?string
    {
        return match ($value) {
            true => '1',
            false => '0',
            null => null,
        };
    }

    /**
     * Validates a raw list of submitted dataset ids server-side —
     * duplicates in the request are collapsed first (never counted twice
     * toward the max), then every id must: be a positive integer,
     * correspond to a real Dataset row, and currently pass
     * ExportService::isExportable(). Any failure throws
     * MergedExportException with a safe, translated message; nothing here
     * ever silently drops an invalid id and proceeds with a subset.
     *
     * @param  list<mixed>  $rawIds
     * @return Collection<int, Dataset>
     */
    public function resolveSelection(array $rawIds): Collection
    {
        $ids = array_values(array_unique(array_filter(
            array_map(static fn ($id) => (int) $id, $rawIds),
            static fn (int $id) => $id > 0
        )));

        if ($ids === []) {
            throw new MergedExportException(__('app.merged_export_error_no_selection'));
        }

        $max = max(1, (int) config('export.merged_max_datasets'));

        if (count($ids) > $max) {
            throw new MergedExportException(__('app.merged_export_error_too_many', ['max' => $max]));
        }

        $datasets = Dataset::query()->whereIn('id', $ids)->orderBy('id')->get();

        if ($datasets->count() !== count($ids)) {
            throw new MergedExportException(__('app.merged_export_error_invalid_selection'));
        }

        foreach ($datasets as $dataset) {
            if (! $this->exports->isExportable($dataset)) {
                throw new MergedExportException(__('app.merged_export_error_invalid_selection'));
            }
        }

        return $datasets;
    }

    /**
     * Every currently-exportable dataset's id, system-wide — the real,
     * server-side answer behind the "تحديد جميع Datasets الجاهزة" action
     * (never just whatever happens to be rendered client-side).
     *
     * @return list<int>
     */
    public function allReadyDatasetIds(): array
    {
        return Dataset::query()
            ->where('status', Dataset::STATUS_COMPLETED)
            ->orderBy('id')
            ->get()
            ->filter(fn (Dataset $dataset) => $this->exports->isExportable($dataset))
            ->pluck('id')
            ->values()
            ->all();
    }

    /**
     * @param  Collection<int, Dataset>  $datasets
     * @return array{
     *     before_count: int,
     *     kept_count: int,
     *     duplicates_removed: int,
     *     conflicts: list<array<string, mixed>>,
     *     keep_keys: array<int, true>,
     *     conflict_suffix: array<int, string>,
     * }
     */
    public function plan(Collection $datasets, string $policy): array
    {
        if (! in_array($policy, self::POLICIES, true)) {
            throw new MergedExportException(__('app.merged_export_error_invalid_policy'));
        }

        $beforeCount = 0;
        $keepKeys = [];
        $conflictSuffix = [];
        $duplicatesRemoved = 0;
        $conflicts = [];

        $seenByAddress = [];
        $seenBySourceHash = [];
        $seenByBytecodeHash = [];

        foreach ($datasets as $dataset) {
            $rows = Contract::query()
                ->where('dataset_id', $dataset->id)
                ->orderBy('collected_at_utc')
                ->orderBy('id')
                ->select(['id', 'dataset_id', 'address', 'source_hash', 'bytecode_hash'])
                ->cursor();

            foreach ($rows as $row) {
                $beforeCount++;

                if ($policy === self::POLICY_KEEP_ALL) {
                    $keepKeys[$row->id] = true;

                    continue;
                }

                if ($policy === self::POLICY_ADDRESS) {
                    $address = strtolower((string) $row->address);

                    if (! isset($seenByAddress[$address])) {
                        $seenByAddress[$address] = [
                            'id' => $row->id,
                            'dataset_id' => $row->dataset_id,
                            'source_hash' => $row->source_hash,
                            'bytecode_hash' => $row->bytecode_hash,
                        ];
                        $keepKeys[$row->id] = true;

                        continue;
                    }

                    $kept = $seenByAddress[$address];
                    $sameSource = $kept['source_hash'] === $row->source_hash;
                    $sameBytecode = $kept['bytecode_hash'] === $row->bytecode_hash;

                    if ($sameSource && $sameBytecode) {
                        $duplicatesRemoved++;

                        continue;
                    }

                    // Same address, but source_hash and/or bytecode_hash
                    // genuinely differs from the record already kept — this
                    // is a conflict, not a plain duplicate. Both records are
                    // kept (never silently dropped) and the conflict is
                    // recorded for export_manifest.json.
                    $keepKeys[$row->id] = true;
                    $conflictSuffix[$row->id] = 'dataset_'.$row->dataset_id;
                    $conflicts[] = [
                        'address' => $address,
                        'kept_dataset_id' => $kept['dataset_id'],
                        'kept_contract_id' => $kept['id'],
                        'conflicting_dataset_id' => $row->dataset_id,
                        'conflicting_contract_id' => $row->id,
                        'differing_field' => match (true) {
                            ! $sameSource && ! $sameBytecode => 'both',
                            ! $sameSource => 'source_hash',
                            default => 'bytecode_hash',
                        },
                    ];

                    continue;
                }

                if ($policy === self::POLICY_SOURCE_HASH) {
                    if ($row->source_hash === null) {
                        $keepKeys[$row->id] = true;

                        continue;
                    }

                    if (! isset($seenBySourceHash[$row->source_hash])) {
                        $seenBySourceHash[$row->source_hash] = true;
                        $keepKeys[$row->id] = true;

                        continue;
                    }

                    $duplicatesRemoved++;

                    continue;
                }

                // POLICY_BYTECODE_HASH
                if ($row->bytecode_hash === null) {
                    $keepKeys[$row->id] = true;

                    continue;
                }

                if (! isset($seenByBytecodeHash[$row->bytecode_hash])) {
                    $seenByBytecodeHash[$row->bytecode_hash] = true;
                    $keepKeys[$row->id] = true;

                    continue;
                }

                $duplicatesRemoved++;
            }
        }

        return [
            'before_count' => $beforeCount,
            'kept_count' => count($keepKeys),
            'duplicates_removed' => $duplicatesRemoved,
            'conflicts' => $conflicts,
            'keep_keys' => $keepKeys,
            'conflict_suffix' => $conflictSuffix,
        ];
    }

    /**
     * Second pass — full contract columns this time, filtered by the plan's
     * keep_keys, same deterministic order. Every row includes the four
     * source_* provenance columns (section 7) plus a `_zip_entry_dir` hint
     * (address, or `address__dataset_{id}` for a kept conflict record) used
     * only by the ZIP builder.
     *
     * @param  Collection<int, Dataset>  $datasets
     * @param  array<string, mixed>  $plan
     * @return \Generator<int, array<string, mixed>>
     */
    public function streamRows(Collection $datasets, array $plan): \Generator
    {
        $keepKeys = $plan['keep_keys'];
        $conflictSuffix = $plan['conflict_suffix'];

        foreach ($datasets as $dataset) {
            $rows = Contract::query()
                ->where('dataset_id', $dataset->id)
                ->orderBy('collected_at_utc')
                ->orderBy('id')
                ->cursor();

            foreach ($rows as $contract) {
                if (! isset($keepKeys[$contract->id])) {
                    continue;
                }

                $suffix = $conflictSuffix[$contract->id] ?? null;

                yield [
                    'source_dataset_id' => $dataset->id,
                    'source_dataset_name' => $dataset->name,
                    'source_import_session_id' => $dataset->import_session_id,
                    'source_import_batch_number' => $dataset->import_batch_number,
                    'contract_name' => $contract->contract_name,
                    'address' => $contract->address,
                    'category' => $contract->category,
                    'network' => $contract->network,
                    'compiler_version' => $contract->compiler_version,
                    'license_type' => $contract->license,
                    'creator_address' => $contract->creator_address,
                    'creation_tx_hash' => $contract->creation_tx_hash,
                    'source_hash' => $contract->source_hash,
                    'bytecode_hash' => $contract->bytecode_hash,
                    'verification_status' => $contract->verification_status,
                    'collected_at_utc' => optional($contract->collected_at_utc)->toIso8601String(),
                    'balance_wei' => $contract->balance_wei,
                    'transaction_count' => $contract->transaction_count,
                    'creation_date_utc' => optional($contract->creation_date_utc)->toIso8601String(),
                    // CSV-safe boolean-vs-null encoding (mirrors
                    // ExportService::csvBoolean()): false must never render
                    // the same as a missing value in the merged CSV/ZIP
                    // dataset.csv. The merged JSON path re-decodes this same
                    // yielded row, so it gets "1"/"0"/null too — acceptable
                    // here since JSON still distinguishes a string "0" from
                    // null, and merged JSON has never claimed strict type
                    // parity with the single-dataset JSON export.
                    'optimization_used' => self::csvBoolean($contract->optimization_used),
                    'proxy_status' => self::csvBoolean($contract->proxy_status),
                    'implementation_address' => $contract->implementation_address,
                    '_zip_entry_dir' => $suffix !== null ? $contract->address.'__'.$suffix : $contract->address,
                ];
            }
        }
    }

    /**
     * dataset_ids is stored sorted/deduplicated (not necessarily the raw
     * submitted order) — metadata only, never a file path or contract
     * content. Called only after a download actually succeeded.
     */
    public function recordExport(Collection $datasets, string $format, string $policy, array $plan, ?User $user): void
    {
        MergedExport::create([
            'exported_by' => $user?->id,
            'format' => $format,
            'dataset_ids' => $datasets->pluck('id')->values()->all(),
            'datasets_count' => $datasets->count(),
            'deduplication_policy' => $policy,
            'contracts_before_deduplication' => $plan['before_count'],
            'contracts_exported' => $plan['kept_count'],
            'duplicates_removed' => $plan['duplicates_removed'],
            'conflicts_count' => count($plan['conflicts']),
            'exported_at' => now(),
        ]);
    }

    /**
     * merged_export_YYYY-MM-DD_HHMMSS.<extension> — matches the naming
     * example in the request; built from the current timestamp only, no
     * user-supplied input.
     */
    public function filenameFor(string $extension): string
    {
        return 'merged_export_'.now()->format('Y-m-d_His').'.'.$extension;
    }
}
