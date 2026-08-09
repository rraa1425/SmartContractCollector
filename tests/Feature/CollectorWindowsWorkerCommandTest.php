<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers `php artisan collector:windows-worker`. The command must generate a
 * fully portable queue-worker.bat: it locates its own directory at runtime
 * via `%~dp0` and calls `php` from PATH — never a machine-specific absolute
 * project path or PHP install path baked in at generation time — and must
 * never overwrite an existing file — including the project's real
 * queue-worker.bat, which the live Windows Task Scheduler job depends on —
 * unless --force is given.
 */
class CollectorWindowsWorkerCommandTest extends TestCase
{
    public function test_it_generates_a_portable_bat_file_with_no_hardcoded_paths(): void
    {
        $output = storage_path('app/testing-worker.bat');
        @unlink($output);

        $this->artisan('collector:windows-worker', ['--output' => $output])->assertExitCode(0);

        $this->assertFileExists($output);
        $content = File::get($output);

        // Locates its own directory at runtime instead of a baked-in path.
        $this->assertStringContainsString('%~dp0', $content);
        $this->assertStringContainsString('PROJECT_ROOT', $content);

        // Prefers php from PATH, with a clear error if it's missing.
        $this->assertStringContainsString('where php', $content);
        $this->assertStringContainsString('php artisan queue:work database', $content);
        $this->assertStringContainsString('PATH', $content);

        // Never embeds this machine's real PHP binary or project path.
        $this->assertStringNotContainsString(PHP_BINARY, $content);
        $this->assertStringNotContainsString(base_path(), $content);

        $this->assertStringContainsString('--queue=default', $content);
        $this->assertStringContainsString('--sleep=3', $content);
        $this->assertStringContainsString('--tries=1', $content);
        $this->assertStringContainsString('--timeout=3600', $content);
        $this->assertStringContainsString('storage\\logs\\queue-worker.log', $content);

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
        $this->assertStringContainsString('%~dp0', $content);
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
