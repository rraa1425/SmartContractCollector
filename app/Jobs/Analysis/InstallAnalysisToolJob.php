<?php

namespace App\Jobs\Analysis;

use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolInstallFailureRecorder;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * D2's real, automatic "one-click install" — installs exactly one analysis
 * tool in the background, never inside the HTTP request that queued it
 * (see App\Http\Controllers\Admin\AnalysisToolsController::install()).
 *
 * A Cache::lock() (backed by the default `cache_locks` table — no new
 * migration) is the last-resort guard against two concurrent installs of
 * the same tool; the admin UI/controller already refuses a second request
 * while one is pending/installing/verifying, so this lock is a safety net,
 * not the primary defense. Always re-checks the tool live via
 * AnalysisToolRegistry::checkAvailability() first and finishes without
 * reinstalling if it is already available — never blindly re-runs pip.
 *
 * $tries = 1 deliberately: the installation itself is never retried
 * automatically (never re-runs pip on transient errors). failed() below
 * is the lifecycle safety net instead — it fires for ANY uncaught
 * exception on this single attempt, whether that happened before the
 * install even started (e.g. the database was briefly locked while
 * writing the initial "installing" status) or partway through, and makes
 * sure an active state never gets stuck forever. See
 * App\Services\Analysis\AnalysisToolInstallFailureRecorder and
 * App\Services\Analysis\AnalysisToolInstallStateRecovery for the rest of
 * this lifecycle.
 */
class InstallAnalysisToolJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, SerializesModels;

    public int $tries = 1;

    /**
     * Comfortably above AnalysisToolInstaller's own pip-install timeout
     * ceiling, so the job's own timeout is never what cuts an install
     * short.
     */
    public int $timeout = 360;

    private const LOCK_SECONDS = 360;

    public function __construct(public int $analysisToolId)
    {
    }

    public function handle(AnalysisToolRegistry $registry, AnalysisToolInstallerContract $installer): void
    {
        $tool = AnalysisTool::find($this->analysisToolId);

        if ($tool === null) {
            return;
        }

        $lock = Cache::lock('analysis-tool-install-'.$tool->key, self::LOCK_SECONDS);

        if (! $lock->get()) {
            // Another install attempt for this exact tool is already in
            // flight — do nothing and let that attempt finish; it will
            // leave the tool in installed/failed, either of which the
            // admin can act on.
            return;
        }

        try {
            $this->run($tool, $registry, $installer);
        } finally {
            $lock->release();
        }
    }

    private function run(AnalysisTool $tool, AnalysisToolRegistry $registry, AnalysisToolInstallerContract $installer): void
    {
        // Never reinstalls a tool that is already ready — re-checked live
        // via the exact same detection the "فحص التوفر" button uses, never
        // assumed from a possibly-stale DB value.
        $availability = $registry->checkAvailability($tool);

        if ($availability['status'] === AnalysisTool::STATUS_AVAILABLE) {
            $tool->recordInstallState([
                'status' => AnalysisTool::INSTALL_STATUS_INSTALLED,
                'ended_at' => now()->toIso8601String(),
                'version' => $availability['version'],
                'executable_path' => $tool->executable_path,
                'failure_reason' => null,
                'manual_command' => null,
            ]);

            return;
        }

        if (! $installer->supports($tool)) {
            $tool->recordInstallState([
                'status' => AnalysisTool::INSTALL_STATUS_FAILED,
                'ended_at' => now()->toIso8601String(),
                'failure_reason' => 'unsupported_tool',
                'manual_command' => null,
            ]);

            return;
        }

        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->toIso8601String(),
            'ended_at' => null,
            'version' => null,
            'executable_path' => null,
            'failure_reason' => null,
            'manual_command' => null,
        ]);

        $outcome = $installer->install($tool, function (string $stage) use ($tool): void {
            $tool->recordInstallState(['status' => $stage]);
        });

        if ($outcome->success) {
            $tool->recordInstallState([
                'status' => AnalysisTool::INSTALL_STATUS_INSTALLED,
                'ended_at' => now()->toIso8601String(),
                'version' => $outcome->version,
                'executable_path' => $outcome->executablePath,
                'failure_reason' => null,
                'manual_command' => null,
            ]);

            // Only now — after a real, successful post-install version
            // check — are the tool's canonical D1 columns updated.
            // is_enabled is deliberately never touched here: enabling a
            // tool for real analysis runs stays an explicit, separate
            // admin decision, unchanged from D1.
            $tool->update([
                'executable_path' => $outcome->executablePath,
                'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
                'last_checked_version' => $outcome->version,
                'last_checked_at' => now(),
            ]);

            return;
        }

        Log::warning('Analysis tool install failed', [
            'tool_key' => $tool->key,
            'reason' => $outcome->failureReason,
        ]);

        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'ended_at' => now()->toIso8601String(),
            'failure_reason' => $outcome->failureReason,
            'manual_command' => $outcome->manualCommand,
        ]);
    }

    /**
     * Laravel calls this automatically once this job's single attempt
     * ($tries = 1) is exhausted for any reason — an uncaught exception
     * anywhere in handle() (including before the lock was acquired, or
     * while writing the very first "installing" status), or a timeout.
     * This is the primary lifecycle safety net: it never leaves an
     * install stuck showing "بانتظار بدء التثبيت"/"جارٍ التثبيت" forever
     * with no way forward — see docs/PROGRESS_LOG.md's incident entry.
     *
     * Re-reads the tool fresh and only ever transitions an active state
     * (pending/installing/verifying) to failed — an already-installed (or
     * already-failed) state is never overwritten, even if this runs late.
     * Acquires the same install lock non-blocking first: if another
     * attempt genuinely holds it, this does nothing rather than race with
     * real, still-running work — App\Services\Analysis\
     * AnalysisToolInstallStateRecovery is the eventual backstop for a
     * lock that itself never gets released. Never stores the exception's
     * message, trace, or any command output — only the fixed, safe
     * 'job_failed' reason code.
     */
    public function failed(?Throwable $exception): void
    {
        $tool = AnalysisTool::find($this->analysisToolId);

        if ($tool === null) {
            return;
        }

        Log::error('Analysis tool install job failed', [
            'tool_key' => $tool->key,
            'exception' => $exception !== null ? $exception::class : 'unknown',
        ]);

        $lock = Cache::lock('analysis-tool-install-'.$tool->key, self::LOCK_SECONDS);

        if (! $lock->get()) {
            return;
        }

        try {
            app(AnalysisToolInstallFailureRecorder::class)->recordFailureIfActive($tool, 'job_failed');
        } finally {
            $lock->release();
        }
    }
}
