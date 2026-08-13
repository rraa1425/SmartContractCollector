<?php

namespace Tests\Feature;

use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 1: App\Services\Analysis\AnalysisToolRegistry — the
 * single source of the tool catalogue, safe command building, and
 * live-detected (never assumed) availability. Uses the fake command
 * runner exclusively — no test here depends on Slither/Mythril/etc.
 * actually being installed.
 */
class AnalysisToolRegistryTest extends TestCase
{
    use RefreshDatabase;

    public function test_ensure_seeded_creates_every_known_tool_exactly_once(): void
    {
        $registry = app(AnalysisToolRegistry::class);

        $registry->ensureSeeded();
        $registry->ensureSeeded();

        $keys = collect(AnalysisToolRegistry::knownTools())->pluck('key');

        foreach ($keys as $key) {
            $this->assertSame(1, AnalysisTool::query()->where('key', $key)->count());
        }

        $this->assertSame($keys->count(), AnalysisTool::query()->count());
    }

    public function test_every_known_tool_has_a_valid_group_and_type(): void
    {
        foreach (AnalysisToolRegistry::knownTools() as $definition) {
            $this->assertContains($definition['group_key'], AnalysisTool::GROUPS);
            $this->assertContains($definition['tool_type'], AnalysisTool::TYPES);
            $this->assertContains($definition['execution_driver'], AnalysisTool::DRIVERS);
        }
    }

    public function test_known_tools_are_disabled_by_default_after_seeding(): void
    {
        app(AnalysisToolRegistry::class)->ensureSeeded();

        $this->assertSame(0, AnalysisTool::query()->where('is_enabled', true)->count());
    }

    public function test_seeding_never_overwrites_an_existing_row(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $registry->ensureSeeded();

        $tool = AnalysisTool::query()->where('key', 'slither')->firstOrFail();
        $tool->update(['is_enabled' => true, 'executable_path' => '/usr/local/bin/slither']);

        $registry->ensureSeeded();

        $this->assertTrue($tool->fresh()->is_enabled);
        $this->assertSame('/usr/local/bin/slither', $tool->fresh()->executable_path);
    }

