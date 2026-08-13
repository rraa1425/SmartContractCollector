<?php

namespace App\Services\Analysis;

use App\Models\AnalysisBatch;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The single place that turns real analysis_contract_runs/analysis_runs
 * rows into Dataset-level and Contract-level analysis progress — the
 * "master-detail" dashboard's whole status architecture. Never a stored
 * column (no analysis_completed boolean anywhere — see this class's own
 * docblock rationale, same "never fabricate/cache" convention App\Services\
 * Analysis\AnalysisBatchProgressService already established for batches).
 *
 * "Required tools" is always the currently enabled + confirmed-available +
 * operational tool set (see requiredTools() below) — the same set App\Http\
 * Controllers\Admin\AnalysisOperationsController already offered for
 * selection before this dashboard existed. A contract only ever counts as
 * "completed" once every one of *these* tools has succeeded against it —
 * so the required-tool set (and therefore what "completed" means) shifts
 * automatically as tools are enabled/disabled, exactly like the rest of
 * this application already treats tool availability as live state, never
 * a frozen snapshot.
 *
 * Every query here is bounded and aggregate-first: only contract *ids* and
 * small per-contract integer tallies are ever pulled into PHP — never a
 * full Contract/AnalysisRun/AnalysisContractRun row per contract, and
 * never one query per dataset or per contract (see latestToolRuns()'s own
 * docblock for the two-query "latest row per (contract,tool)" technique
 * every aggregate below is built from).
 */
class AnalysisDashboardService
{
    /**
     * The 5 dataset-level buckets this dashboard's own filter/badge uses —
     * deliberately fewer than the 6 contract-level statuses below: a
     * dataset with only queued (not yet running) work is folded into
     * "not_started" at this granularity (see classifyDatasetStatus()'s own
     * docblock), matching the Dataset table's filter list exactly.
     */
    public const DATASET_STATUSES = ['completed', 'running', 'partially_completed', 'failed', 'not_started'];

    /**
     * The 6 contract-level buckets — one extra state ("queued") versus the
     * dataset-level list above, since a single contract's own remaining
     * work is meaningfully different once queued/dispatched versus never
     * attempted at all.
     */
    public const CONTRACT_STATUSES = ['completed', 'partially_completed', 'running', 'queued', 'failed', 'not_started'];

    /**
     * Statuses that mean "this tool did not/will not succeed for this
     * contract" for status-tallying purposes — a real execution failure
     * (failed) alongside a compiler-incompatible skip and an operator
     * cancellation, since none of the three will ever turn into a success
     * on their own. Kept as one bucket for *display* only; "إعادة محاولة
     * الفاشل فقط" (see App\Http\Controllers\Admin\
     * AnalysisOperationsController::store()) only ever retries a genuine
     * status=failed row, never a skipped/cancelled one, since re-running
     * either of those is either pointless (skipped — the same compiler
     * incompatibility will just recur) or was a deliberate choice
     * (cancelled) rather than a failure to fix.
     *
     * @var list<string>
     */
    private const NON_SUCCESS_TERMINAL_STATUSES = [
        AnalysisContractRun::STATUS_FAILED,
        AnalysisContractRun::STATUS_SKIPPED,
        AnalysisContractRun::STATUS_CANCELLED,
    ];

    /**
     * Defensive bound only — this project's real contract/tool counts are
     * not expected to approach it (same convention as Admin\
     * AnalysisOperationsController::MAX_ELIGIBLE_IDS, which this
     * intentionally matches).
     */
    public const MAX_CONTRACTS_PER_QUERY = 2000;

    /**
     * The tool set every "required" calculation below is measured against
     * — enabled, confirmed available, and one of the operational adapters
     * this application actually knows how to run (see
     * ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS). Ordered by
     * name only for stable, predictable display.
     *
     * @return Collection<int, AnalysisTool>
     */
    public function requiredTools(): Collection
    {
        return AnalysisTool::query()
            ->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->where('is_enabled', true)
            ->where('last_checked_status', AnalysisTool::STATUS_AVAILABLE)
            ->orderBy('name')
            ->get();
    }

    /**
     * Every analysis tool this application knows about (available or not)
     * — for the "اختيار الأداة" panel in the opened-dataset detail
     * section, where an unavailable tool must still be *listed*, disabled,
     * with its real reason, never silently hidden (see
     * unavailableReason()).
     *
     * @return Collection<int, AnalysisTool>
     */
    public function allOperationalTools(): Collection
    {
        return AnalysisTool::query()
            ->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->orderBy('name')
            ->get();
    }

