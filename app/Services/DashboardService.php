<?php

namespace App\Services;

use App\Models\AnalysisRelease;
use App\Models\AnalysisRun;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetExport;
use App\Models\ImportSession;
use App\Models\MergedExport;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Aggregates everything the user-facing Dashboard ("الرئيسية", route
 * `dashboard`) shows — one place, only light/aggregate queries (count(),
 * sum(), latest(), limit()), never a full contracts/datasets table load.
 *
 * Every individual health check below is wrapped so that one failing check
 * (e.g. the database being briefly unreachable) can never turn into a 500
 * for the whole page — a failed check simply reports itself as "unknown"
 * and every other card keeps working. This mirrors the same defensive
 * style already established by App\Console\Commands\CollectorDoctor and
 * App\Services\QueueWorkerUiStatusService.
 *
 * No new system commands, no Process/Symfony Process calls, no Supervisor
 * or PowerShell here — this is read-only aggregation over data the app
 * already has (config, the database, is_file()/is_writable() checks).
 */
class DashboardService
{
    public const HEALTH_HEALTHY = 'healthy';

    public const HEALTH_WARNING = 'warning';

    public const HEALTH_ERROR = 'error';

    public const HEALTH_UNKNOWN = 'unknown';

    /** Recent-activity feed length — capped at exactly 5, newest-first. */
    private const ACTIVITY_LIMIT = 5;

    public function __construct(
        private readonly CollectorService $collector,
        private readonly QueueWorkerUiStatusService $queueWorkerUi,
    ) {
    }

    /**
     * @return array{
     *     overall: string,
     *     services: array<string, array{status: string, label: string}>,
     * }
     */
    public function systemStatus(): array
    {
        $unknownRow = ['status' => self::HEALTH_UNKNOWN, 'label' => 'unknown'];

        $services = [
            'queue_worker' => $this->queueWorkerHealth(),
            'collector' => $this->safeCheck(fn () => $this->collectorHealth(), $unknownRow),
            'python' => $this->safeCheck(fn () => $this->pythonHealth(), $unknownRow),
            'database' => $this->safeCheck(fn () => $this->databaseHealth(), $unknownRow),
            'storage' => $this->safeCheck(fn () => $this->storageHealth(), $unknownRow),
        ];

        $statuses = array_column($services, 'status');

        $overall = match (true) {
            in_array(self::HEALTH_ERROR, $statuses, true) => 'needs_attention',
            in_array(self::HEALTH_WARNING, $statuses, true) || in_array(self::HEALTH_UNKNOWN, $statuses, true) => 'ready_with_notes',
            default => 'ready',
        };

        return ['overall' => $overall, 'services' => $services];
    }

    /**
     * @return array{total_contracts: int, total_datasets: int, total_import_sessions: int, ready_contracts: int, duplicates: int, rejected: int}
     */
    public function kpis(): array
    {
        return [
            'total_contracts' => (int) $this->safeCount(fn () => Contract::query()->count()),
            'total_datasets' => (int) $this->safeCount(fn () => Dataset::query()->count()),
            'total_import_sessions' => (int) $this->safeCount(fn () => ImportSession::query()->count()),
            'ready_contracts' => (int) $this->safeCount(fn () => Contract::query()->where('verification_status', 'Ready')->count()),
            'duplicates' => (int) $this->safeCount(fn () => (int) Dataset::query()->sum('duplicate_count')),
            'rejected' => (int) $this->safeCount(fn () => (int) Dataset::query()->sum('rejected_count')),
        ];
    }

