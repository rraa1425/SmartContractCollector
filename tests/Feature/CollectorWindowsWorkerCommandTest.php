<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers `php artisan collector:windows-worker`. The command must generate
 * queue-worker.bat's content from this machine's real PHP_BINARY and
 * base_path() (never a hardcoded PHP version), and must never overwrite an
 * existing file — including the project's real queue-worker.bat, which the
 * live Windows Task Scheduler job depends on — unless --force is given.
 */
class CollectorWindowsWorkerCommandTest extends TestCase
{
    public function test_it_generates_a_bat_file_from_php_binary_and_base_path(): void
    {
        $output = storage_path('app/testing-worker.bat');
        @unlink($output);

        $this->artisan('collector:windows-worker', ['--output' => $output])->assertExitCode(0);

        $this->assertFileExists($output);
        $content = File::get($output);

        $this->assertStringContainsString(PHP_BINARY, $content);
        $this->assertStringContainsString(base_path(), $content);
        $this->assertStringContainsString('queue:work database', $content);
        $this->assertStringContainsString('--queue=default', $content);
        $this->assertStringContainsString('--sleep=3', $content);
        $this->assertStringContainsString('--tries=1', $content);
        $this->assertStringContainsString('--timeout=3600', $content);
        $this->assertStringContainsString(storage_path('logs/queue-worker.log'), $content);

        @unlink($output);
    }

    public function test_it_does_not_overwrite_an_existing_file_without_force(): void
    {
        $output = storage_path('app/testing-worker-existing.bat');
        File::put($output, 'ORIGINAL CONTENT');

        $this->artisan('collector:windows-worker', ['--output' => $output])->assertExitCode(0);

        $this->assertSame('ORIGINAL CONTENT', File::get($output));

        @unlink($output);
    }

    public function test_force_overwrites_an_existing_file(): void
    {
        $output = storage_path('app/testing-worker-force.bat');
        File::put($output, 'ORIGINAL CONTENT');

        $this->artisan('collector:windows-worker', ['--output' => $output, '--force' => true])->assertExitCode(0);

        $content = File::get($output);
        $this->assertStringContainsString(PHP_BINARY, $content);
        $this->assertStringNotContainsString('ORIGINAL CONTENT', $content);

        @unlink($output);
    }

    /**
     * A default (no --output) run must never modify the project's real
     * queue-worker.bat, which the existing local Windows Task Scheduler
     * job depends on — proven by leaving it byte-for-byte unchanged.
     */
    public function test_a_default_run_never_touches_the_real_queue_worker_bat(): void
    {
        $realPath = base_path('queue-worker.bat');
        $before = is_file($realPath) ? file_get_contents($realPath) : null;

        $this->artisan('collector:windows-worker')->assertExitCode(0);

        $after = is_file($realPath) ? file_get_contents($realPath) : null;
        $this->assertSame($before, $after);
    }
}