    /**
     * Why a tool cannot be selected right now — always one of a fixed,
     * safe set of reasons derived from real, already-stored columns
     * (is_enabled, last_checked_status) — never a free-text/guessed
     * explanation. Null means the tool genuinely can be selected.
     */
    public function unavailableReason(AnalysisTool $tool): ?string
    {
        if (! $tool->is_enabled) {
            return 'disabled';
        }

        if ($tool->last_checked_status !== AnalysisTool::STATUS_AVAILABLE) {
            return $tool->last_checked_status ?? 'unknown';
        }

        return null;
    }

    /**
     * Bulk, N+1-safe Dataset-level summaries — real "ready" contract
     * counts, real per-status contract tallies, a real derived overall
     * status/percent. Exactly 2 queries total regardless of how many
     * datasets or contracts are involved (one for the ready-contract id
     * list, one (via latestToolRuns()) for their latest per-tool status)
     * — never one query per dataset.
     *
     * @param  Collection<int, Dataset>  $datasets
     * @param  Collection<int, AnalysisTool>  $requiredTools
     * @return array<int, array{
     *     total_ready_contracts:int, completed_contracts:int, partially_completed_contracts:int,
     *     running_contracts:int, queued_contracts:int, failed_contracts:int, not_started_contracts:int,
     *     status:string, percent:int,
     * }>
     */
    public function datasetSummaries(Collection $datasets, Collection $requiredTools): array
    {
        if ($datasets->isEmpty()) {
            return [];
        }

        $summaries = [];
        foreach ($datasets as $dataset) {
            $summaries[$dataset->id] = $this->emptySummary();
        }

        $datasetIds = $datasets->pluck('id')->all();

        // id + dataset_id only — never a full Contract row, and never
        // more than one query regardless of how many datasets are on this
        // page.
        $readyContracts = Contract::query()
            ->whereIn('dataset_id', $datasetIds)
            ->where('verification_status', 'Ready')
            ->whereNotNull('source_files')
            ->limit(self::MAX_CONTRACTS_PER_QUERY)
            ->get(['id', 'dataset_id']);

        foreach ($readyContracts as $contract) {
            if (! isset($summaries[$contract->dataset_id])) {
                continue;
            }

            $summaries[$contract->dataset_id]['total_ready_contracts']++;
            $summaries[$contract->dataset_id]['not_started_contracts']++;
        }

        $toolIds = $requiredTools->pluck('id')->all();

        if ($toolIds !== [] && $readyContracts->isNotEmpty()) {
            $rows = $this->latestToolRuns($toolIds, $readyContracts->pluck('id')->all());
            $rowsByContract = $rows->groupBy('contract_id');

            foreach ($readyContracts as $contract) {
                $toolRows = $rowsByContract->get($contract->id, collect());
                $status = $this->classifyFromRows($toolRows, count($toolIds));

                if ($status === 'not_started') {
                    // Already counted above (every ready contract starts
                    // there) — nothing to move.
                    continue;
                }

                $summaries[$contract->dataset_id]['not_started_contracts']--;
                $summaries[$contract->dataset_id][$status.'_contracts']++;
            }
        }

        foreach ($summaries as &$summary) {
            $summary['status'] = $this->classifyDatasetStatus($summary);
            $summary['percent'] = $summary['total_ready_contracts'] > 0
                ? (int) floor($summary['completed_contracts'] / $summary['total_ready_contracts'] * 100)
                : 0;
        }
        unset($summary);

        return $summaries;
    }

    /**
     * Same derivation, one dataset — used by the opened-dataset detail
     * header/summary cards. Never a second, independent computation from
     * datasetSummaries() above.
     *
     * @param  Collection<int, AnalysisTool>  $requiredTools
     * @return array{
     *     total_ready_contracts:int, completed_contracts:int, partially_completed_contracts:int,
     *     running_contracts:int, queued_contracts:int, failed_contracts:int, not_started_contracts:int,
     *     status:string, percent:int,
     * }
     */
    public function datasetSummary(Dataset $dataset, Collection $requiredTools): array
    {
        return $this->datasetSummaries(collect([$dataset]), $requiredTools)[$dataset->id];
    }

