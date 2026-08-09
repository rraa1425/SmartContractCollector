<?php

namespace Tests\Unit;

use App\Services\QueueWorkerInstaller;
use App\Services\QueueWorkerPhpCliDetector;
use App\Services\QueueWorkerPhpCliNotFoundException;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\TestCase;

/**
 * Covers App\Services\QueueWorkerInstaller::ensureValidRunWorkerBat() in
 * isolation (no HTTP layer, no Scheduled Task command) — the fix for
 * run-worker.bat ending up with httpd.exe instead of a real php.exe. Full
 * end-to-end install() coverage (schtasks /Create, the post-create
 * verification /Query, permission failures) lives in
 * tests/Feature/QueueWorkerUiTest.php.
 */
class QueueWorkerInstallerTest extends TestCase
{
    protected function tearDown(): void
    {
        foreach ([storage_path('app/queue-worker'), storage_path('app/qwi-fixture')] as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    private function fakePhpExe(): string
    {
        $path = storage_path('app/qwi-fixture/php.exe');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');

        return $path;
    }

    private function installerWithFakePhp(string $phpBinary): QueueWorkerInstaller
    {
        config(['queue_worker_ui.php_binary' => $phpBinary]);

        $detector = new QueueWorkerPhpCliDetector(
            new ExecutableFinder(),
            PHP_OS_FAMILY,
            storage_path('app/qwi-does-not-exist/php-*/php.exe')
        );

        return new QueueWorkerInstaller($detector);
    }

    /**
     * 8+9) The written .bat always contains the real, configured php.exe
     * and never a web-server executable.
     */
    public function test_writes_a_bat_file_that_uses_the_real_php_cli_never_httpd(): void
    {
        $php = $this->fakePhpExe();
        $installer = $this->installerWithFakePhp($php);

        $path = $installer->ensureValidRunWorkerBat();
        $content = file_get_contents($path);

        // batchCommandLine() quotes each command-array token individually
        // ("<php>" "<artisan>" "queue:work" "database" "--sleep=3" ...),
        // so 'artisan queue:work' no longer appears as one literal
        // substring — each token is asserted on its own instead.
        $this->assertStringContainsString($php, $content);
        $this->assertStringContainsString('artisan"', $content);
        $this->assertStringContainsString('"queue:work"', $content);
        $this->assertStringContainsString('"database"', $content);
        $this->assertStringContainsString('"--sleep=3"', $content);
        $this->assertStringContainsString('"--tries=3"', $content);
        $this->assertStringContainsString('"--timeout=3600"', $content);
        $this->assertStringStartsWith('@echo off', $content);
        $this->assertStringNotContainsString('httpd.exe', $content);
        $this->assertStringNotContainsString('nginx.exe', $content);
        $this->assertStringNotContainsString('apache.exe', $content);
    }

    /**
     * 6) An existing bat pointing at httpd.exe (exactly the real-world bug
     * this fix addresses) is regenerated, not left in place.
     */
    public function test_an_existing_bat_file_pointing_at_httpd_is_regenerated(): void
    {
        $badPath = storage_path('app/queue-worker/run-worker.bat');
        File::ensureDirectoryExists(dirname($badPath));
        File::put(
            $badPath,
            "@echo off\r\n"
            .'cd /d "'.base_path()."\"\r\n"
            .'"C:\laragon\bin\apache\httpd-2.4.66-260223-Win64-VS18\bin\httpd.exe" artisan queue:work database --sleep=3 --tries=3 --timeout=3600'."\r\n"
        );

        $php = $this->fakePhpExe();
        $installer = $this->installerWithFakePhp($php);

        $path = $installer->ensureValidRunWorkerBat();
        $content = file_get_contents($path);

        $this->assertStringNotContainsString('httpd.exe', $content);
        $this->assertStringContainsString($php, $content);
    }

    /**
     * 7) A bat file that already has exactly the right content is left
     * untouched — no unnecessary rewrite on every install() call.
     */
    public function test_an_already_correct_bat_file_is_not_rewritten(): void
    {
        $php = $this->fakePhpExe();
        $installer = $this->installerWithFakePhp($php);

        $firstPath = $installer->ensureValidRunWorkerBat();
        sleep(1); // ensure filemtime() granularity can actually detect a rewrite
        $mtimeBefore = filemtime($firstPath);

        $secondPath = $installer->ensureValidRunWorkerBat();
        $mtimeAfter = filemtime($secondPath);

        $this->assertSame($firstPath, $secondPath);
        $this->assertSame($mtimeBefore, $mtimeAfter);
    }

    /**
     * 10) No real PHP CLI anywhere -> a distinct, catchable exception and
     * nothing is written to disk — the caller (QueueWorkerUiStatusService)
     * turns this into a safe rejection, never a Scheduled Task pointing at
     * a nonexistent/invalid target.
     */
    public function test_throws_a_distinct_exception_and_writes_nothing_when_no_php_cli_can_be_found(): void
    {
        config(['queue_worker_ui.php_binary' => null]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn(null);

        $detector = new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwi-does-not-exist/php-*/php.exe'));
        $installer = new QueueWorkerInstaller($detector);

        try {
            $installer->ensureValidRunWorkerBat();
            $this->fail('Expected QueueWorkerPhpCliNotFoundException to be thrown.');
        } catch (QueueWorkerPhpCliNotFoundException) {
            // expected
        }

        $this->assertFileDoesNotExist(storage_path('app/queue-worker/run-worker.bat'));
    }
}
