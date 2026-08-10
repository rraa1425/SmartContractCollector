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
        // pip install, sysconfig scripts-dir probe, final version check.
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

    public function test_the_executable_path_is_discovered_via_sysconfig_from_the_python_environment_itself(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok());
        $runner->queueResult(FakeAnalysisCommandRunner::ok('FAKE_SCRIPTS_DIR'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        // The scripts directory reported by sysconfig is used verbatim —
        // only the fixed executable name is appended, nothing is inserted
        // or guessed in between.
        $expected = PHP_OS_FAMILY === 'Windows' ? 'FAKE_SCRIPTS_DIR\\slither.exe' : 'FAKE_SCRIPTS_DIR/slither';

        $this->assertTrue($outcome->success);
        $this->assertSame($expected, $outcome->executablePath);
        $this->assertSame($this->expectedScriptsProbeCommand(), $runner->calls[3]['command']);
        $this->assertSame([$expected, '--version'], $runner->calls[4]['command']);
    }

    /**
     * Regression for a confirmed real-world Windows failure: on a per-user
     * Python 3.13 install, `python -m site --user-base` reports
     * `C:\Users\<user>\AppData\Roaming\Python` — the base directory only,
     * missing the `Python313` segment pip actually installed `Scripts\`
     * under. The previous implementation appended `\Scripts\slither.exe`
     * to that base directly, producing a path that never existed, so
     * verification always failed even though the real install succeeded.
     * `sysconfig.get_path('scripts', scheme=...)` is the only
     * interpreter-reported value that already includes the version
     * segment — this proves discoverExecutablePath() now uses that value
     * verbatim instead of reconstructing it itself.
     */
    public function test_windows_scripts_directory_includes_the_python_version_segment_reported_by_sysconfig(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Exercises the Windows-only nt_user sysconfig scheme.');
        }

        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.13.1\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok());

        // The exact value confirmed from a real machine: `-m site
        // --user-base` on this same install reports
        // `C:\Users\...\AppData\Roaming\Python` (no version segment) — only
        // sysconfig reports the real, version-aware Scripts directory.
        $scriptsDir = 'C:\\Users\\abosa\\AppData\\Roaming\\Python\\Python313\\Scripts';
        $runner->queueResult(FakeAnalysisCommandRunner::ok($scriptsDir));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.11.6\n"));

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $expectedExecutable = $scriptsDir.'\\slither.exe';

        $this->assertTrue($outcome->success);
        $this->assertSame($expectedExecutable, $outcome->executablePath);
        $this->assertSame('Slither 0.11.6', $outcome->version);
        $this->assertSame([$expectedExecutable, '--version'], $runner->calls[4]['command']);
    }

    /**
     * Same discovery mechanism on Linux — a distinct scheme
     * (`posix_user`), but the same "use the interpreter's own reported
     * scripts directory verbatim" rule, so this is not just the Windows
     * test with different separators.
     */
    public function test_linux_scripts_directory_is_resolved_via_its_own_sysconfig_scheme(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('Exercises the POSIX-only posix_user sysconfig scheme.');
        }

        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok());

        $scriptsDir = '/home/testuser/.local/bin';
        $runner->queueResult(FakeAnalysisCommandRunner::ok($scriptsDir));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("Slither 0.10.0\n"));

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $expectedExecutable = $scriptsDir.'/slither';

        $this->assertTrue($outcome->success);
        $this->assertSame($expectedExecutable, $outcome->executablePath);
        $this->assertSame([$expectedExecutable, '--version'], $runner->calls[4]['command']);
    }

    public function test_executable_discovery_fails_safely_when_sysconfig_reports_an_empty_scripts_directory(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok()); // pip install succeeds
        $runner->queueResult(FakeAnalysisCommandRunner::ok('   ')); // sysconfig prints only whitespace

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertFalse($outcome->success);
        $this->assertSame('executable_discovery_failed', $outcome->failureReason);
        $this->assertNotNull($outcome->manualCommand);
    }

    public function test_executable_discovery_fails_safely_when_the_sysconfig_probe_itself_fails(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);

        $runner->queueResult(FakeAnalysisCommandRunner::ok("Python 3.11.4\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok("pip 24.0\n"));
        $runner->queueResult(FakeAnalysisCommandRunner::ok()); // pip install succeeds
        $runner->queueResult(FakeAnalysisCommandRunner::failed('', 'Traceback (most recent call last)', 1)); // sysconfig probe crashes

        $installer = app(AnalysisToolInstaller::class);
        $outcome = $installer->install($this->slitherTool());

        $this->assertFalse($outcome->success);
        $this->assertSame('executable_discovery_failed', $outcome->failureReason);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return list<string>
     */
    private function expectedScriptsProbeCommand(): array
    {
        $candidate = $this->osCandidates()[0];
        $code = PHP_OS_FAMILY === 'Windows'
            ? "import sysconfig; print(sysconfig.get_path('scripts', scheme='nt_user'))"
            : "import sysconfig; print(sysconfig.get_path('scripts', scheme='posix_user'))";

        return array_merge([$candidate[0]], $candidate[1], ['-c', $code]);
    }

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