    /**
     * Per-contract breakdown for the opened dataset's own paginated
     * contract table — status, how many required tools succeeded/are
     * running/are queued/failed/never started, and (when relevant) which
     * tool is currently running and which run to link a retry/failure to.
     * Exactly one query beyond fetching $contracts itself (never one query
     * per contract or per tool) — see latestToolRuns().
     *
     * @param  Collection<int, Contract>  $contracts  Already the current page only — never the whole dataset.
     * @param  Collection<int, AnalysisTool>  $requiredTools
     * @return array<int, array{
     *     status:string, succeeded_count:int, running_count:int, queued_count:int, failed_count:int,
     *     not_started_count:int, required_count:int, running_tool_name:?string, running_run_id:?int,
     *     failed_run_id:?int,
     * }>
     */
    public function contractStatuses(Collection $contracts, Collection $requiredTools): array
    {
        if ($contracts->isEmpty()) {
            return [];
        }

        $requiredCount = $requiredTools->count();
        $toolNamesById = $requiredTools->pluck('name', 'id');

        $states = [];
        foreach ($contracts as $contract) {
            $states[$contract->id] = [
                'status' => 'not_started',
                'succeeded_count' => 0,
                'running_count' => 0,
                'queued_count' => 0,
                'failed_count' => 0,
                'not_started_count' => $requiredCount,
                'required_count' => $requiredCount,
                'running_tool_name' => null,
                'running_run_id' => null,
                'failed_run_id' => null,
            ];
        }

        $toolIds = $requiredTools->pluck('id')->all();

        if ($toolIds === []) {
            return $states;
        }

        $rows = $this->latestToolRuns($toolIds, $contracts->pluck('id')->all());
        $rowsByContract = $rows->groupBy('contract_id');

        foreach ($contracts as $contract) {
            $toolRows = $rowsByContract->get($contract->id, collect());

            $succeeded = $toolRows->where('status', AnalysisContractRun::STATUS_SUCCEEDED)->count();
            $running = $toolRows->where('status', AnalysisContractRun::STATUS_RUNNING)->count();
            $queued = $toolRows->where('status', AnalysisContractRun::STATUS_PENDING)->count();
            $failed = $toolRows->whereIn('status', self::NON_SUCCESS_TERMINAL_STATUSES)->count();
            $attempted = $toolRows->count();

            $runningRow = $toolRows->firstWhere('status', AnalysisContractRun::STATUS_RUNNING);
            $failedRow = $toolRows->whereIn('status', self::NON_SUCCESS_TERMINAL_STATUSES)->sortByDesc('analysis_run_id')->first();

            $states[$contract->id] = [
                'status' => $this->classifyContractStatus($succeeded, $running, $queued, $failed, $requiredCount),
                'succeeded_count' => $succeeded,
                'running_count' => $running,
                'queued_count' => $queued,
                'failed_count' => $failed,
                'not_started_count' => max(0, $requiredCount - $attempted),
                'required_count' => $requiredCount,
                'running_tool_name' => $runningRow !== null ? ($toolNamesById[$runningRow->tool_id] ?? null) : null,
                'running_run_id' => $runningRow->analysis_run_id ?? null,
                'failed_run_id' => $failedRow->analysis_run_id ?? null,
            ];
        }

        return $states;
    }

    /**
     * The latest (contract_id, tool_id) => status/run lookup, scoped to
     * only the (contract, tool) pairs this method's own two callers above
     * actually need to skip against — used by App\Http\Controllers\Admin\
     * AnalysisOperationsController::store() to decide, per execution
     * scope, which pairs to skip (already succeeded / already active)
     * before ever calling App\Services\Analysis\AnalysisRunService::
     * createRun() — never a substitute for that service's own
     * assertNoActiveRun() guard, only a cheaper pre-filter so a submission
     * across hundreds of contracts does not throw-and-catch an
     * AnalysisRunException per already-active pair.
     *
     * @param  list<int>  $toolIds
     * @param  list<int>  $contractIds
     * @return Collection<int, object{contract_id:int, tool_id:int, status:string, analysis_run_id:int}>
     */
    public function latestToolRuns(array $toolIds, array $contractIds): Collection
    {
        if ($toolIds === [] || $contractIds === []) {
            return collect();
        }

        // Step 1: the id of the single latest analysis_contract_runs row
        // for every (contract, tool) pair ever attempted, among the ids
        // asked for — one aggregate query. A (contract, tool) pair can
        // have many historical rows (a retry after a failure, a
        // "redo_all"), so only the highest id per pair is ever real
        // "current" status; every older row is history, never counted.
        $maxIds = DB::table('analysis_contract_runs as acr')
            ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
            ->whereIn('ar.analysis_tool_id', $toolIds)
            ->whereIn('acr.contract_id', $contractIds)
            ->groupBy('acr.contract_id', 'ar.analysis_tool_id')
            ->select(DB::raw('MAX(acr.id) as max_id'))
            ->get()
            ->pluck('max_id');

        if ($maxIds->isEmpty()) {
            return collect();
        }

        // Step 2: the real rows for exactly those ids — a second small,
        // bounded query (never more rows than distinct (contract,tool)
        // pairs ever attempted among the requested ids).
        return DB::table('analysis_contract_runs as acr')
            ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
            ->whereIn('acr.id', $maxIds)
            ->select('acr.contract_id', 'ar.analysis_tool_id as tool_id', 'acr.status', 'acr.analysis_run_id')
            ->get();
    }

