<?php

namespace App\Jobs\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use Illuminate\Bus\Batch;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Moves one AnalysisRun from "queued" to "running" and dispatches one
 * Bus::batch() of App\Jobs\Analysis\AnalyzeContractWithToolJob — one batch
 * per run, exactly as required (never one ad-hoc job dispatch per
 * contract outside a batch). allowFailures() so one contract's tool
 * failure never cancels the rest; App\Jobs\Analysis\FinalizeAnalysisRunJob
 * always runs afterward via finally(), success or not.
 */
class DispatchAnalysisRunJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $tries = 1;

    public function __construct(public int $analysisRunId)
    {
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [new WithoutOverlapping('analysis-run-'.$this->analysisRunId)];
    }

    public function handle(): void
    {
        $run = AnalysisRun::find($this->analysisRunId);

        if (! $run || $run->status !== AnalysisRun::STATUS_QUEUED) {
            Log::info('DispatchAnalysisRunJob: run is not queued, skipping', [
                'analysis_run_id' => $this->analysisRunId,
                'status' => $run?->status,
            ]);

            return;
        }

        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => $run->started_at ?? now()]);

        $pendingIds = AnalysisContractRun::query()
            ->where('analysis_run_id', $run->id)
            ->where('status', AnalysisContractRun::STATUS_PENDING)
            ->pluck('id');

        if ($pendingIds->isEmpty()) {
            FinalizeAnalysisRunJob::dispatch($run->id);

            return;
        }

        $jobs = $pendingIds->map(fn (int $contractRunId) => new AnalyzeContractWithToolJob($contractRunId))->all();

        Bus::batch($jobs)
            ->allowFailures()
            ->name('analysis-run-'.$run->id)
            ->finally(function (Batch $batch) use ($run) {
                FinalizeAnalysisRunJob::dispatch($run->id);
            })
            ->catch(function (Batch $batch, Throwable $exception) use ($run) {
                Log::error('AnalysisRun batch reported an exception', [
                    'analysis_run_id' => $run->id,
                    'error' => $exception->getMessage(),
                ]);
            })
            ->dispatch();
    }
}
