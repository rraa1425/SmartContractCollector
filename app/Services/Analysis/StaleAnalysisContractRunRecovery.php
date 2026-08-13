<?php

namespace App\Services\Analysis;

use App\Jobs\Analysis\AnalyzeContractWithToolJob;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Explicit, admin-triggered recovery for an analysis_contract_runs row
 * genuinely stuck at status=running — e.g. the worker process that was
 * executing it died outright (killed, OOM, server restart) before it ever
 * reached a terminal write, or before App\Jobs\Analysis\
 * AnalyzeContractWithToolJob's own handle()/failed() lifecycle existed to
 * catch that. Never runs automatically: only App\Console\Commands\
 * RecoverStaleAnalysisRuns (an explicit admin command) ever calls this —
 * there is no scheduled task, no cron, and ordinary job dispatch never
 * touches a running row (see that job's own handle() docblock: it only
 * ever starts from pending).
 *
 * A row is only ever a "stale candidate" once it has been running longer
 * than config('analysis.stale_running_threshold_seconds') — deliberately
 * kept comfortably above config('analysis.contract_run_lock_expiry_seconds')
 * so a row can never be mistaken as stale while its own WithoutOverlapping
 * lock could still legitimately be held by a genuinely in-flight
 * execution.
 *
 * Recovery itself is a single atomic UPDATE ... WHERE (never a
 * read-then-write) so two concurrent recovery attempts for the same row
 * can never both "win" — only the first one to run its UPDATE actually
 * changes any rows; the second's UPDATE affects zero rows and is a safe
 * no-op. Also guarded against taking over a row that merely *looks* stale
 * by the clock but still has a real queued/reserved job for it sitting in
 * the database queue (mirrors the exact same defense already used by
 * App\Services\Analysis\AnalysisToolInstallStateRecovery for D2 installs).
 */
class StaleAnalysisContractRunRecovery
{
    /**
     * Read-only — never writes anything. Used by both the console
     * command's default (dry-run) preview and internally by recoverStale()
     * before any write.
     *
     * @return Collection<int, AnalysisContractRun>
     */
    public function staleCandidates(): Collection
    {
        return $this->staleQuery()->orderBy('id')->get();
    }

