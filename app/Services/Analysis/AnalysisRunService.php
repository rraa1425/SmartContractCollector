<?php

namespace App\Services\Analysis;

use App\Exceptions\Analysis\AnalysisRunException;
use App\Jobs\Analysis\DispatchAnalysisRunJob;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Creates and orchestrates one AnalysisRun — the single place that builds
 * an analysis_contract_runs row per target contract (bulk-inserted, never
 * one create() per contract) and dispatches the queue pipeline (App\Jobs\
 * Analysis\*). Shared between benchmark validation runs (Phase 2 batch 2)
 * and Phase 1 dataset audits (Phase 2 batch 3) — exactly one of
 * $dataset/$benchmarkDataset is ever supplied per run.
 *
 * Never runs a tool inline — every run is queued, even one contract's
 * worth (see the class-level rule against running analysis tools inside
 * an HTTP request).
 */
class AnalysisRunService
{
    /**
     * @return array{tool: AnalysisTool, dataset: ?Dataset, benchmarkDataset: ?BenchmarkDataset}
     */
    public function createRun(
        AnalysisTool $tool,
        string $runType,
        ?Dataset $dataset,
        ?BenchmarkDataset $benchmarkDataset,
        ?User $requestedBy,
        ?int $timeoutSeconds = null,
        ?Contract $onlyContract = null,
    ): AnalysisRun {
        if (! $tool->is_enabled) {
            throw new AnalysisRunException(__('app.analysis_run_error_tool_disabled'));
        }

        if (($dataset === null) === ($benchmarkDataset === null)) {
            throw new AnalysisRunException(__('app.analysis_run_error_invalid_target'));
        }

        // $onlyContract ("تحليل العقد" — see App\Http\Controllers\Admin\
        // ContractAnalysisController) always targets exactly one contract
        // within $dataset — never a BenchmarkDataset, and the contract must
        // genuinely belong to $dataset (never trusted from a request alone;
        // the caller resolves both via route model binding, but this is
        // re-asserted here since this method is the single place a run is
        // ever created).
        if ($onlyContract !== null && ($dataset === null || $onlyContract->dataset_id !== $dataset->id)) {
            throw new AnalysisRunException(__('app.analysis_run_error_invalid_target'));
        }

        $this->assertNoActiveRun($tool, $runType, $dataset, $benchmarkDataset, $onlyContract);

        return DB::transaction(function () use ($tool, $runType, $dataset, $benchmarkDataset, $requestedBy, $timeoutSeconds, $onlyContract) {
            $contractIds = match (true) {
                $onlyContract !== null => collect([$onlyContract->id]),
                $dataset !== null => Contract::query()->where('dataset_id', $dataset->id)->pluck('id'),
                default => BenchmarkContract::query()->where('benchmark_dataset_id', $benchmarkDataset->id)->pluck('id'),
            };

            if ($contractIds->isEmpty()) {
                throw new AnalysisRunException(__('app.analysis_run_error_no_contracts'));
            }

            $sourceFingerprints = $dataset !== null
                ? Contract::query()->whereIn('id', $contractIds)->pluck('source_hash', 'id')
                : collect();

            $run = AnalysisRun::create([
                'dataset_id' => $dataset?->id,
                'benchmark_dataset_id' => $benchmarkDataset?->id,
                'analysis_tool_id' => $tool->id,
                'tool_version' => $tool->last_checked_version,
                'run_type' => $runType,
                'status' => AnalysisRun::STATUS_QUEUED,
                'requested_by' => $requestedBy?->id,
                'contracts_total' => $contractIds->count(),
                'config_snapshot' => [
                    'timeout_seconds' => $timeoutSeconds ?? $tool->default_timeout_seconds,
                ],
            ]);

            $now = now();

            foreach ($contractIds->chunk(500) as $chunk) {
                AnalysisContractRun::insert($chunk->map(fn (int $id) => [
                    'analysis_run_id' => $run->id,
                    'contract_id' => $dataset !== null ? $id : null,
                    'source_fingerprint' => $dataset !== null ? $sourceFingerprints->get($id) : null,
                    'benchmark_contract_id' => $benchmarkDataset !== null ? $id : null,
                    'status' => AnalysisContractRun::STATUS_PENDING,
                    'findings_count' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ])->all());
            }

            return $run;
        });
    }

    public function dispatch(AnalysisRun $run): void
    {
        DispatchAnalysisRunJob::dispatch($run->id);
    }