    public function test_base_command_is_an_array_never_a_shell_string(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'test-tool', 'name' => 'Test Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/test-tool', 'is_enabled' => true,
        ]);

        $command = $registry->baseCommand($tool);

        $this->assertIsArray($command);
        $this->assertSame(['/usr/local/bin/test-tool'], $command);
    }

    public function test_docker_base_command_never_leaks_a_shell_string(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'test-docker-tool', 'name' => 'Test Docker Tool', 'group_key' => AnalysisTool::GROUP_B,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_DOCKER,
            'docker_image' => 'example/tool:latest', 'is_enabled' => true,
        ]);

        $command = $registry->baseCommand($tool);

        $this->assertSame(['docker', 'run', '--rm', 'example/tool:latest'], $command);
    }

    public function test_a_missing_tool_never_causes_a_500_and_reports_missing(): void
    {
        // Resolve the bound fake directly from the container (see tests/TestCase.php).
        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());

        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'missing-tool', 'name' => 'Missing Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/nonexistent/tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_MISSING, $result['status']);
        $this->assertSame(AnalysisTool::STATUS_MISSING, $tool->fresh()->last_checked_status);
    }

    public function test_a_misconfigured_local_tool_is_reported_without_throwing(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'unconfigured-tool', 'name' => 'Unconfigured', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => null, 'is_enabled' => false,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_MISCONFIGURED, $result['status']);
    }

    public function test_an_available_tool_reports_its_version(): void
    {
        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'available-tool', 'name' => 'Available Tool', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/available-tool', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertSame('Slither 0.10.0', $result['version']);
        $this->assertTrue($registry->isReady($tool->fresh()));
    }

    public function test_exit_zero_with_a_harmless_stderr_warning_still_counts_as_available_and_ready(): void
    {
        // Reproduces exactly the scenario this task asked to rule out: a
        // clean, successful run (exit 0, valid version on stdout) that
        // also happens to write a harmless warning to stderr must never be
        // reclassified as a failure. Symfony Process's own isSuccessful()
        // is purely exit-code-based, so AnalysisCommandResult::$ok is
        // already unaffected by stderr content — this proves that holds
        // all the way through AnalysisToolRegistry's own classification,
        // not just at the Process layer.
        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(new \App\Services\Analysis\AnalysisCommandResult(
            ok: true,
            exitCode: 0,
            output: "0.11.6\n",
            errorOutput: "DeprecationWarning: this is a harmless notice, not a failure\n",
            timedOut: false,
            commandNotFound: false,
            durationMs: 42,
        ));

        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'warns-on-stderr-tool', 'name' => 'Warns On Stderr', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/warns-on-stderr', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertSame('0.11.6', $result['version']);
        $this->assertTrue($registry->isReady($tool->fresh()));
    }

    public function test_a_non_zero_exit_code_remains_unavailable_with_the_misconfigured_reason(): void
    {
        // A real failing run (e.g. the tool's own crash/traceback) — this
        // must remain a failure, never be forced to look available.
        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::failed(
            '',
            "ModuleNotFoundError: No module named 'slither'\n",
            1
        ));

        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'crashes-tool', 'name' => 'Crashes', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/crashes', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_MISCONFIGURED, $result['status']);
        $this->assertNull($result['version']);
        $this->assertFalse($registry->isReady($tool->fresh()));
    }

    public function test_a_timed_out_check_remains_unavailable(): void
    {
        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::timedOut());

        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'times-out-tool', 'name' => 'Times Out', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/times-out', 'version_command' => '--version', 'is_enabled' => true,
        ]);

        $result = $registry->checkAvailability($tool);

        $this->assertNotSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertNull($result['version']);
        $this->assertFalse($registry->isReady($tool->fresh()));
    }

    public function test_an_unparsable_empty_version_output_never_reuses_an_old_stored_version(): void
    {
        // The tool previously reported a real version; this check succeeds
        // (exit 0) but the tool prints nothing usable — the stale version
        // from the earlier successful check must never linger.
        $tool = AnalysisTool::create([
            'key' => 'blank-output-tool', 'name' => 'Blank Output', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/blank-output', 'version_command' => '--version', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => '9.9.9',
            'last_checked_at' => now(),
        ]);

        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("   \n  \n"));

        $registry = app(AnalysisToolRegistry::class);
        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertNull($result['version']);
        $this->assertNull($tool->fresh()->last_checked_version);
        $this->assertNotSame('9.9.9', $tool->fresh()->last_checked_version);
    }

    public function test_a_fresh_successful_check_replaces_stale_misconfigured_state(): void
    {
        $tool = AnalysisTool::create([
            'key' => 'recovers-tool', 'name' => 'Recovers', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/recovers', 'version_command' => '--version', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_MISCONFIGURED, 'last_checked_version' => null,
            'last_checked_at' => now(),
        ]);

        $runner = app(\App\Services\Analysis\AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("1.2.3\n"));

        $registry = app(AnalysisToolRegistry::class);
        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertSame('1.2.3', $tool->fresh()->last_checked_version);
        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $tool->fresh()->last_checked_status);
        $this->assertTrue($registry->isReady($tool->fresh()));
    }

    public function test_config_is_never_built_from_raw_request_input(): void
    {
        // AnalysisToolRegistry has no method that accepts a Request at all —
        // config only ever comes from the `analysis_tools.config` column,
        // set by an admin via Eloquent, never parsed from a request payload
        // inside the registry itself. This is a structural guarantee,
        // asserted here by confirming the registry class defines no method
        // whose signature mentions the Request class.
        $methods = (new \ReflectionClass(AnalysisToolRegistry::class))->getMethods();

        foreach ($methods as $method) {
            foreach ($method->getParameters() as $parameter) {
                $type = $parameter->getType();
                $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
                $this->assertNotSame(\Illuminate\Http\Request::class, $typeName);
            }
        }
    }
}