    /**
     * Recovers every genuinely stale candidate: atomically transitions it
     * back to pending (or, if its parent AnalysisRun was itself cancelled
     * in the meantime, directly to cancelled — never resurrects a
     * deliberately cancelled run) and re-dispatches through the exact same
     * batched pathway a fresh run would use, so App\Jobs\Analysis\
     * FinalizeAnalysisRunJob is guaranteed to fire again once the
     * recovered row reaches a terminal state.
     *
     * @return array{recovered: list<int>, cancelled: list<int>, skipped_active: list<int>, runs_resumed: list<int>}
     */
    public function recoverStale(): array
    {
        $recovered = [];
        $cancelledInstead = [];
        $skippedActive = [];
        $runIdsToResume = [];

        foreach ($this->staleCandidates() as $candidate) {
            if ($this->hasQueuedOrReservedJob($candidate->id)) {
                // A real job for this exact contract-run is plausibly still
                // queued or actively being processed — never take it over
                // while that is possible.
                $skippedActive[] = $candidate->id;

                continue;
            }

            $run = AnalysisRun::find($candidate->analysis_run_id);

            if ($run !== null && $run->status === AnalysisRun::STATUS_CANCELLED) {
                // The parent run was deliberately cancelled while this row
                // was mid-flight (App\Services\Analysis\AnalysisRunService
                // ::cancel() only ever cancels *pending* contract-runs, by
                // design, since an already-running tool invocation cannot
                // itself be interrupted) — recovery must finish what
                // cancellation started, never resurrect it back into the
                // active pipeline.
                $affected = AnalysisContractRun::query()
                    ->where('id', $candidate->id)
                    ->where('status', AnalysisContractRun::STATUS_RUNNING)
                    ->where('started_at', '<=', $this->staleCutoff())
                    ->update(['status' => AnalysisContractRun::STATUS_CANCELLED, 'completed_at' => now()]);

                if ($affected === 1) {
                    $cancelledInstead[] = $candidate->id;
                }

                continue;
            }

            // The atomic ownership transition: only ever affects a row
            // still exactly matching (running, started before the cutoff)
            // at the moment this UPDATE executes — a concurrent second
            // caller's identical UPDATE will affect 0 rows once this one
            // commits, which is what makes this idempotent under
            // concurrency without any separate lock.
            $affected = AnalysisContractRun::query()
                ->where('id', $candidate->id)
                ->where('status', AnalysisContractRun::STATUS_RUNNING)
                ->where('started_at', '<=', $this->staleCutoff())
                ->update([
                    'status' => AnalysisContractRun::STATUS_PENDING,
                    'started_at' => null,
                    'failure_category' => null,
                ]);

            if ($affected === 1) {
                $recovered[] = $candidate->id;
                $runIdsToResume[$candidate->analysis_run_id] = $candidate->analysis_run_id;
            }
        }

        $runsResumed = [];

        foreach ($runIdsToResume as $runId) {
            $run = AnalysisRun::find($runId);

            if ($run === null) {
                continue;
            }

            try {
                // Reuses the existing "queue worker died mid-batch" resume
                // path verbatim (App\Services\Analysis\AnalysisRunService::
                // resumePending()) — this is the same mechanism a fresh
                // dispatch uses (Bus::batch(...)->finally(...) ->
                // FinalizeAnalysisRunJob), so the recovered row's eventual
                // terminal state correctly re-triggers finalization for its
                // run, exactly like normal processing. Never an ad hoc,
                // separately-invented batch.
                app(AnalysisRunService::class)->resumePending($run);
                $runsResumed[] = $run->id;
            } catch (Throwable $e) {
                Log::error('StaleAnalysisContractRunRecovery: could not resume run after recovering stale contract-run(s)', [
                    'analysis_run_id' => $run->id,
                    'exception' => $e::class,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [
            'recovered' => $recovered,
            'cancelled' => $cancelledInstead,
            'skipped_active' => $skippedActive,
            'runs_resumed' => $runsResumed,
        ];
    }

    /**
     * @return Builder<AnalysisContractRun>
     */
    private function staleQuery(): Builder
    {
        return AnalysisContractRun::query()
            ->where('status', AnalysisContractRun::STATUS_RUNNING)
            ->where('started_at', '<=', $this->staleCutoff());
    }

    private function staleCutoff(): \Illuminate\Support\Carbon
    {
        return now()->subSeconds((int) config('analysis.stale_running_threshold_seconds'));
    }

    /**
     * Whether the database queue still holds a row (queued OR reserved)
     * for AnalyzeContractWithToolJob targeting this exact contract-run id.
     * Deliberately conservative — returns true ("assume a job might exist,
     * don't recover") whenever this cannot be verified: a non-database
     * queue connection, or any query failure. Same technique already used
     * by App\Services\Analysis\AnalysisToolInstallStateRecovery for D2
     * installs, adapted to this job's own constructor property.
     */
    private function hasQueuedOrReservedJob(int $contractRunId): bool
    {
        if (config('queue.connections.database.driver') !== 'database') {
            return true;
        }

        $connectionName = config('queue.connections.database.connection');
        $table = config('queue.connections.database.table', 'jobs');

        try {
            $rows = DB::connection($connectionName)
                ->table($table)
                ->where('payload', 'like', '%'.class_basename(AnalyzeContractWithToolJob::class).'%')
                ->get(['payload']);

            foreach ($rows as $row) {
                $decoded = json_decode((string) $row->payload, true);
                $command = $decoded['data']['command'] ?? null;

                // The job's payload is a PHP-serialized string embedded as
                // a JSON string value; after json_decode() it is a plain
                // string again, so a simple property-value regex reliably
                // recovers the exact analysisContractRunId this
                // queued/reserved row targets.
                if (is_string($command)
                    && preg_match('/"analysisContractRunId";i:(\d+);/', $command, $matches) === 1
                    && (int) $matches[1] === $contractRunId
                ) {
                    return true;
                }
            }

            return false;
        } catch (Throwable) {
            return true;
        }
    }
}
