<?php

namespace App\Services\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Read-only projection for one contract's cross-tool analysis report.
 *
 * AnalysisRun intentionally remains one tool execution. This service selects
 * the latest attempt and latest successful attempt per operational tool for
 * the contract's current source fingerprint, so the UI can aggregate tools
 * without rewriting or duplicating immutable run history.
 */
class ContractAnalysisReportService
{
    /**
     * @return array{
     *     tools: Collection<int, array<string, mixed>>,
     *     tools_total: int,
     *     tools_completed: int,
     *     tools_active: int,
     *     tools_failed: int,
     *     tools_not_started: int,
     *     overall_status: string,
     *     current_run_ids: list<int>
     * }
     */
    public function build(Contract $contract): array
    {
        $tools = AnalysisTool::query()
            ->whereIn('key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->where(function ($query) use ($contract) {
                $query->where(function ($ready) {
                    $ready->where('is_enabled', true)
                        ->where('last_checked_status', AnalysisTool::STATUS_AVAILABLE);
                })->orWhereHas('runs', function ($runs) use ($contract) {
                    $runs->whereHas('contractRuns', fn ($rows) => $rows->where('contract_id', $contract->id));
                });
            })
            ->orderBy('group_key')
            ->orderBy('name')
            ->get();

        $latestAttempts = $this->latestRows($contract, false)
            ->keyBy(fn (AnalysisContractRun $row) => $row->run->analysis_tool_id);
        $latestSuccesses = $this->latestRows($contract, true)
            ->keyBy(fn (AnalysisContractRun $row) => $row->run->analysis_tool_id);

        $toolRows = $tools->map(function (AnalysisTool $tool) use ($latestAttempts, $latestSuccesses) {
            /** @var AnalysisContractRun|null $latestAttempt */
            $latestAttempt = $latestAttempts->get($tool->id);
            /** @var AnalysisContractRun|null $latestSuccess */
            $latestSuccess = $latestSuccesses->get($tool->id);

            $isCurrentResult = $latestAttempt !== null
                && $latestAttempt->status === AnalysisContractRun::STATUS_SUCCEEDED
                && in_array($latestAttempt->run->status, [
                    AnalysisRun::STATUS_COMPLETED,
                    AnalysisRun::STATUS_COMPLETED_WITH_FAILURES,
                ], true);

            return [
                'tool' => $tool,
                'status' => $latestAttempt?->status ?? 'not_started',
                'latest_attempt' => $latestAttempt,
                'latest_success' => $latestSuccess,
                'current_result' => $isCurrentResult ? $latestAttempt : null,
                'version' => $latestAttempt?->run->tool_version ?? $tool->last_checked_version,
            ];
        })->values();

        $completed = $toolRows->where('status', AnalysisContractRun::STATUS_SUCCEEDED)->count();
        $active = $toolRows->whereIn('status', [
            AnalysisContractRun::STATUS_PENDING,
            AnalysisContractRun::STATUS_RUNNING,
        ])->count();
        $notStarted = $toolRows->where('status', 'not_started')->count();
        $failed = $toolRows->count() - $completed - $active - $notStarted;
        $total = $toolRows->count();

        $overallStatus = match (true) {
            $total === 0 || $notStarted === $total => 'not_started',
            $completed === $total => 'completed',
            $active > 0 => 'running',
            $completed > 0 => 'partially_completed',
            default => 'failed',
        };

        return [
            'tools' => $toolRows,
            'tools_total' => $total,
            'tools_completed' => $completed,
            'tools_active' => $active,
            'tools_failed' => $failed,
            'tools_not_started' => $notStarted,
            'overall_status' => $overallStatus,
            'current_run_ids' => $toolRows
                ->pluck('current_result.run.id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->values()
                ->all(),
        ];
    }

    /**
     * @return Collection<int, AnalysisContractRun>
     */
    private function latestRows(Contract $contract, bool $successfulOnly): Collection
    {
        $ids = $this->latestRowIds($contract, $successfulOnly);

        return AnalysisContractRun::query()
            ->whereIn('id', $ids)
            ->with(['run.tool'])
            ->get();
    }

    private function latestRowIds(Contract $contract, bool $successfulOnly): Builder
    {
        return DB::table('analysis_contract_runs as acr')
            ->join('analysis_runs as ar', 'ar.id', '=', 'acr.analysis_run_id')
            ->join('analysis_tools as at', 'at.id', '=', 'ar.analysis_tool_id')
            ->where('acr.contract_id', $contract->id)
            ->whereIn('at.key', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS)
            ->when(
                $successfulOnly,
                fn (Builder $query) => $query->where('acr.status', AnalysisContractRun::STATUS_SUCCEEDED)
            )
            ->when(
                $contract->source_hash !== null,
                fn (Builder $query) => $query->where(function (Builder $source) use ($contract) {
                    $source->where('acr.source_fingerprint', $contract->source_hash)
                        ->orWhereNull('acr.source_fingerprint');
                }),
                fn (Builder $query) => $query->whereNull('acr.source_fingerprint')
            )
            ->groupBy('ar.analysis_tool_id')
            ->selectRaw('MAX(acr.id)');
    }
}
