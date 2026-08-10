<?php

namespace Tests\Feature;

use App\Models\AnalysisTool;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisToolInstaller;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers D2's real install mechanics: App\Services\Analysis\
 * AnalysisToolInstaller — Python/pip detection, the fixed pip-install
 * command, executable discovery, and the mandatory post-install version
 * check. Exercises the *real* installer against the fake process runner
 * (bound for every test in tests/TestCase.php) — no test here ever
 * installs a real package or depends on Python actually being present on
 * the machine running the suite.
 */
class AnalysisToolInstallerTest extends TestCase
{
    use RefreshDatabase;


    public function test_python_detection_tries_each_os_candidate_in_order_and_succeeds_on_a_later_one(): void
    {
        $candidates = $this->osCandidates();
        $lastIndex = count($candidates) - 1;

        $runner = app(AnalysisCommandRunnerContract::class);

        // Every candidate before the last one is rejected outright (not
        // found on this machine); the last one is a fully valid Python 3
        // + pip environment.
        for ($i = 0; $i < $lastIndex; $i++) {
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        // pip install, site --user-base, final version check.
        $runner->queueResult(FakeAnalysisCommandRunner::ok());
        $runner->queueResult(FakeAnalysisCommandRunner::ok('/fake/user/base'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertTrue($outcome->success);

        // The Nth call (0-indexed) that actually carries the candidate's
        // "--version" probe must match the expected candidate at that
        // position — proving every candidate in the fixed order was
        // genuinely tried, not skipped.
        for ($i = 0; $i <= $lastIndex; $i++) {
            $expected = array_merge([$candidates[$i][0]], $candidates[$i][1], ['--version']);
            $this->assertSame($expected, $runner->calls[$i]['command']);
        }
    }

    public function test_install_fails_clearly_when_no_python_exists(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        foreach ($this->osCandidates() as $ignored) {
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertFalse($outcome->success);
        $this->assertSame('python_not_found', $outcome->failureReason);
        $this->assertNotNull($outcome->manualCommand);
    }

    public function test_install_fails_clearly_when_no_pip_exists(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        // Every candidate: Python itself runs fine, but pip is missing.
        foreach ($this->osCandidates() as $ignored) {
            $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
            $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());
        }

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertFalse($outcome->success);
        $this->assertSame('pip_not_found', $outcome->failureReason);
        $this->assertNotNull($outcome->manualCommand);
    }

    public function test_the_install_command_is_built_from_fixed_safe_arguments(): void
    {
        $candidate = $this->osCandidates()[0];
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok()); // pip install
        $runner->queueResult(FakeAnalysisCommandRunner::ok('/fake/user/base'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $installer = app(AnalysisToolInstaller::class);
        $installer->install($this->slitherTool());

        $expectedPipInstall = array_merge([$candidate[0]], $candidate[1], ['-m', 'pip', 'install', '--user', 'slither-analyzer']);

        // Call index 2 = the pip install invocation (0: version, 1: pip
        // --version, 2: pip install).
        $this->assertIsArray($runner->calls[2]['command']);
        $this->assertSame($expectedPipInstall, $runner->calls[2]['command']);
    }

    public function test_pip_success_alone_is_not_enough_the_final_version_check_must_also_succeed(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok()); // pip install succeeds
        $runner->queueResult(FakeAnalysisCommandRunner::ok('/fake/user/base'));
        $runner->queueResult(FakeAnalysisCommandRunner::failed('', 'not recognized', 127)); // slither --version fails

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertFalse($outcome->success);
        $this->assertSame('verification_failed', $outcome->failureReason);
    }

    public function test_status_transitions_are_reported_in_the_correct_order(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok());
        $runner->queueResult(FakeAnalysisCommandRunner::ok('/fake/user/base'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $stages = [];
        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool(), function (string $stage) use (&$stages): void {
            $stages[] = $stage;
        });

        $this->assertTrue($outcome->success);
        $this->assertSame([
            AnalysisTool::INSTALL_STATUS_INSTALLING,
            AnalysisTool::INSTALL_STATUS_VERIFYING,
        ], $stages);
    }

    public function test_the_executable_path_is_discovered_from_the_python_environment_itself(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok());
        $runner->queueResult(FakeAnalysisCommandRunner::ok('FAKE_BASE'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $expected = PHP_OS_FAMILY === 'Windows' ? 'FAKE_BASE\\Scripts\\slither.exe' : 'FAKE_BASE/bin/slither';

        $this->assertTrue($outcome->success);
        $this->assertSame($expected, $outcome->executablePath);
        $this->assertSame([$expected, '--version'], $runner->calls[4]['command']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return list<array{0: string, 1: list<string>}>
     */
    private function osCandidates(): array
    {
        return PHP_OS_FAMILY === 'Windows'
            ? [['py', ['-3']], ['python', []], ['python3', []]]
            : [['python3', []], ['python', []]];
    }

    private function slitherTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither',
            'name' => 'Slither',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'version_command' => '--version',
            'is_enabled' => false,
        ]);
    }
}
