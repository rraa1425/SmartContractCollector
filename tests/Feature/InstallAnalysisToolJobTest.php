<?php

namespace Tests\Feature;

use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisToolInstallerContract;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Jobs\Analysis\InstallAnalysisToolJob — the only place D2's
 * install actually runs. Every test calls handle() directly (never a real
 * queue worker) against the fake process runner, per the "never install a
 * real package during tests" constraint.
 */
class InstallAnalysisToolJobTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_already_available_tool_is_not_reinstalled(): void
    {
        $tool = $this->makeSlither(['executable_path' => '/usr/local/bin/slither']);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.1\n"));

        $this->runJob($tool);

        // Exactly one process call — the availability re-check — and
        // nothing resembling a pip install.
        $this->assertCount(1, $runner->calls);
        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLED, $tool->fresh()->installState()['status']);
        $this->assertSame('Slither 0.10.1', $tool->fresh()->installState()['version']);
    }

    public function test_a_failed_install_logs_a_sanitized_message_without_a_stack_trace_or_secrets(): void
    {
        $tool = $this->makeSlither();

        $runner = app(AnalysisCommandRunnerContract::class);
        // Availability re-check: missing.
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        // Every python candidate: not found.
        for ($i = 0; $i < $this->candidateCount(); $i++) {
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }

        Log::shouldReceive('warning')
            ->once()
            ->with('Analysis tool install failed', \Mockery::on(function (array $context) {
                $this->assertSame(['tool_key', 'reason'], array_keys($context));
                $this->assertSame('slither', $context['tool_key']);
                $this->assertSame('python_not_found', $context['reason']);
                $this->assertStringNotContainsString('Traceback', $context['reason']);
                $this->assertStringNotContainsString(base_path(), $context['reason']);

                return true;
            }));

        Log::shouldReceive('info')->zeroOrMoreTimes();

        $this->runJob($tool);

        $state = $tool->fresh()->installState();
        $this->assertSame(AnalysisTool::INSTALL_STATUS_FAILED, $state['status']);
        $this->assertSame('python_not_found', $state['failure_reason']);
    }

    public function test_the_tool_is_not_enabled_and_its_path_is_not_touched_before_a_verified_success(): void
    {
        $tool = $this->makeSlither();
        $this->assertNull($tool->executable_path);
        $this->assertFalse($tool->is_enabled);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound()); // availability re-check
        for ($i = 0; $i < $this->candidateCount(); $i++) {
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }

        $this->runJob($tool);

        $fresh = $tool->fresh();
        $this->assertNull($fresh->executable_path);
        $this->assertFalse($fresh->is_enabled);
    }

    public function test_install_failure_does_not_modify_fields_outside_the_dedicated_install_state(): void
    {
        $tool = $this->makeSlither();
        $before = $tool->only(['name', 'group_key', 'tool_type', 'execution_driver', 'docker_image', 'is_enabled', 'executable_path']);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound()); // availability re-check
        for ($i = 0; $i < $this->candidateCount(); $i++) {
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }

        $this->runJob($tool);

        $after = $tool->fresh()->only(['name', 'group_key', 'tool_type', 'execution_driver', 'docker_image', 'is_enabled', 'executable_path']);

        $this->assertSame($before, $after);
    }

    public function test_a_successful_install_updates_the_canonical_columns_but_never_enables_the_tool(): void
    {
        $tool = $this->makeSlither();
        $candidate = $this->firstCandidate();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound()); // availability re-check: missing
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok()); // pip install
        $runner->queueResult(FakeAnalysisCommandRunner::ok('/fake/user/base'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $this->runJob($tool);

        $fresh = $tool->fresh();
        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $fresh->last_checked_status);
        $this->assertSame('Slither 0.10.0', $fresh->last_checked_version);
        $this->assertNotNull($fresh->executable_path);
        $this->assertFalse($fresh->is_enabled, 'is_enabled must remain an explicit, separate admin decision.');
        $this->assertSame(AnalysisTool::INSTALL_STATUS_INSTALLED, $fresh->installState()['status']);

        unset($candidate); // silence unused-var lints in strict configs
    }

    public function test_a_second_concurrent_install_attempt_for_the_same_tool_does_nothing(): void
    {
        $tool = $this->makeSlither();

        // Simulate another worker already holding the lock for this tool.
        $lock = Cache::lock('analysis-tool-install-slither', 60);
        $this->assertTrue($lock->get());

        $runner = app(AnalysisCommandRunnerContract::class);

        $this->runJob($tool);

        // The job must have bailed out before calling the registry/
        // installer at all — no process call, no state change.
        $this->assertCount(0, $runner->calls);
        $this->assertNull($tool->fresh()->installState());

        $lock->release();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function runJob(AnalysisTool $tool): void
    {
        $job = new InstallAnalysisToolJob($tool->id);
        $job->handle(app(AnalysisToolRegistry::class), app(AnalysisToolInstallerContract::class));
    }

    private function candidateCount(): int
    {
        return PHP_OS_FAMILY === 'Windows' ? 3 : 2;
    }

    /**
     * @return array{0: string, 1: list<string>}
     */
    private function firstCandidate(): array
    {
        return PHP_OS_FAMILY === 'Windows' ? ['py', ['-3']] : ['python3', []];
    }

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