    /**
     * Read-only progress for one App\Models\AnalysisBatch's own
     * analysis_contract_runs — the "current operation" the same-page
     * progress card on an opened Dataset polls every few seconds (see
     * App\Http\Controllers\Admin\AnalysisOperationsController::progress()).
     * Never combines runs from a different batch — every "بدء التحليل"/
     * per-row retry submission already gets its own AnalysisBatch row (see
     * that controller's store()), so scoping by `analysis_batch_id` is
     * exactly "this one operation, nothing historical or unrelated".
     *
     * Exactly 2 queries when nothing is currently running, 3 when
     * something is (one more to find the running row's tool name) — never
     * one query per analysis_contract_runs row.
     *
     * "completed" here folds STATUS_SKIPPED into STATUS_SUCCEEDED (a
     * compiler-incompatible skip is terminal-and-done, not "still
     * pending"); STATUS_CANCELLED is terminal too but reported under
     * neither completed nor failed specifically — it still counts toward
     * `processed`/`remaining` via the same "any other terminal state" the
     * dataset-level classifyDatasetStatus() docblock already discusses.
     *
     * @return array{
     *     total:int, completed:int, failed:int, queued:int, running:int,
     *     processed:int, remaining:int, percent:int, status:string,
     *     current_tool:?string, updated_at:?string,
     * }
     */
    public function batchProgress(AnalysisBatch $batch): array
    {
        $counts = DB::table('analysis_contract_runs as acr')
            ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
            ->where('ar.analysis_batch_id', $batch->id)
            ->select('acr.status', DB::raw('count(*) as cnt'))
            ->groupBy('acr.status')
            ->get()
            ->pluck('cnt', 'status')
            ->map(fn ($count) => (int) $count)
            ->all();

        $succeeded = $counts[AnalysisContractRun::STATUS_SUCCEEDED] ?? 0;
        $skipped = $counts[AnalysisContractRun::STATUS_SKIPPED] ?? 0;
        $failed = $counts[AnalysisContractRun::STATUS_FAILED] ?? 0;
        $cancelled = $counts[AnalysisContractRun::STATUS_CANCELLED] ?? 0;
        $queued = $counts[AnalysisContractRun::STATUS_PENDING] ?? 0;
        $running = $counts[AnalysisContractRun::STATUS_RUNNING] ?? 0;

        $completed = $succeeded + $skipped;
        $processed = $completed + $failed + $cancelled;

        // Real counted rows, never the stored $batch->runs_total counter —
        // same "never trust a stored counter over real rows" rule this
        // whole service already follows elsewhere. The two happen to
        // always agree today (this feature only ever creates single-
        // contract runs, so 1 AnalysisRun === 1 analysis_contract_runs
        // row per batch), but this stays correct even if that ever
        // changes.
        $total = array_sum($counts);

        $remaining = max(0, $total - $processed);
        $percent = $total > 0 ? (int) floor(($processed / $total) * 100) : 0;

        $status = match (true) {
            $running > 0 => 'running',
            $total === 0 || $processed < $total => 'queued',
            $completed === $total => 'completed',
            $completed > 0 => 'partially_completed',
            default => 'failed',
        };

        $currentTool = null;

        if ($running > 0) {
            $currentTool = DB::table('analysis_contract_runs as acr')
                ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
                ->join('analysis_tools as at', 'at.id', '=', 'ar.analysis_tool_id')
                ->where('ar.analysis_batch_id', $batch->id)
                ->where('acr.status', AnalysisContractRun::STATUS_RUNNING)
                ->orderBy('acr.id')
                ->value('at.name');
        }

        $updatedAt = DB::table('analysis_contract_runs as acr')
            ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
            ->where('ar.analysis_batch_id', $batch->id)
            ->max('acr.updated_at');

        return [
            'total' => $total,
            'completed' => $completed,
            'failed' => $failed,
            'queued' => $queued,
            'running' => $running,
            'processed' => $processed,
            'remaining' => $remaining,
            'percent' => $percent,
            'status' => $status,
            'current_tool' => $currentTool,
            'updated_at' => $updatedAt,
        ];
    }

