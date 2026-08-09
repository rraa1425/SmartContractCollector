<?php

namespace App\Jobs\Analysis;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Services\Analysis\AgreementRecordService;
use App\Services\Analysis\ConsensusLabelService;
use App\Services\Analysis\FindingNormalizationService;
use App\Services\Analysis\ToolValidationMetricService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Tallies an AnalysisRun's contract-runs into its final counters/status,
 * once every contract-run has reached a terminal state (or the run was
 * cancelled). For a benchmark-targeted run, also computes and stores the
 * App\Models\ToolValidationReport — a benchmark run's whole purpose. For a
 * Phase 1 dataset-targeted (full_audit/retry_failed) run, normalizes its
 * raw findings into App\Models\NormalizedFinding — see
 * App\Services\Analysis\FindingNormalizationService.
 */
class FinalizeAnalysisRunJob implements ShouldQueue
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
        return [new WithoutOverlapping('analysis-run-finalize-'.$this->analysisRunId)];
    }

    public function handle(ToolValidationMetricService $metrics, FindingNormalizationService $normalizer, AgreementRecordService $agreement, ConsensusLabelService $consensusLabels): void
    {
        $run = AnalysisRun::find($this->analysisRunId);

        if (! $run || $run->status === AnalysisRun::STATUS_CANCELLED) {
            return;
        }

        $counts = DB::table('analysis_contract_runs')
            ->where('analysis_run_id', $run->id)
            ->selectRaw("
                SUM(CASE WHEN status = 'pending' OR status = 'running' THEN 1 ELSE 0 END) as unfinished,
                SUM(CASE WHEN status = 'succeeded' THEN 1 ELSE 0 END) as succeeded,
                SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed,
                SUM(CASE WHEN status = 'skipped' OR status = 'cancelled' THEN 1 ELSE 0 END) as skipped,
                COALESCE(SUM(findings_count), 0) as findings_total
            ")
            ->first();

        if ((int) $counts->unfinished > 0) {
            // Not actually done yet (a batch job is still mid-flight) —
            // nothing to finalize right now.
            return;
        }

        $succeeded = (int) $counts->succeeded;
        $failed = (int) $counts->failed;
        $skipped = (int) $counts->skipped;
        $processed = $succeeded + $failed + $skipped;

        $status = match (true) {
            $failed > 0 && $succeeded === 0 => AnalysisRun::STATUS_FAILED,
            $failed > 0 => AnalysisRun::STATUS_COMPLETED_WITH_FAILURES,
            default => AnalysisRun::STATUS_COMPLETED,
        };

        $run->update([
            'status' => $status,
            'completed_at' => in_array($status, [AnalysisRun::STATUS_COMPLETED, AnalysisRun::STATUS_COMPLETED_WITH_FAILURES], true) ? now() : $run->completed_at,
            'failed_at' => $status === AnalysisRun::STATUS_FAILED ? now() : null,
            'contracts_processed' => $processed,
            'contracts_succeeded' => $succeeded,
            'contracts_failed' => $failed,
            'findings_count' => (int) $counts->findings_total,
        ]);

        if ($run->benchmark_dataset_id !== null && $succeeded > 0) {
            try {
                $metrics->compute($run->fresh());
            } catch (Throwable $exception) {
                Log::error('FinalizeAnalysisRunJob: computing tool validation metrics failed', [
                    'analysis_run_id' => $run->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($run->dataset_id !== null && $succeeded > 0) {
            try {
                $normalizer->normalizeForRun($run->fresh());
            } catch (Throwable $exception) {
                Log::error('FinalizeAnalysisRunJob: normalizing findings failed', [
                    'analysis_run_id' => $run->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }

        if ($run->dataset_id !== null) {
            // Recomputed at the dataset level (not just this run) — a new
            // tool's results changes agreement for every category on every
            // contract, not only the ones this specific run touched.
            try {
                $dataset = \App\Models\Dataset::findOrFail($run->dataset_id);
                $agreement->computeForDataset($dataset);

                // Only the two tiers Phase 2 batch 6 allows without human
                // review (unanimous_positive, full-coverage
                // unanimous_negative) — everything else waits for the
                // Conflict Queue / adjudication workflow.
                $consensusLabels->syncAutomaticForDataset($dataset);
            } catch (Throwable $exception) {
                Log::error('FinalizeAnalysisRunJob: computing agreement records/consensus labels failed', [
                    'analysis_run_id' => $run->id,
                    'error' => $exception->getMessage(),
                ]);
            }
        }
    }
}
