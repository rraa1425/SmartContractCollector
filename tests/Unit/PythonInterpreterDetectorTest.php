<?php

namespace Tests\Unit;

use App\Services\PythonInterpreterDetector;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Covers auto-detection of a Python interpreter — the mechanism that lets
 * the Collector run on both a Windows dev machine and an Ubuntu server
 * without a stored path needing manual edits. The OS family and the fixed
 * Unix candidate paths are both constructor-injectable specifically so
 * these tests can exercise every branch (Windows "py" launcher fallback,
 * Linux venv preference, etc.) regardless of which OS actually runs this
 * test suite — see PythonInterpreterDetector's constructor.
 */
class PythonInterpreterDetectorTest extends TestCase
{
    protected function tearDown(): void
    {
        $venvDir = storage_path('app/collector-venv');
        if (is_dir($venvDir)) {
            File::deleteDirectory($venvDir);
        }

        parent::tearDown();
    }

    public function test_windows_prefers_python_from_path(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('python')->andReturn('C:\\Python313\\python.exe');

        $detector = new PythonInterpreterDetector($finder, 'Windows');
        $result = $detector->detect();

        $this->assertNotNull($result);
        $this->assertSame('C:\\Python313\\python.exe', $result->path);
        $this->assertSame([], $result->args);
    }

    /**
     * The "py" launcher must always be invoked with -3 explicitly — never
     * bare — so it can never silently resolve to Python 2 on an old dual
     * install.
     */
    public function test_windows_falls_back_to_the_py_launcher_with_dash_3(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('python')->andReturn(null);
        $finder->shouldReceive('find')->with('py')->andReturn('C:\\Windows\\py.exe');

        $detector = new PythonInterpreterDetector($finder, 'Windows');
        $result = $detector->detect();

        $this->assertNotNull($result);
        $this->assertSame('C:\\Windows\\py.exe', $result->path);
        $this->assertSame(['-3'], $result->args);
    }

    public function test_windows_returns_null_when_nothing_is_found(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->andReturn(null);

        $detector = new PythonInterpreterDetector($finder, 'Windows');

        $this->assertNull($detector->detect());
    }

    public function test_linux_prefers_the_project_venv_over_everything_else(): void
    {
        $venvPython = storage_path('app/collector-venv/bin/python');
        File::ensureDirectoryExists(dirname($venvPython));
        File::put($venvPython, '');

        $finder = Mockery::mock(ExecutableFinder::class);
        // The venv must win before the finder is ever even consulted.
        $finder->shouldNotReceive('find');

        $detector = new PythonInterpreterDetector($finder, 'Linux', ['/does/not/exist/python3']);
        $result = $detector->detect();

        $this->assertNotNull($result);
        $this->assertSame($venvPython, $result->path);
        $this->assertSame([], $result->args);
    }

    public function test_linux_falls_back_to_a_fixed_candidate_path_when_no_venv_exists(): void
    {
        $fakeSystemPython = storage_path('app/testing-fake-usr-bin-python3');
        File::put($fakeSystemPython, '');

        try {
            $finder = Mockery::mock(ExecutableFinder::class);
            $finder->shouldNotReceive('find');

            $detector = new PythonInterpreterDetector(
                $finder,
                'Linux',
                ['/does/not/exist/python3', $fakeSystemPython]
            );
            $result = $detector->detect();

            $this->assertNotNull($result);
            $this->assertSame($fakeSystemPython, $result->path);
        } finally {
            @unlink($fakeSystemPython);
        }
    }

    public function test_linux_falls_back_to_a_path_search_when_no_venv_or_fixed_candidate_exists(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('python3')->andReturn('/opt/custom/python3');

        $detector = new PythonInterpreterDetector($finder, 'Linux', ['/does/not/exist/python3']);
        $result = $detector->detect();

        $this->assertNotNull($result);
        $this->assertSame('/opt/custom/python3', $result->path);
        $this->assertSame([], $result->args);
    }

    public function test_linux_returns_null_when_nothing_is_found(): void
    {
        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('python3')->andReturn(null);

        $detector = new PythonInterpreterDetector($finder, 'Linux', ['/does/not/exist/python3']);

        $this->assertNull($detector->detect());
    }
}