    /**
     * @return array{
     *     total_ready_contracts:int, completed_contracts:int, partially_completed_contracts:int,
     *     running_contracts:int, queued_contracts:int, failed_contracts:int, not_started_contracts:int,
     *     status:string, percent:int,
     * }
     */
    private function emptySummary(): array
    {
        return [
            'total_ready_contracts' => 0,
            'completed_contracts' => 0,
            'partially_completed_contracts' => 0,
            'running_contracts' => 0,
            'queued_contracts' => 0,
            'failed_contracts' => 0,
            'not_started_contracts' => 0,
            'status' => 'not_started',
            'percent' => 0,
        ];
    }

    /**
     * @param  Collection<int, object{contract_id:int, tool_id:int, status:string, analysis_run_id:int}>  $toolRows  This one contract's own rows only.
     */
    private function classifyFromRows(Collection $toolRows, int $requiredCount): string
    {
        $succeeded = $toolRows->where('status', AnalysisContractRun::STATUS_SUCCEEDED)->count();
        $running = $toolRows->where('status', AnalysisContractRun::STATUS_RUNNING)->count();
        $queued = $toolRows->where('status', AnalysisContractRun::STATUS_PENDING)->count();
        $failed = $toolRows->whereIn('status', self::NON_SUCCESS_TERMINAL_STATUSES)->count();

        return $this->classifyContractStatus($succeeded, $running, $queued, $failed, $requiredCount);
    }

    /**
     * One contract's status, from its own real per-required-tool counts —
     * the single rule this whole dashboard uses, whether called from a
     * bulk dataset summary or the per-contract detail table.
     *
     *  - running: at least one required tool is currently running for
     *    this contract — checked first, even above a full completion
     *    count, because the *latest* row per tool is what every count
     *    here is built from (see latestToolRuns()): a tool being
     *    re-run (e.g. after "إعادة تحليل الجميع") is no longer counted as
     *    succeeded once a fresh row exists for it, so "running" and
     *    "all succeeded" can never both be true for the same tool at
     *    once — but can still coexist across *different* required tools
     *    for the same contract, and running is always the more relevant
     *    signal to show.
     *  - completed: every required tool's latest status is succeeded.
     *  - partially_completed: at least one required tool succeeded, but
     *    not all of them (whatever remains may be queued, failed, or
     *    never attempted).
     *  - queued: nothing succeeded and nothing is running, but at least
     *    one required tool has a row sitting at pending.
     *  - failed: nothing succeeded, nothing running, nothing queued, but
     *    at least one required tool's latest row is failed/skipped/
     *    cancelled.
     *  - not_started: no required tool has ever been attempted for this
     *    contract at all.
     */
    private function classifyContractStatus(int $succeeded, int $running, int $queued, int $failed, int $requiredCount): string
    {
        return match (true) {
            $running > 0 => 'running',
            $requiredCount > 0 && $succeeded === $requiredCount => 'completed',
            $succeeded > 0 => 'partially_completed',
            $queued > 0 => 'queued',
            $failed > 0 => 'failed',
            default => 'not_started',
        };
    }

    /**
     * A Dataset's own 5-state overall status, folded from its ready
     * contracts' 6-state statuses above (a dataset with only queued-but-
     * nothing-running contracts, and nothing completed/partial/failed
     * either, reads as "not_started" at this coarser granularity — see
     * this class's own DATASET_STATUSES vs CONTRACT_STATUSES docblocks).
     *
     *  - running: any contract is currently running.
     *  - failed: no contract is running, but at least one has failed work
     *    and *nothing has ever completed or partially completed* — a
     *    dataset with any real completed progress is reported as
     *    partially_completed instead, even if it also has failures,
     *    since "some real progress exists" is the more useful signal for
     *    an operator scanning the table.
     *  - completed: every ready contract is itself completed.
     *  - partially_completed: at least one contract completed or
     *    partially completed, but not every one has.
     *  - not_started: none of the above — nothing has completed,
     *    partially completed, failed, or is currently running (only
     *    queued and/or not-started contracts remain, or there are no
     *    ready contracts at all).
     */
    private function classifyDatasetStatus(array $summary): string
    {
        return match (true) {
            $summary['running_contracts'] > 0 => 'running',
            $summary['total_ready_contracts'] > 0 && $summary['completed_contracts'] === $summary['total_ready_contracts'] => 'completed',
            $summary['completed_contracts'] > 0 || $summary['partially_completed_contracts'] > 0 => 'partially_completed',
            $summary['failed_contracts'] > 0 => 'failed',
            default => 'not_started',
        };
    }
}
