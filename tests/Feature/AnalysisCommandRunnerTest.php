<?php

namespace Tests\Feature;

use App\Services\Analysis\AnalysisCommandRunner;
use Illuminate\Support\Facades\Log;
use Mockery;
use ReflectionClass;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\AnalysisCommandRunner's temporary,
 * bounded diagnostic logging — added to prove or disprove, from live
 * Apache evidence, whether HOME/USERPROFILE/APPDATA/LOCALAPPDATA/
 * PYTHONUSERBASE/PYTHONNOUSERSITE are actually present in the final
 * process environment a Slither availability check runs under, without
 * ever logging an actual directory path, a secret, or the full
 * environment array.
 *
 * The private environmentDiagnostics()/diagnosticValue() methods are
 * exercised directly via Reflection — the same style already used by
 * AnalysisProcessHomeResolverTest — so precedence (explicit override vs.
 * inherited-process vs. absent) and the dir_exists/dir_readable/truthy
 * checks are proven exactly, without depending on real process-spawning
 * quirks that differ between Windows and POSIX. One integration-style
 * test additionally proves the diagnostics are genuinely attached to the
 * real Log::warning call a failing process triggers, and that no actual
 * path value ever appears in the logged payload.
 */
class AnalysisCommandRunnerTest extends TestCase
{
    /** @var list<string> */
    private const ENV_KEYS = ['HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PYTHONUSERBASE', 'PYTHONNOUSERSITE'];

    /** @var array<string, string|false> */
    private array $originalEnv = [];

    /** @var list<string> */
    private array $tempDirs = [];

    protected function setUp(): void
    {
        parent::setUp();

        foreach (self::ENV_KEYS as $key) {
            $this->originalEnv[$key] = getenv($key);
        }
    }

