<?php

namespace App\Services\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use Illuminate\Support\Collection;

/**
 * The single place that resolves, for one or many contracts, which
 * analysis action to show ("تحليل العقد" / "عرض حالة التحليل" / "متابعة
 * التحليل" / "عرض نتيجة التحليل" / "عرض تفاصيل الفشل") and which run that
 * action should link to.
 *
 * Before this existed, the same query was inlined directly inside
 * resources/views/verify/show.blade.php (a two-state active/not-active
 * check only) and resources/views/contracts/show.blade.php (no check at
 * all — always "تحليل العقد"). Both now call resolveMany()/resolveOne()
 * instead, so the real eligibility/active/completed/failed rules live in
 * exactly one place.
 *
 * Purely read-only: never dispatches, retries, cancels, or recreates a
 * run — a projection over App\Models\AnalysisRun / AnalysisContractRun,
 * the same tables App\Services\Analysis\AnalysisRunService already owns
 * writing to. Never modifies a historical record.
 */
class ContractAnalysisStateResolver
{
    /**
     * "No previous analysis" — eligible, nothing to show but "تحليل العقد".
     */
    public const ACTION_START = 'start';

    /**
     * Not eligible for analysis right now (not verified / no source / tool
     * disabled or not ready) and no previous run exists either.
     */
    public const ACTION_INELIGIBLE = 'ineligible';

    /**
     * The most relevant run is queued, or its most recent terminal outcome
     * was "cancelled" — both point at the same "عرض حالة التحليل" action,
     * since the run's own status page already renders either state
     * correctly.
     */
    public const ACTION_VIEW_STATUS = 'view_status';

    /**
     * The most relevant run is currently running — "متابعة التحليل".
     */
    public const ACTION_CONTINUE = 'continue';

    /**
     * This contract's own row in the most relevant run genuinely
     * succeeded — "عرض نتيجة التحليل".
     */
    public const ACTION_VIEW_RESULT = 'view_result';

    /**
     * This contract's own row in the most relevant run genuinely failed —
     * "عرض تفاصيل الفشل".
     */
    public const ACTION_VIEW_FAILURE = 'view_failure';

    /**
     * Tool keys this application actually knows how to run against
     * Solidity source today (see App\Services\Analysis\
     * ToolRawOutputParser::parseSlitherOutput()/parseSolhintOutput()) —
     * shared with App\Http\Controllers\Admin\ContractAnalysisController's
     * tool list and App\Services\Analysis\AnalysisDashboardService's
     * Analysis Operations dashboard so a tool that is merely "enabled" in
     * the catalogue (App\Models\AnalysisTool) but has no real adapter is
     * never offered as if it were operational.
     *
     * @var list<string>
     */
    public const OPERATIONAL_TOOL_KEYS = ['slither', 'solhint'];

    /**
     * Same eligibility rule as App\Http\Controllers\Admin\
     * ContractAnalysisController used to compute privately — a contract
     * must be verified (verification_status = Ready), have at least one
     * source file, and the tool (Slither, resolved by key when not
     * supplied) must be enabled and confirmed available.
     *
     * @return array{eligible: bool, reason: ?string, tool: ?AnalysisTool}
     */
    public function eligibility(Contract $contract, ?AnalysisTool $tool = null): array
    {
        if ($contract->verification_status !== 'Ready') {
            return ['eligible' => false, 'reason' => 'not_verified', 'tool' => $tool];
        }

        if (empty($contract->source_files)) {
            return ['eligible' => false, 'reason' => 'no_source', 'tool' => $tool];
        }

        $tool ??= AnalysisTool::query()->where('key', 'slither')->first();

        if ($tool === null || ! $tool->is_enabled) {
            return ['eligible' => false, 'reason' => 'tool_disabled', 'tool' => $tool];
        }

        if ($tool->last_checked_status !== AnalysisTool::STATUS_AVAILABLE) {
            return ['eligible' => false, 'reason' => 'tool_not_ready', 'tool' => $tool];
        }

        return ['eligible' => true, 'reason' => null, 'tool' => $tool];
    }

