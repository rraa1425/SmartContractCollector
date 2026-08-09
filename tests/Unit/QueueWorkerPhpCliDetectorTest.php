<?php

namespace Tests\Unit;

use App\Services\QueueWorkerPhpCliDetector;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Covers App\Services\QueueWorkerPhpCliDetector in isolation — the fix for
 * run-worker.bat ending up with httpd.exe (Apache's bundled PHP module,
 * what PHP_BINARY resolves to under Laragon) instead of a real php.exe.
 * The finder, OS family, and Laragon glob pattern are all
 * constructor-injectable (mirroring App\Services\PythonInterpreterDetector
 * and its own test suite) specifically so these tests never depend on a
 * real Laragon install or a real "php" on PATH on whichever machine
 * happens to run the suite.
 */
class QueueWorkerPhpCliDetectorTest extends TestCase
{
    /** @var list<string> */
    private array $fixtureFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->fixtureFiles as $file) {
            @unlink($file);
        }

        $laragonFixtureDir = storage_path('app/qwd-laragon-fixture');
        if (is_dir($laragonFixtureDir)) {
            File::deleteDirectory($laragonFixtureDir);
        }

        $laragonOverrideDir = storage_path('app/qwd-laragon-override');
        if (is_dir($laragonOverrideDir)) {
            File::deleteDirectory($laragonOverrideDir);
        }

        parent::tearDown();
    }

    private function createFixtureFile(string $path): string
    {
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');
        $this->fixtureFiles[] = $path;

        return $path;
    }

    /**
     * 1) PHP_BINARY=httpd.exe (or any other non-CLI executable) must never
     * be used, even when explicitly configured.
     */
    public function test_the_configured_override_is_rejected_when_it_is_not_a_real_php_cli_executable(): void
    {
        $fakeHttpd = $this->createFixtureFile(storage_path('app/qwd-fixture/httpd.exe'));
        config(['queue_worker_ui.php_binary' => $fakeHttpd]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn(null);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwd-does-not-exist/php-*/php.exe'));

        $this->assertNull($detector->detect());
    }

    /**
     * 2) A correctly-configured QUEUE_WORKER_PHP_BINARY wins immediately,
     * before the Laragon convention or a PATH search are even consulted.
     */
    public function test_the_configured_override_wins_when_it_is_a_real_php_cli_executable(): void
    {
        $fakePhp = $this->createFixtureFile(storage_path('app/qwd-fixture/php.exe'));
        config(['queue_worker_ui.php_binary' => $fakePhp]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwd-does-not-exist/php-*/php.exe'));

        $this->assertSame($fakePhp, $detector->detect());
    }

    /**
     * 3) With no (valid) configured override, the Laragon convention
     * (C:\laragon\bin\php\php-*\php.exe-style layout) is searched, and the
     * highest version-sorted match wins over older side-by-side installs.
     */
    public function test_detector_finds_php_exe_inside_the_laragon_convention_preferring_the_newest_version(): void
    {
        config(['queue_worker_ui.php_binary' => null]);

        $older = $this->createFixtureFile(storage_path('app/qwd-laragon-fixture/php-8.1.10-Win32-vs16-x64/php.exe'));
        $newer = $this->createFixtureFile(storage_path('app/qwd-laragon-fixture/php-8.3.30-Win32-vs16-x64/php.exe'));

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');

        $detector = new QueueWorkerPhpCliDetector(
            $finder,
            'Windows',
            storage_path('app/qwd-laragon-fixture/php-*/php.exe')
        );

        $this->assertSame($newer, $detector->detect());
        $this->assertNotSame($older, $detector->detect());
    }

    /**
     * 4) With no configured override and no Laragon match, a PATH search
     * ("where php") is used as the last resort — but still only if it
     * resolves to a genuinely valid php.exe/php-cgi.exe/php.
     */
    public function test_where_php_fallback_is_used_when_nothing_else_matches(): void
    {
        config(['queue_worker_ui.php_binary' => null]);
        // The fixture's actual filename must be a real PHP CLI name
        // (php.exe/php-cgi.exe/php) — the detector validates whatever
        // "where php" returns exactly like the configured override, so a
        // fixture literally named "path-php.exe" is correctly rejected.
        // The directory name (not the filename) is what signals this is
        // the PATH-fallback fixture, distinct from the Laragon-convention
        // fixtures used elsewhere in this file.
        $fakePhp = $this->createFixtureFile(storage_path('app/qwd-fixture/path-bin/php.exe'));

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn($fakePhp);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwd-does-not-exist/php-*/php.exe'));

        $this->assertSame($fakePhp, $detector->detect());
    }

    /**
     * The PATH search result is validated exactly like the configured
     * override — a "where php" hit that resolves to something other than
     * php.exe/php-cgi.exe/php is never trusted either.
     */
    public function test_where_php_fallback_is_also_rejected_when_it_is_not_a_real_php_cli_executable(): void
    {
        config(['queue_worker_ui.php_binary' => null]);
        $fakeHttpd = $this->createFixtureFile(storage_path('app/qwd-fixture/path-httpd.exe'));

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn($fakeHttpd);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwd-does-not-exist/php-*/php.exe'));

        $this->assertNull($detector->detect());
    }

    /**
     * 5) Nothing found anywhere -> null, so the caller (App\Services\
     * QueueWorkerInstaller) can reject installation with a safe message
     * instead of guessing.
     */
    public function test_returns_null_when_nothing_is_found_anywhere(): void
    {
        config(['queue_worker_ui.php_binary' => null]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn(null);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwd-does-not-exist/php-*/php.exe'));

        $this->assertNull($detector->detect());
    }

    /**
     * When no Laragon glob pattern is passed to the constructor (the
     * production path, where QueueWorkerInstaller does
     * `new QueueWorkerPhpCliDetector()`), the pattern is resolved from
     * config('queue_worker_ui.laragon_php_glob') — not hardcoded.
     * Overriding that config value with a real fixture path makes the
     * detector search that fixture instead of the default Laragon path
     * on this dev machine; a blank override still falls back to the
     * standard Laragon convention (never an empty/ever-matching glob).
     */
    public function test_laragon_glob_pattern_is_overridable_via_config(): void
    {
        config(['queue_worker_ui.php_binary' => null]);

        $older = $this->createFixtureFile(storage_path('app/qwd-laragon-override/php-8.1.10-Win32-vs16-x64/php.exe'));
        $newer = $this->createFixtureFile(storage_path('app/qwd-laragon-override/php-8.3.30-Win32-vs16-x64/php.exe'));

        config([
            'queue_worker_ui.laragon_php_glob' => storage_path('app/qwd-laragon-override/php-*/php.exe'),
        ]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldNotReceive('find');

        // No glob pattern passed — the constructor must read config.
        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows');

        $this->assertSame($newer, $detector->detect());
    }

    /**
     * A blank or whitespace-only config value MUST fall back to the
     * standard Laragon convention constant rather than an empty glob —
     * never silently match every file on the machine. Asserts the
     * resolved constructor pattern directly (via reflection on the
     * private readonly property) so the result is deterministic and
     * does not depend on whether a real Laragon install happens to
     * exist on the machine running this test.
     */
    public function test_blank_laragon_glob_config_falls_back_to_the_default_pattern(): void
    {
        config(['queue_worker_ui.laragon_php_glob' => '   ']);

        $finder = Mockery::mock(ExecutableFinder::class);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows');

        $reflection = new \ReflectionProperty(QueueWorkerPhpCliDetector::class, 'laragonPhpGlobPattern');
        $reflection->setAccessible(true);

        $this->assertSame(
            QueueWorkerPhpCliDetector::DEFAULT_LARAGON_PHP_GLOB,
            $reflection->getValue($detector)
        );
    }

    /**
     * An entirely absent config value (the usual production path, where
     * QUEUE_WORKER_LARAGON_PHP_GLOB is never set) MUST also resolve to
     * the standard Laragon convention constant — never null, never an
     * empty string, never a glob() failure.
     */
    public function test_absent_laragon_glob_config_resolves_to_the_default_pattern(): void
    {
        config(['queue_worker_ui.laragon_php_glob' => null]);

        $finder = Mockery::mock(ExecutableFinder::class);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows');

        $reflection = new \ReflectionProperty(QueueWorkerPhpCliDetector::class, 'laragonPhpGlobPattern');
        $reflection->setAccessible(true);

        $this->assertSame(
            QueueWorkerPhpCliDetector::DEFAULT_LARAGON_PHP_GLOB,
            $reflection->getValue($detector)
        );
    }
}
