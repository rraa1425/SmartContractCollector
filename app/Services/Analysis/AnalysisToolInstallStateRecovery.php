<?php

namespace App\Services\Analysis;

use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Self-healing backstop for D2 install state — runs lazily on read
 * (App\Http\Controllers\Admin\AnalysisToolsController::index()/
 * install()/installStatus()); there is no scheduled command, no cron, no
 * extra worker. App\Jobs\Analysis\InstallAnalysisToolJob::failed() is the
 * fast path for a job that threw; this class exists only for what that
 * path could not reach — the worker process was killed outright, or every
 * retry inside failed()'s own write was itself exhausted.
 *
 * A pending/installing/verifying state is only ever recovered to failed
 * when BOTH of these hold:
 *  - it has been active longer than a safe threshold, comfortably beyond
 *    InstallAnalysisToolJob's own timeout, so it can never legitimately
 *    still be in progress; AND
 *  - there is no matching row left in the database queue's `jobs` table
 *    for this exact tool (that table holds both queued-and-waiting and
 *    reserved-and-currently-processing rows until the job finishes or is
 *    moved to failed_jobs, so its absence is a strong "nothing is
 *    actually running" signal).
 *
 * Deliberately conservative: if either check cannot be made confidently
 * (unparsable timestamp, non-database queue connection, a query error),
 * this class does nothing rather than risk false-recovering a genuinely
 * active install.
 */
class AnalysisToolInstallStateRecovery
{
    /**
     * Comfortably above InstallAnalysisToolJob's own $timeout (360s) plus
     * the database queue's default retry_after (90s) — a state can never
     * legitimately still be "in progress" this long without a live job
     * row backing it.
     */
    private const STALE_THRESHOLD_SECONDS = 900;

    public function __construct(private readonly AnalysisToolInstallFailureRecorder $recorder)
    {
    }

    public function recoverIfStale(AnalysisTool $tool): void
    {
        $state = $tool->installState();
        $status = $state['status'] ?? null;

        if (! in_array($status, AnalysisTool::INSTALL_ACTIVE_STATUSES, true)) {
            return;
        }

        $startedAt = $state['started_at'] ?? null;

        if ($startedAt === null || ! $this->isStale($startedAt)) {
            return;
        }

        if ($this->hasQueuedOrReservedJob($tool)) {
            // A real attempt is plausibly still queued or running for
            // this exact tool — never false-recover while that's
            // possible.
            return;
        }

        $lock = Cache::lock('analysis-tool-install-'.$tool->key, 10);

        if (! $lock->get()) {
            // Something is actively holding the install lock right now —
            // leave it alone; that attempt owns the state.
            return;
        }

        try {
            $this->recorder->recordFailureIfActive($tool, 'stale_no_active_job');
        } finally {
            $lock->release();
        }
    }

    private function isStale(string $startedAtIso): bool
    {
        try {
            $startedAt = Carbon::parse($startedAtIso);
        } catch (Throwable) {
            // Unparsable timestamp -> cannot confidently judge staleness
            // -> never auto-recover.
            return false;
        }

        return $startedAt->diffInSeconds(now(), true) >= self::STALE_THRESHOLD_SECONDS;
    }

    /**
     * Whether the database queue still holds a row (queued OR reserved)
     * for InstallAnalysisToolJob targeting this exact tool. Conservative
     * by design: returns true (i.e. "assume a job might exist, don't
     * recover") whenever this cannot be verified — a non-database queue
     * connection, or any query failure.
     */
    private function hasQueuedOrReservedJob(AnalysisTool $tool): bool
    {
        // Checks the *configured* "database" queue connection directly —
        // never config('queue.default') — because InstallAnalysisToolJob
        // is always dispatched via plain ::dispatch() with no
        // ->onConnection() override anywhere in the codebase, so in
        // production (QUEUE_CONNECTION=database per .env.example) that
        // is exactly where it lands, regardless of what the *currently
        // active default* happens to be named. Gating on queue.default
        // was a defect: phpunit.xml deliberately sets
        // QUEUE_CONNECTION=sync for the test suite's own unrelated
        // convenience (so most feature tests don't need Queue::fake()),
        // which made this always take the conservative "assume a job
        // exists" branch — even in a test that had explicitly pushed a
        // real row onto the "database" connection specifically to prove
        // the opposite. Checking the connection's own configured driver
        // is unaffected by that environment default and still fails safe
        // (returns true) if the "database" queue connection were ever
        // misconfigured or removed from config/queue.php.
        if (config('queue.connections.database.driver') !== 'database') {
            return true;
        }

        $connectionName = config('queue.connections.database.connection');
        $table = config('queue.connections.database.table', 'jobs');

        try {
            $rows = DB::connection($connectionName)
                ->table($table)
                ->where('payload', 'like', '%'.class_basename(InstallAnalysisToolJob::class).'%')
                ->get(['payload']);

            foreach ($rows as $row) {
                $decoded = json_decode((string) $row->payload, true);
                $command = $decoded['data']['command'] ?? null;

                // The job's payload is a PHP-serialized string embedded
                // as a JSON string value; after json_decode() it is a
                // plain string again, so a simple property-value regex
                // (no further escaping concerns) reliably recovers the
                // exact analysisToolId this queued/reserved row targets.
                if (is_string($command)
                    && preg_match('/"analysisToolId";i:(\d+);/', $command, $matches) === 1
                    && (int) $matches[1] === $tool->id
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