    /**
     * The active (queued/running) single-contract run for ($tool,
     * $contract), if any — used by App\Http\Controllers\Admin\
     * ContractAnalysisController to show "متابعة التحليل" instead of
     * "تحليل العقد" when one is already in flight, and by
     * App\Services\Analysis\AnalysisRunService::assertNoActiveRun() 's
     * caller-facing counterpart (read-only, never itself a guard).
     */
    public function activeRunForContract(AnalysisTool $tool, Contract $contract): ?AnalysisRun
    {
        return AnalysisRun::query()
            ->where('analysis_tool_id', $tool->id)
            ->whereIn('status', AnalysisRun::ACTIVE_STATUSES)
            ->whereHas('contractRuns', fn ($query) => $query->where('contract_id', $contract->id))
            ->latest('id')
            ->first();
    }

    /**
     * The most recent run (any status) for ($tool, $contract) — used by the
     * start-analysis page to show a link to a just-finished/failed run
     * instead of only ever offering a fresh "تحليل العقد".
     */
    public function latestRunForContract(AnalysisTool $tool, Contract $contract): ?AnalysisRun
    {
        return AnalysisRun::query()
            ->where('analysis_tool_id', $tool->id)
            ->whereHas('contractRuns', fn ($query) => $query->where('contract_id', $contract->id))
            ->latest('id')
            ->first();
    }

    /**
     * Cancels a run that is still queued/running — pending contract-runs
     * become cancelled; already-succeeded/failed ones are untouched.
     */
    public function cancel(AnalysisRun $run): void
    {
        if (! in_array($run->status, AnalysisRun::ACTIVE_STATUSES, true)) {
            throw new AnalysisRunException(__('app.analysis_run_error_not_active'));
        }

        $run->update(['status' => AnalysisRun::STATUS_CANCELLED]);

        AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_PENDING)
            ->update(['status' => AnalysisContractRun::STATUS_CANCELLED]);
    }

    /**
     * Resets this run's failed contract-runs back to pending and
     * re-dispatches — never creates a second AnalysisRun row. A run with
     * no failed contract-runs has nothing to retry.
     */
    public function retryFailed(AnalysisRun $run): void
    {
        $failedCount = AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_FAILED)
            ->count();

        if ($failedCount === 0) {
            throw new AnalysisRunException(__('app.analysis_run_error_nothing_to_retry'));
        }

        AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_FAILED)
            ->update(['status' => AnalysisContractRun::STATUS_PENDING, 'failure_category' => null]);

        $run->update(['status' => AnalysisRun::STATUS_QUEUED]);
        $this->dispatch($run);
    }

    /**
     * Re-dispatches a run that still has pending contract-runs (e.g. the
     * queue worker died mid-batch) — never restarts already-terminal rows.
     */
    public function resumePending(AnalysisRun $run): void
    {
        $pendingCount = AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_PENDING)
            ->count();

        if ($pendingCount === 0) {
            throw new AnalysisRunException(__('app.analysis_run_error_nothing_pending'));
        }

        $run->update(['status' => AnalysisRun::STATUS_QUEUED]);
        $this->dispatch($run);
    }

    private function assertNoActiveRun(AnalysisTool $tool, string $runType, ?Dataset $dataset, ?BenchmarkDataset $benchmarkDataset, ?Contract $onlyContract = null): void
    {
        // Single-contract runs are scoped to the exact contract, not the
        // whole dataset: a dataset can have many contracts, each with its
        // own independent "تحليل العقد" run, so the plain (tool, run_type,
        // dataset) check below would incorrectly block a second *different*
        // contract's run. Joins through analysis_contract_runs (never a new
        // column) to find any still-active run whose sole target is this
        // contract for this tool — active-run status lives on AnalysisRun,
        // never inferred from AnalysisContractRun alone.
        if ($onlyContract !== null) {
            $activeForContract = AnalysisRun::query()
                ->where('analysis_tool_id', $tool->id)
                ->whereIn('status', AnalysisRun::ACTIVE_STATUSES)
                ->whereHas('contractRuns', fn ($query) => $query->where('contract_id', $onlyContract->id))
                ->exists();

            if ($activeForContract) {
                throw new AnalysisRunException(__('app.analysis_run_error_duplicate_active'));
            }

            return;
        }

        $activeExists = AnalysisRun::query()
            ->where('analysis_tool_id', $tool->id)
            ->where('run_type', $runType)
            ->whereIn('status', AnalysisRun::ACTIVE_STATUSES)
            ->when($dataset !== null, fn ($query) => $query->where('dataset_id', $dataset->id))
            ->when($benchmarkDataset !== null, fn ($query) => $query->where('benchmark_dataset_id', $benchmarkDataset->id))
            ->exists();

        if ($activeExists) {
            throw new AnalysisRunException(__('app.analysis_run_error_duplicate_active'));
        }
    }
}