    /**
     * Genuinely-running operations only — reuses the exact same scopes/
     * constants already trusted elsewhere in the app (Dataset::
     * scopeGenuinelyActive(), ImportSession::ACTIVE_STATUSES) rather than
     * inventing a new definition of "running".
     *
     * @return list<array<string, mixed>>
     */
    public function currentOperations(): array
    {
        return $this->safeList(function () {
            $operations = [];

            foreach (Dataset::query()->genuinelyActive()->orderByDesc('started_at')->orderByDesc('id')->limit(5)->get() as $dataset) {
                $progress = ($dataset->target_count ?? 0) > 0
                    ? (int) round((($dataset->contracts_count ?? 0) / $dataset->target_count) * 100)
                    : null;

                $operations[] = [
                    'type' => 'collect',
                    'label' => $dataset->name,
                    'status' => $dataset->status,
                    'progress' => $progress,
                    'current' => $dataset->contracts_count,
                    'total' => $dataset->target_count,
                    'url' => route('collect.show', $dataset),
                ];
            }

            foreach (ImportSession::query()->whereIn('status', ImportSession::ACTIVE_STATUSES)->orderByDesc('created_at')->orderByDesc('id')->limit(5)->get() as $session) {
                $progress = ($session->candidate_contracts_count ?? 0) > 0
                    ? (int) round((($session->imported_count ?? 0) / $session->candidate_contracts_count) * 100)
                    : null;

                $operations[] = [
                    'type' => 'import',
                    'label' => $session->name,
                    'status' => $session->status,
                    'progress' => $progress,
                    'current' => $session->imported_count,
                    'total' => $session->candidate_contracts_count,
                    'url' => route('import-sessions.show', $session),
                ];
            }

            return $operations;
        });
    }

