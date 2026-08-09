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
    ): AnalysisRun {
        if (! $tool->is_enabled) {
            throw new AnalysisRunException(__('app.analysis_run_error_tool_disabled'));
        }

        if (($dataset === null) === ($benchmarkDataset === null)) {
            throw new AnalysisRunException(__('app.analysis_run_error_invalid_target'));
        }

        $this->assertNoActiveRun($tool, $runType, $dataset, $benchmarkDataset);

        return DB::transaction(function () use ($tool, $runType, $dataset, $benchmarkDataset, $requestedBy, $timeoutSeconds) {
            $contractIds = $dataset !== null
                ? Contract::query()->where('dataset_id', $dataset->id)->pluck('id')
                : BenchmarkContract::query()->where('benchmark_dataset_id', $benchmarkDataset->id)->pluck('id');

            if ($contractIds->isEmpty()) {
                throw new AnalysisRunException(__('app.analysis_run_error_no_contracts'));
            }

            $run = AnalysisRun::create([
                'dataset_id' => $dataset?->id,
                'benchmark_dataset_id' => $benchmarkDataset?->id,
                'analysis_tool_id' => $tool->id,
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

    private function assertNoActiveRun(AnalysisTool $tool, string $runType, ?Dataset $dataset, ?BenchmarkDataset $benchmarkDataset): void
    {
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
