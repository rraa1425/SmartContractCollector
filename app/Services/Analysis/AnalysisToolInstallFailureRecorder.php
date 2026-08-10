<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * The one place that safely transitions a D2 install state from an active
 * status (pending/installing/verifying) to failed. Shared by two callers
 * that both need exactly this behavior — App\Jobs\Analysis\
 * InstallAnalysisToolJob::failed() (the fast path, run whenever the job
 * itself throws) and App\Services\Analysis\AnalysisToolInstallStateRecovery
 * (the last-resort backstop for a state that failed() itself never
 * reached, e.g. because the worker process was killed) — so the two rules
 * that matter most are implemented exactly once:
 *
 *  - Never overwrites a state that has already moved on to installed (or
 *    is already failed) — always re-reads the tool fresh from the
 *    database immediately before writing, never trusts a possibly-stale
 *    in-memory copy.
 *  - The write itself gets a small, strictly bounded retry with backoff
 *    (never infinite, never retries the installation itself) to ride out
 *    a transient database error — chiefly SQLite's "database is locked",
 *    which is exactly what left a previous install stuck on "pending"
 *    forever before this class existed.
 *
 * Only ever writes a fixed, safe failure_reason code from
 * App\Models\AnalysisTool::INSTALL_FAILURE_REASONS — never an exception
 * message, stack trace, or raw process output.
 */
class AnalysisToolInstallFailureRecorder
{
    private const MAX_WRITE_ATTEMPTS = 3;

    public function recordFailureIfActive(AnalysisTool $tool, string $reason): void
    {
        $fresh = $tool->fresh();

        if ($fresh === null) {
            // The tool row no longer exists — nothing to transition.
            return;
        }

        $status = $fresh->installState()['status'] ?? null;

        if (! in_array($status, AnalysisTool::INSTALL_ACTIVE_STATUSES, true)) {
            // Already installed, already failed, or never attempted —
            // never overwritten here.
            return;
        }

        $this->writeWithRetry($fresh, [
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'ended_at' => now()->toIso8601String(),
            'failure_reason' => $reason,
            'manual_command' => null,
        ]);
    }

    /**
     * @param  array<string, mixed>  $state
     */
    protected function writeWithRetry(AnalysisTool $tool, array $state): void
    {
        $lastException = null;

        for ($attempt = 1; $attempt <= self::MAX_WRITE_ATTEMPTS; $attempt++) {
            try {
                $this->persist($tool, $state);

                return;
            } catch (Throwable $e) {
                $lastException = $e;

                if ($attempt < self::MAX_WRITE_ATTEMPTS) {
                    // Short, increasing backoff only — bounded to a
                    // handful of attempts, never a loop that could spin
                    // indefinitely.
                    usleep(20_000 * $attempt);
                }
            }
        }

        // Every attempt failed. Give up silently as far as the tool row
        // is concerned — App\Services\Analysis\
        // AnalysisToolInstallStateRecovery is the eventual backstop that
        // will still recover this state later, once it is stale enough
        // and no queued/reserved job remains for it. Only the exception
        // class is logged, never its message (which, for a database
        // error, could echo back SQL/bound values).
        Log::error('Analysis tool install: could not persist failure state after retries', [
            'tool_key' => $tool->key,
            'exception' => $lastException !== null ? $lastException::class : 'unknown',
        ]);
    }

    /**
     * Extracted as its own (overridable) step purely so tests can exercise
     * the retry/backoff loop above deterministically — a real SQLite
     * "database is locked" error cannot be reproduced reliably inside a
     * single-process test run.
     *
     * @param  array<string, mixed>  $state
     */
    protected function persist(AnalysisTool $tool, array $state): void
    {
        $tool->recordInstallState($state);
    }
}