    protected function tearDown(): void
    {
        foreach ($this->originalEnv as $key => $value) {
            if ($value === false) {
                putenv($key);
            } else {
                putenv("{$key}={$value}");
            }
        }

        foreach (array_reverse($this->tempDirs) as $dir) {
            if (is_dir($dir)) {
                @rmdir($dir);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Source precedence and presence
    // ---------------------------------------------------------------

    public function test_an_explicitly_overridden_variable_is_reported_present_with_explicit_source(): void
    {
        $this->clearEnv();
        $dir = $this->makeTempDir();

        $diagnostics = $this->invokeEnvironmentDiagnostics(['HOME' => $dir]);

        $this->assertTrue($diagnostics['HOME']['present']);
        $this->assertSame('explicit_override', $diagnostics['HOME']['source']);
        $this->assertTrue($diagnostics['HOME']['dir_exists']);
        $this->assertTrue($diagnostics['HOME']['dir_readable']);
    }

    public function test_a_variable_only_present_on_the_current_process_is_reported_inherited(): void
    {
        $this->clearEnv();
        $dir = $this->makeTempDir();
        putenv("HOME={$dir}");

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        $this->assertTrue($diagnostics['HOME']['present']);
        $this->assertSame('inherited_process', $diagnostics['HOME']['source']);
        $this->assertTrue($diagnostics['HOME']['dir_exists']);
    }

    public function test_explicit_override_takes_precedence_over_the_inherited_process_value_for_source(): void
    {
        $this->clearEnv();
        $inherited = $this->makeTempDir();
        $explicit = $this->makeTempDir();
        putenv("HOME={$inherited}");

        $diagnostics = $this->invokeEnvironmentDiagnostics(['HOME' => $explicit]);

        $this->assertSame('explicit_override', $diagnostics['HOME']['source']);
    }

    public function test_a_variable_absent_from_both_explicit_and_process_environment_is_reported_absent(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        $this->assertFalse($diagnostics['APPDATA']['present']);
        $this->assertSame('absent', $diagnostics['APPDATA']['source']);
        $this->assertFalse($diagnostics['APPDATA']['dir_exists']);
        $this->assertFalse($diagnostics['APPDATA']['dir_readable']);
    }

    public function test_a_present_but_nonexistent_directory_is_present_but_not_dir_exists(): void
    {
        $this->clearEnv();
        $missing = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'acr-test-missing-'.uniqid();

        $diagnostics = $this->invokeEnvironmentDiagnostics(['LOCALAPPDATA' => $missing]);

        $this->assertTrue($diagnostics['LOCALAPPDATA']['present']);
        $this->assertFalse($diagnostics['LOCALAPPDATA']['dir_exists']);
        $this->assertFalse($diagnostics['LOCALAPPDATA']['dir_readable']);
    }

    public function test_all_five_directory_shaped_variables_are_reported(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        foreach (['HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PYTHONUSERBASE'] as $name) {
            $this->assertArrayHasKey($name, $diagnostics);
            $this->assertArrayHasKey('present', $diagnostics[$name]);
            $this->assertArrayHasKey('source', $diagnostics[$name]);
            $this->assertArrayHasKey('dir_exists', $diagnostics[$name]);
            $this->assertArrayHasKey('dir_readable', $diagnostics[$name]);
        }
    }

    // ---------------------------------------------------------------
    // PYTHONUSERBASE — the one variable whose explicit-source label is
    // more specific than the generic 'explicit_override' the other four
    // use: it can only ever have reached the child process via the saved
    // "بيئة تشغيل أدوات التحليل" admin setting (see
    // App\Services\Analysis\AnalysisProcessHomeResolver::withPythonUserBase()
    // and App\Services\SystemSettingsService), never auto-derived.
    // ---------------------------------------------------------------

    public function test_pythonuserbase_present_via_explicit_env_is_reported_with_admin_setting_source(): void
    {
        $this->clearEnv();
        $dir = $this->makeTempDir();

        $diagnostics = $this->invokeEnvironmentDiagnostics(['PYTHONUSERBASE' => $dir]);

        $this->assertTrue($diagnostics['PYTHONUSERBASE']['present']);
        $this->assertSame('admin_setting', $diagnostics['PYTHONUSERBASE']['source']);
        $this->assertTrue($diagnostics['PYTHONUSERBASE']['dir_exists']);
        $this->assertTrue($diagnostics['PYTHONUSERBASE']['dir_readable']);
    }

    public function test_pythonuserbase_only_present_on_the_current_process_is_still_reported_inherited_not_admin_setting(): void
    {
        $this->clearEnv();
        $dir = $this->makeTempDir();
        putenv("PYTHONUSERBASE={$dir}");

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        // Not from the admin setting in this case — genuinely inherited
        // from the process's own environment (e.g. a developer's shell) —
        // the label must not overclaim its source.
        $this->assertSame('inherited_process', $diagnostics['PYTHONUSERBASE']['source']);
    }

    public function test_pythonuserbase_absent_everywhere_is_reported_absent(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        $this->assertFalse($diagnostics['PYTHONUSERBASE']['present']);
        $this->assertSame('absent', $diagnostics['PYTHONUSERBASE']['source']);
    }

    // ---------------------------------------------------------------
    // PYTHONNOUSERSITE — a boolean-style flag, not a path
    // ---------------------------------------------------------------

    public function test_pythonnousersite_is_reported_absent_when_not_set(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics([]);

        $this->assertFalse($diagnostics['PYTHONNOUSERSITE']['present']);
        $this->assertSame('absent', $diagnostics['PYTHONNOUSERSITE']['source']);
        $this->assertFalse($diagnostics['PYTHONNOUSERSITE']['truthy']);
        $this->assertArrayNotHasKey('dir_exists', $diagnostics['PYTHONNOUSERSITE']);
    }

    public function test_pythonnousersite_set_to_1_is_reported_present_and_truthy(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics(['PYTHONNOUSERSITE' => '1']);

        $this->assertTrue($diagnostics['PYTHONNOUSERSITE']['present']);
        $this->assertSame('explicit_override', $diagnostics['PYTHONNOUSERSITE']['source']);
        $this->assertTrue($diagnostics['PYTHONNOUSERSITE']['truthy']);
    }

    public function test_pythonnousersite_set_to_0_is_reported_present_but_not_truthy(): void
    {
        $this->clearEnv();

        $diagnostics = $this->invokeEnvironmentDiagnostics(['PYTHONNOUSERSITE' => '0']);

        $this->assertTrue($diagnostics['PYTHONNOUSERSITE']['present']);
        $this->assertFalse($diagnostics['PYTHONNOUSERSITE']['truthy']);
    }

    // ---------------------------------------------------------------
    // Integration: the real Log::warning call a failing process
    // triggers carries the diagnostics, and never an actual path value.
    // ---------------------------------------------------------------

    public function test_a_failing_process_logs_env_diagnostics_without_leaking_any_actual_path_value(): void
    {
        $this->clearEnv();
        $secretHome = $this->makeTempDir();
        putenv("HOME={$secretHome}");

        Log::shouldReceive('warning')
            ->once()
            ->with(
                'AnalysisCommandRunner: process completed unsuccessfully',
                Mockery::on(function (array $payload) use ($secretHome) {
                    if (! isset($payload['env_diagnostics']['HOME'])) {
                        return false;
                    }

                    $home = $payload['env_diagnostics']['HOME'];

                    if ($home['present'] !== true || $home['source'] !== 'inherited_process') {
                        return false;
                    }

                    // The actual resolved path must never appear anywhere
                    // in the logged payload — only booleans/category
                    // strings.
                    $encoded = json_encode($payload);

                    return $encoded !== false && ! str_contains($encoded, $secretHome);
                })
            );

        // A genuinely portable, always-available "failing process": this
        // same PHP binary, exiting non-zero. Never Slither, never any
        // project-specific tool.
        $runner = new AnalysisCommandRunner();
        $runner->run([PHP_BINARY, '-r', 'exit(1);'], base_path(), [], 5.0);
    }

    /**
     * Same proof as above, specifically for an explicit PYTHONUSERBASE
     * (i.e. the saved admin-setting override this runner received via its
     * own $env parameter) — the saved directory path must never appear in
     * the logged payload, only 'present'/'admin_setting'/booleans.
     */
    public function test_a_failing_process_logs_pythonuserbase_diagnostics_without_leaking_the_saved_path(): void
    {
        $this->clearEnv();
        $savedPythonUserBase = $this->makeTempDir();

        Log::shouldReceive('warning')
            ->once()
            ->with(
                'AnalysisCommandRunner: process completed unsuccessfully',
                Mockery::on(function (array $payload) use ($savedPythonUserBase) {
                    if (! isset($payload['env_diagnostics']['PYTHONUSERBASE'])) {
                        return false;
                    }

                    $pub = $payload['env_diagnostics']['PYTHONUSERBASE'];

                    if ($pub['present'] !== true || $pub['source'] !== 'admin_setting' || $pub['dir_exists'] !== true) {
                        return false;
                    }

                    $encoded = json_encode($payload);

                    return $encoded !== false && ! str_contains($encoded, $savedPythonUserBase);
                })
            );

        $runner = new AnalysisCommandRunner();
        $runner->run([PHP_BINARY, '-r', 'exit(1);'], base_path(), ['PYTHONUSERBASE' => $savedPythonUserBase], 5.0);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function clearEnv(): void
    {
        foreach (self::ENV_KEYS as $key) {
            putenv($key);
        }
    }

    private function makeTempDir(): string
    {
        $dir = rtrim(sys_get_temp_dir(), '\\/').DIRECTORY_SEPARATOR.'acr-test-'.uniqid();
        mkdir($dir);
        $this->tempDirs[] = $dir;

        return $dir;
    }

    /**
     * @param  array<string, string>  $explicitEnv
     * @return array<string, array<string, bool|string>>
     */
    private function invokeEnvironmentDiagnostics(array $explicitEnv): array
    {
        $method = (new ReflectionClass(AnalysisCommandRunner::class))->getMethod('environmentDiagnostics');
        $method->setAccessible(true);

        return $method->invoke(new AnalysisCommandRunner(), $explicitEnv);
    }
}
