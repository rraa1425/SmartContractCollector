<?php

namespace Tests\Feature;

use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Models\User;
use App\Services\Analysis\AnalysisToolInstallFailureRecorder;
use App\Services\Analysis\AnalysisToolInstallStateRecovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Queue;
use RuntimeException;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\AnalysisToolInstallStateRecovery — the
 * last-resort backstop for a D2 install state that App\Jobs\Analysis\
 * InstallAnalysisToolJob::failed() itself never reached (worker process
 * killed outright, or its own retries exhausted). Only ever recovers a
 * state that is both stale AND has no queued/reserved job backing it —
 * every test here proves one side of that guard.
 */
class AnalysisToolInstallStateRecoveryTest extends TestCase
{
    use RefreshDatabase;

    private const STALE_SECONDS_AGO = 2000; // safely beyond the 900s threshold

    public function test_a_stale_active_state_with_no_queued_job_becomes_failed(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        // No row in the database queue's `jobs` table at all — nothing
        // queued or reserved for this tool.
        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $state = $tool->fresh()->installState();
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $state['status']);
        $this->assertSame('stale_no_active_job', $state['failure_reason']);
    }

    public function test_a_stale_active_state_with_a_matching_queued_job_is_left_alone(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        // A real row in the database queue table for this exact tool —
        // proves the payload-matching check, not a mock.
        Queue::connection('database')->push(new InstallAnalysisToolJob($tool->id));

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLING, $tool->fresh()->installState()['status']);
    }

    public function test_a_stale_state_with_only_a_different_tools_queued_job_still_recovers(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        $otherTool = $this->makeTool(['key' => 'mythril', 'name' => 'Mythril']);
        Queue::connection('database')->push(new InstallAnalysisToolJob($otherTool->id));

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        // The queued job belongs to a different tool id — must not be
        // mistaken for evidence that *this* tool's install is still
        // running.
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_a_recently_started_active_state_is_never_recovered(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->subSeconds(5)->toIso8601String(),
        ]);

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLING, $tool->fresh()->installState()['status']);
    }

    public function test_an_installed_state_is_never_touched_by_recovery(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLED,
            'version' => 'Slither 0.10.0',
        ]);

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLED, $tool->fresh()->installState()['status']);
    }

    public function test_recovery_does_nothing_while_the_install_lock_is_held(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        $lock = Cache::lock('analysis-tool-install-slither', 60);
        $this->assertTrue($lock->get());

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLING, $tool->fresh()->installState()['status']);

        $lock->release();
    }

    public function test_recovery_write_retries_a_transient_persistence_failure(): void
    {
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_PENDING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        $recorder = new class extends AnalysisToolInstallFailureRecorder
        {
            public int $attempts = 0;

            protected function persist(AnalysisTool $tool, array $state): void
            {
                $this->attempts++;

                if ($this->attempts < 2) {
                    throw new RuntimeException('database is locked');
                }

                parent::persist($tool, $state);
            }
        };

        $this->app->instance(AnalysisToolInstallFailureRecorder::class, $recorder);

        app(AnalysisToolInstallStateRecovery::class)->recoverIfStale($tool);

        $this->assertSame(2, $recorder->attempts);
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_the_fix_install_action_appears_after_a_stale_state_recovers_on_page_load(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_PENDING,
            'started_at' => now()->subSeconds(self::STALE_SECONDS_AGO)->toIso8601String(),
        ]);

        // This is exactly the reported incident: a stale "pending" row,
        // no queue worker will ever pick it up again. Loading the admin
        // page must self-heal it and offer a way forward.
        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_install_status_failed'));
        $response->assertSee(__('app.analysis_tools_install_fix_button'));
        $response->assertSee(__('app.analysis_tools_install_failure_stale_no_active_job'));
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $tool->fresh()->installState()['status']);
    }

    public function test_a_manually_set_unknown_failure_reason_still_falls_back_to_the_generic_message(): void
    {
        // Reproduces the exact symptom reported: an operator manually set
        // config.install.failure_reason to something outside the trusted
        // code list (simulating a raw, hand-typed value). This is correct
        // behavior, by design — never displaying untrusted stored text —
        // not a bug; the actual gap this incident exposed was the missing
        // 'job_failed'/'stale_no_active_job' codes for legitimate
        // automated cases, which are now part of
        // AnalysisTool::INSTALL_FAILURE_REASONS and covered above.
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'failure_reason' => 'قاعدة البيانات مقفلة', // arbitrary hand-typed text, not a trusted code
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_install_failure_generic'));
        $response->assertDontSee('قاعدة البيانات مقفلة');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeSlither(array $overrides = []): AnalysisTool
    {
        return $this->makeTool(array_merge(['key' => 'slither', 'name' => 'Slither'], $overrides));
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'install-test-tool-'.uniqid(),
            'name' => 'Install Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'version_command' => '--version',
            'is_enabled' => false,
        ], $overrides));
    }
}
