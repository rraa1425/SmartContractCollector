<?php

namespace Tests\Feature;

use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolInstallFailureRecorder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers App\Jobs\Analysis\InstallAnalysisToolJob::failed() — the
 * lifecycle safety net that fires whenever the job's single attempt
 * ($tries = 1) is exhausted for any reason, so a D2 install can never be
 * left stuck showing "بانتظار بدء التثبيت"/"جارٍ التثبيت" forever (see the
 * incident recorded in docs/PROGRESS_LOG.md). Every test calls failed()
 * directly (never a real queue worker, never a real exception from a real
 * process) — consistent with InstallAnalysisToolJobTest's existing
 * approach for handle().
 */
class InstallAnalysisToolJobFailedTest extends TestCase
{
    use RefreshDatabase;

    public function test_failed_transitions_a_pending_state_to_failed_even_if_handle_never_ran(): void
    {
        // Simulates a crash before handle() ever started real work — the
        // controller already wrote "pending"; the job itself never got a
        // chance to run at all (e.g. the worker process died before
        // picking it up, or an exception was thrown resolving handle()'s
        // own dependencies).
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_PENDING, 'started_at' => now()->toIso8601String()]);

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('simulated: database is locked'));

        $state = $tool->fresh()->installState();
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $state['status']);
        $this->assertSame('job_failed', $state['failure_reason']);
        $this->assertNotNull($state['ended_at']);
    }

    public function test_failed_transitions_an_installing_state_to_failed(): void
    {
        // Simulates a crash while (or right after) writing the initial
        // "installing" status — the exact scenario from the reported
        // incident (SQLite "database is locked" mid-write).
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING, 'started_at' => now()->toIso8601String()]);

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('simulated: database is locked'));

        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_failed_transitions_a_verifying_state_to_failed(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_VERIFYING, 'started_at' => now()->toIso8601String()]);

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('boom'));

        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_failed_never_overwrites_an_already_installed_state(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLED,
            'version' => 'Slither 0.10.0',
            'executable_path' => '/home/user/.local/bin/slither',
        ]);

        // A late failed() call — e.g. a stray timeout exception arriving
        // after the job had already completed successfully.
        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('late failure, arrives after success'));

        $state = $tool->fresh()->installState();
        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLED, $state['status']);
        $this->assertSame('Slither 0.10.0', $state['version']);
        $this->assertArrayNotHasKey('failure_reason', $state);
    }

    public function test_failed_does_nothing_when_no_install_was_ever_attempted(): void
    {
        $tool = $this->makeSlither();
        // installState() is null — no attempt at all.

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('boom'));

        $this->assertNull($tool->fresh()->installState());
    }

    public function test_failed_retries_a_transient_persistence_failure_before_giving_up(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING, 'started_at' => now()->toIso8601String()]);

        // A recorder whose persist() throws twice (simulating SQLite
        // "database is locked") before succeeding on the third, bounded
        // attempt — proving the retry/backoff actually rides out a
        // transient failure instead of giving up immediately.
        $recorder = new class extends AnalysisToolInstallFailureRecorder
        {
            public int $attempts = 0;

            protected function persist(AnalysisTool $tool, array $state): void
            {
                $this->attempts++;

                if ($this->attempts < 3) {
                    throw new RuntimeException('database is locked');
                }

                parent::persist($tool, $state);
            }
        };

        $this->app->instance(AnalysisToolInstallFailureRecorder::class, $recorder);

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('original failure'));

        $this->assertSame(3, $recorder->attempts);
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_failed_gives_up_after_the_bounded_number_of_attempts_without_looping_forever(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING, 'started_at' => now()->toIso8601String()]);

        $recorder = new class extends AnalysisToolInstallFailureRecorder
        {
            public int $attempts = 0;

            protected function persist(AnalysisTool $tool, array $state): void
            {
                $this->attempts++;

                throw new RuntimeException('database is locked');
            }
        };

        $this->app->instance(AnalysisToolInstallFailureRecorder::class, $recorder);

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('original failure'));

        // Bounded: never more than the fixed small attempt ceiling — no
        // infinite loop.
        $this->assertSame(3, $recorder->attempts);

        // The write never succeeded, so the state is left exactly as it
        // was (still "installing") rather than silently corrupted — the
        // stale-state recovery sweep is the eventual backstop for this
        // case, covered separately.
        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLING, $tool->fresh()->installState()['status']);
    }

    public function test_failed_does_not_touch_state_while_another_attempt_holds_the_install_lock(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING, 'started_at' => now()->toIso8601String()]);

        // Simulate a second, genuinely-still-running attempt holding the
        // lock right now.
        $lock = Cache::lock('analysis-tool-install-slither', 60);
        $this->assertTrue($lock->get());

        $job = new InstallAnalysisToolJob($tool->id);
        $job->failed(new RuntimeException('a different, now-defunct attempt failed'));

        // The state must be left completely alone — the attempt that
        // actually holds the lock owns it.
        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLING, $tool->fresh()->installState()['status']);

        $lock->release();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeSlither(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'slither',
            'name' => 'Slither',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'version_command' => '--version',
            'is_enabled' => false,
        ], $overrides));
    }
}