    /**
     * Synthesized from several models' own timestamps — no unified
     * Activity/Events table exists project-wide (see docs/PROGRESS_LOG.md),
     * and the spec explicitly allows building this from existing records
     * rather than adding a large new events system.
     *
     * @return list<array{type: string, status: ?string, at: \Illuminate\Support\Carbon, label: string, url: ?string}>
     */
    public function recentActivity(): array
    {
        return $this->safeList(function () {
            $items = [];

            foreach (Dataset::query()->whereNotNull('completed_at')->orderByDesc('completed_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $dataset) {
                $items[] = [
                    'type' => 'collect_completed',
                    'status' => $dataset->status,
                    'at' => $dataset->completed_at,
                    'sort_id' => $dataset->id,
                    'label' => $dataset->name,
                    'url' => route('collect.show', $dataset),
                ];
            }

            foreach (Dataset::query()->whereNotNull('failed_at')->orderByDesc('failed_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $dataset) {
                $items[] = [
                    'type' => 'collect_failed',
                    'status' => $dataset->status,
                    'at' => $dataset->failed_at,
                    'sort_id' => $dataset->id,
                    'label' => $dataset->name,
                    'url' => route('collect.show', $dataset),
                ];
            }

            foreach (Dataset::query()->orderByDesc('created_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $dataset) {
                $items[] = [
                    'type' => 'dataset_created',
                    'status' => $dataset->status,
                    'at' => $dataset->created_at,
                    'sort_id' => $dataset->id,
                    'label' => $dataset->name,
                    'url' => route('collect.show', $dataset),
                ];
            }

            foreach (ImportSession::query()->whereNotNull('completed_at')->orderByDesc('completed_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $session) {
                $items[] = [
                    'type' => 'import_completed',
                    'status' => $session->status,
                    'at' => $session->completed_at,
                    'sort_id' => $session->id,
                    'label' => $session->name,
                    'url' => route('import-sessions.show', $session),
                ];
            }

            foreach (ImportSession::query()->orderByDesc('created_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $session) {
                $items[] = [
                    'type' => 'import_uploaded',
                    'status' => $session->status,
                    'at' => $session->created_at,
                    'sort_id' => $session->id,
                    'label' => $session->name,
                    'url' => route('import-sessions.show', $session),
                ];
            }

            foreach (Dataset::query()->whereNotNull('verification_status')->orderByDesc('updated_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $dataset) {
                $items[] = [
                    'type' => 'verify_completed',
                    'status' => $dataset->verification_status,
                    'at' => $dataset->updated_at,
                    'sort_id' => $dataset->id,
                    'label' => $dataset->name,
                    'url' => route('verify.show', $dataset),
                ];
            }

            foreach (DatasetExport::query()->with('dataset')->orderByDesc('exported_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $export) {
                if ($export->dataset === null) {
                    continue;
                }

                $items[] = [
                    'type' => 'export_completed',
                    'status' => $export->format,
                    'at' => $export->exported_at,
                    'sort_id' => $export->id,
                    'label' => $export->dataset->name,
                    'url' => route('export.index'),
                ];
            }

            foreach (MergedExport::query()->orderByDesc('exported_at')->orderByDesc('id')->limit(self::ACTIVITY_LIMIT)->get() as $export) {
                $items[] = [
                    'type' => 'export_merged',
                    'status' => $export->format,
                    'at' => $export->exported_at,
                    'sort_id' => $export->id,
                    'label' => null,
                    'url' => route('export.index'),
                ];
            }

            // Merge first, sort once, tie-break by id — never cut any one
            // source down before the merge in a way that could hide a
            // genuinely newer activity from a different source.
            usort($items, function (array $a, array $b): int {
                $timeCompare = ($b['at']?->getTimestamp() ?? 0) <=> ($a['at']?->getTimestamp() ?? 0);

                if ($timeCompare !== 0) {
                    return $timeCompare;
                }

                return ($b['sort_id'] ?? 0) <=> ($a['sort_id'] ?? 0);
            });

            return array_slice($items, 0, self::ACTIVITY_LIMIT);
        });
    }

    /**
     * The single most recent significant event across Collect/Import/
     * Verify/Export, by timestamp — used by the small "آخر عملية" card.
     * Takes an already-computed recentActivity() list rather than
     * recomputing it, so the Dashboard never runs the same handful of
     * queries twice for one page load.
     *
     * @param  list<array<string, mixed>>  $recentActivity
     */
    public function latestOperation(array $recentActivity): ?array
    {
        return $recentActivity[0] ?? null;
    }

    public function latestDataset(): ?Dataset
    {
        try {
            // A plain ->latest('created_at') is not deterministic when two
            // rows share the exact same created_at (e.g. two Datasets
            // created within the same second/microsecond) — the id
            // tie-breaker makes "most recent" unambiguous.
            return Dataset::query()
                ->orderByDesc('created_at')
                ->orderByDesc('id')
                ->first();
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return array{
     *     categories: list<array{name: string, count: int, percent: float}>,
     *     top_compiler: ?string,
     *     top_license: ?string,
     * }
     */
    public function contractDistribution(): array
    {
        return $this->safeCheck(function () {
            $total = Contract::query()->count();

            $categories = Contract::query()
                ->whereNotNull('category')
                ->where('category', '!=', '')
                ->select('category', DB::raw('count(*) as aggregate_count'))
                ->groupBy('category')
                ->orderByDesc('aggregate_count')
                ->get()
                ->map(fn ($row) => [
                    'name' => $row->category,
                    'count' => (int) $row->aggregate_count,
                    'percent' => $total > 0 ? round(((int) $row->aggregate_count / $total) * 100, 1) : 0.0,
                ])
                ->all();

            $topCompiler = Contract::query()
                ->whereNotNull('compiler_version')
                ->where('compiler_version', '!=', '')
                ->select('compiler_version', DB::raw('count(*) as aggregate_count'))
                ->groupBy('compiler_version')
                ->orderByDesc('aggregate_count')
                ->limit(1)
                ->value('compiler_version');

            $topLicense = Contract::query()
                ->whereNotNull('license')
                ->where('license', '!=', '')
                ->select('license', DB::raw('count(*) as aggregate_count'))
                ->groupBy('license')
                ->orderByDesc('aggregate_count')
                ->limit(1)
                ->value('license');

            return [
                'categories' => $categories,
                'top_compiler' => $topCompiler,
                'top_license' => $topLicense,
            ];
        }, ['categories' => [], 'top_compiler' => null, 'top_license' => null]);
    }

    private function queueWorkerHealth(): array
    {
        $status = $this->safeCheck(fn () => $this->queueWorkerUi->snapshot()['status'] ?? 'unknown', 'unknown');

        return [
            'status' => match ($status) {
                'healthy' => self::HEALTH_HEALTHY,
                'stopped', 'missing' => self::HEALTH_ERROR,
                'unsupported' => self::HEALTH_WARNING,
                default => self::HEALTH_UNKNOWN,
            },
            'label' => $status,
        ];
    }

    private function collectorHealth(): array
    {
        $ready = is_file($this->collector->scriptPath()) && $this->collector->apiKey() !== null;

        return [
            'status' => $ready ? self::HEALTH_HEALTHY : self::HEALTH_WARNING,
            'label' => $ready ? 'configured' : 'not_configured',
        ];
    }

    private function pythonHealth(): array
    {
        $path = $this->collector->pythonExecutable();
        $ready = $path !== '' && is_file($path);

        return [
            'status' => $ready ? self::HEALTH_HEALTHY : self::HEALTH_WARNING,
            'label' => $ready ? 'found' : 'not_found',
        ];
    }

    private function databaseHealth(): array
    {
        DB::select('select 1');

        return ['status' => self::HEALTH_HEALTHY, 'label' => 'connected'];
    }

    private function storageHealth(): array
    {
        $paths = [storage_path(), storage_path('app/datasets')];

        foreach ($paths as $path) {
            if (! is_dir($path) || ! is_writable($path)) {
                return ['status' => self::HEALTH_ERROR, 'label' => 'not_writable'];
            }
        }

        return ['status' => self::HEALTH_HEALTHY, 'label' => 'writable'];
    }

    /**
     * The small "المرحلة الثانية" Dashboard card (Phase 2 spec section 8)
     * — six light aggregate counts and a link to the analysis page; never
     * a heavy per-run/per-finding listing (that belongs on /conflict-queue
     * and each dataset's own analysis tab).
     *
     * @return array{active_runs: int, completed_runs: int, failed_contracts: int, open_conflicts: int, finalized_labels: int, latest_release: ?array<string, mixed>}
     */
    public function analysisSummary(): array
    {
        return [
            'active_runs' => $this->safeCount(fn () => AnalysisRun::query()->whereIn('status', AnalysisRun::ACTIVE_STATUSES)->count()),
            'completed_runs' => $this->safeCount(fn () => AnalysisRun::query()->whereIn('status', [AnalysisRun::STATUS_COMPLETED, AnalysisRun::STATUS_COMPLETED_WITH_FAILURES])->count()),
            'failed_contracts' => $this->safeCount(fn () => (int) AnalysisRun::query()->sum('contracts_failed')),
            'open_conflicts' => $this->safeCount(fn () => ConflictQueueItem::query()->whereIn('status', [ConflictQueueItem::STATUS_OPEN, ConflictQueueItem::STATUS_ASSIGNED, ConflictQueueItem::STATUS_IN_REVIEW])->count()),
            'finalized_labels' => $this->safeCount(fn () => ConsensusLabel::query()->count()),
            'latest_release' => $this->safeCheck(function () {
                $release = AnalysisRelease::query()->where('status', AnalysisRelease::STATUS_RELEASED)->latest('released_at')->first();

                return $release === null ? null : [
                    'dataset_name' => $release->dataset?->name,
                    'version' => $release->version,
                    'released_at' => $release->released_at,
                ];
            }, null),
        ];
    }

    /**
     * Run $callback and return its result, or the given $fallback if it
     * throws — the one place every individual check in this service is
     * shielded so a single failure never turns into a 500 for the whole
     * Dashboard. $fallback is required (never defaulted) so a genuinely
     * "no data" result (e.g. null) can never be confused with "this check
     * failed".
     */
    private function safeCheck(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }

    private function safeCount(callable $callback): int
    {
        try {
            return (int) $callback();
        } catch (Throwable) {
            return 0;
        }
    }

    private function safeList(callable $callback): array
    {
        try {
            return $callback();
        } catch (Throwable) {
            return [];
        }
    }
}