    /**
     * Batched, N+1-safe resolution for a whole list of contracts (a
     * verification report's table, the central "عمليات التحليل" page's
     * eligible-contracts list, ...). One query for every AnalysisContractRun
     * row touching any of these contracts (across every tool/run type —
     * never scoped to Slither alone, since a dataset-wide full_audit run
     * touching this contract is just as real), grouped in PHP — never one
     * query per contract. Callers are expected to pass an already-bounded
     * (paginated) $contracts collection.
     *
     * @param  Collection<int, Contract>  $contracts
     * @return array<int, array{
     *     action: string, run: ?AnalysisRun, secondary_run: ?AnalysisRun,
     *     eligible: bool, ineligible_reason: ?string, completed_result_count: int,
     * }>
     */
    public function resolveMany(Collection $contracts, ?AnalysisTool $tool = null): array
    {
        if ($contracts->isEmpty()) {
            return [];
        }

        $tool ??= AnalysisTool::query()->where('key', 'slither')->first();
        $contractIds = $contracts->pluck('id')->all();

        $contractRunsByContract = AnalysisContractRun::query()
            ->whereIn('contract_id', $contractIds)
            ->with('run')
            ->orderByDesc('id')
            ->get()
            ->groupBy('contract_id');

        $states = [];

        foreach ($contracts as $contract) {
            $rows = $contractRunsByContract->get($contract->id, collect());
            $states[$contract->id] = $this->resolveFromRows($contract, $rows, $tool);
        }

        return $states;
    }

    /**
     * @return array{action: string, run: ?AnalysisRun, secondary_run: ?AnalysisRun, eligible: bool, ineligible_reason: ?string, completed_result_count: int}
     */
    public function resolveOne(Contract $contract, ?AnalysisTool $tool = null): array
    {
        return $this->resolveMany(collect([$contract]), $tool)[$contract->id];
    }

    /**
     * @param  Collection<int, AnalysisContractRun>  $rows  Newest-first, every contract-run row for this one contract (any tool/run).
     * @return array{action: string, run: ?AnalysisRun, secondary_run: ?AnalysisRun, eligible: bool, ineligible_reason: ?string, completed_result_count: int}
     */
    private function resolveFromRows(Contract $contract, Collection $rows, ?AnalysisTool $tool): array
    {
        // Results captured for another source fingerprint are historical,
        // not a current result for this contract. Null is retained as a
        // legacy fallback for runs created before source snapshots existed.
        $rows = $rows->filter(function (AnalysisContractRun $row) use ($contract) {
            if ($row->source_fingerprint === null) {
                return true;
            }

            return $contract->source_hash !== null
                && hash_equals($contract->source_hash, $row->source_fingerprint);
        })->values();

        $latest = $rows->first();

        $latestSucceeded = $rows->first(
            fn (AnalysisContractRun $row) => $row->status === AnalysisContractRun::STATUS_SUCCEEDED && $row->run !== null
        );

        // Distinct tools this contract has ever genuinely succeeded under
        // — used to show "(×N)" next to "عرض نتيجة التحليل" when more than
        // one completed result exists, never to hide the others.
        $completedResultCount = $rows
            ->where('status', AnalysisContractRun::STATUS_SUCCEEDED)
            ->filter(fn (AnalysisContractRun $row) => $row->run !== null)
            ->pluck('run.analysis_tool_id')
            ->unique()
            ->count();

        $active = $rows->first(
            fn (AnalysisContractRun $row) => $row->run !== null && in_array($row->run->status, AnalysisRun::ACTIVE_STATUSES, true)
        );

        if ($active !== null) {
            $secondary = ($latestSucceeded !== null && $latestSucceeded->run->id !== $active->run->id)
                ? $latestSucceeded->run
                : null;

            return [
                'action' => $active->run->status === AnalysisRun::STATUS_QUEUED ? self::ACTION_VIEW_STATUS : self::ACTION_CONTINUE,
                'run' => $active->run,
                'secondary_run' => $secondary,
                'eligible' => true,
                'ineligible_reason' => null,
                'completed_result_count' => $completedResultCount,
            ];
        }

        if ($latest !== null && $latest->run !== null) {
            $action = match (true) {
                $latest->status === AnalysisContractRun::STATUS_SUCCEEDED => self::ACTION_VIEW_RESULT,
                $latest->status === AnalysisContractRun::STATUS_FAILED => self::ACTION_VIEW_FAILURE,
                default => self::ACTION_VIEW_STATUS, // cancelled / skipped / still pending with no active parent run
            };

            $secondary = ($action !== self::ACTION_VIEW_RESULT && $latestSucceeded !== null && $latestSucceeded->run->id !== $latest->run->id)
                ? $latestSucceeded->run
                : null;

            $eligibility = $this->eligibility($contract, $tool);

            return [
                'action' => $action,
                'run' => $latest->run,
                'secondary_run' => $secondary,
                'eligible' => $eligibility['eligible'],
                'ineligible_reason' => $eligibility['reason'],
                'completed_result_count' => $completedResultCount,
            ];
        }

        $eligibility = $this->eligibility($contract, $tool);

        return [
            'action' => $eligibility['eligible'] ? self::ACTION_START : self::ACTION_INELIGIBLE,
            'run' => null,
            'secondary_run' => null,
            'eligible' => $eligibility['eligible'],
            'ineligible_reason' => $eligibility['reason'],
            'completed_result_count' => 0,
        ];
    }
}
