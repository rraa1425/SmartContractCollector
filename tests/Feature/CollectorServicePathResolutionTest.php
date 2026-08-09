<?php

namespace Tests\Feature;

use App\Services\CollectorService;
use App\Services\PythonInterpreterDetector;
use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Covers CollectorService's path-resolution order (admin setting → env
 * override → runtime auto-detection), the mechanism that lets this project
 * move between a Windows dev machine and an Ubuntu server without anyone
 * editing a stored path by hand. Each test resets the two config values it
 * touches in tearDown() so it can never bleed into another test file.
 */
class CollectorServicePathResolutionTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        config(['services.collector.python' => null, 'services.collector.path' => null]);

        $venvDir = storage_path('app/collector-venv');
        if (is_dir($venvDir)) {
            File::deleteDirectory($venvDir);
        }

        parent::tearDown();
    }

    public function test_an_explicit_admin_setting_wins_over_the_env_override(): void
    {
        config(['services.collector.python' => '/env/python']);
        app(SystemSettingsService::class)->set('collector_python', '/admin/python');

        $service = app(CollectorService::class);

        $this->assertSame('/admin/python', $service->pythonExecutable());
        // An explicit value (admin or env) is always invoked directly —
        // never with the Windows "py -3" extra-args fallback.
        $this->assertSame([], $service->pythonExtraArgs());
    }

    public function test_env_override_is_used_when_no_admin_setting_is_present(): void
    {
        config(['services.collector.python' => '/env/python']);

        $service = app(CollectorService::class);

        $this->assertSame('/env/python', $service->pythonExecutable());
        $this->assertSame([], $service->pythonExtraArgs());
    }

    public function test_python_falls_back_to_auto_detection_when_nothing_is_explicitly_configured(): void
    {
        config(['services.collector.python' => null]);

        // No admin setting, no env — must not throw. The real (unmocked)
        // PythonInterpreterDetector runs here; the result depends on the
        // machine running the test, but it must always be a string, never
        // null or an exception.
        $service = app(CollectorService::class);

        $this->assertIsString($service->pythonExecutable());
    }

    public function test_script_path_defaults_to_the_bundled_collector_script_via_base_path(): void
    {
        config(['services.collector.path' => null]);

        $service = app(CollectorService::class);

        $this->assertSame(base_path('collector/collect_etherscan.py'), $service->scriptPath());
    }

    /**
     * The default script path must be *computed* from base_path() at run
     * time, not a literal string checked into source — this asserts the
     * computed value actually lands under the current project root,
     * whatever that root happens to be on the machine running this test.
     */
    public function test_script_path_default_is_always_computed_from_the_current_project_root(): void
    {
        config(['services.collector.path' => null]);
        app(SystemSettingsService::class)->forget('collector_path');

        $default = app(CollectorService::class)->scriptPath();

        $this->assertStringStartsWith(rtrim(base_path(), '/\\'), $default);
    }

    public function test_collector_script_env_override_wins_over_the_default(): void
    {
        config(['services.collector.path' => '/custom/collect.py']);

        $service = app(CollectorService::class);

        $this->assertSame('/custom/collect.py', $service->scriptPath());
    }

    public function test_blank_admin_setting_falls_through_to_env_or_default(): void
    {
        app(SystemSettingsService::class)->set('collector_path', '');
        config(['services.collector.path' => null]);

        $service = app(CollectorService::class);

        $this->assertSame(base_path('collector/collect_etherscan.py'), $service->scriptPath());
    }

    /**
     * config/services.php wires COLLECTOR_SCRIPT as the primary env name,
     * falling back to the legacy COLLECTOR_PATH so an existing .env from
     * before the rename keeps working. This is a lightweight static check
     * of that specific wiring (it is one line of plain env() config, not
     * custom logic worth exercising through a full boot cycle).
     */
    public function test_config_file_keeps_the_legacy_collector_path_env_alias(): void
    {
        $contents = File::get(config_path('services.php'));

        $this->assertStringContainsString("env('COLLECTOR_SCRIPT', env('COLLECTOR_PATH'))", $contents);
    }

    /**
     * The "-3" flag PythonInterpreterDetector attaches to the Windows "py"
     * launcher must actually end up in the assembled command, positioned
     * between the interpreter and the script path — this is what makes the
     * py-launcher fallback safe to actually run, not just detected.
     */
    public function test_build_command_splices_python_extra_args_between_interpreter_and_script(): void
    {
        config(['services.collector.python' => null, 'services.collector.path' => '/script.py']);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('python')->andReturn(null);
        $finder->shouldReceive('find')->with('py')->andReturn('C:\\Windows\\py.exe');

        $detector = new PythonInterpreterDetector($finder, 'Windows');
        $service = new CollectorService(app(SystemSettingsService::class), $detector);

        $command = $service->buildCommand(5, '/tmp/out');

        $this->assertSame(
            ['C:\\Windows\\py.exe', '-3', '/script.py', '--count', '5', '--output', '/tmp/out'],
            $command
        );
    }

    public function test_a_venv_python_is_preferred_when_auto_detecting_and_present(): void
    {
        if (PHP_OS_FAMILY === 'Windows') {
            $this->markTestSkipped('The venv preference only applies to the non-Windows auto-detection branch.');
        }

        config(['services.collector.python' => null]);

        $venvPython = storage_path('app/collector-venv/bin/python');
        File::ensureDirectoryExists(dirname($venvPython));
        File::put($venvPython, '');
        chmod($venvPython, 0755);

        $service = app(CollectorService::class);

        $this->assertSame($venvPython, $service->pythonExecutable());
    }
}
