<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers `php artisan collector:supervisor-config` — must generate a config
 * from this project's real, current paths, must never touch
 * /etc/supervisor itself (installing there requires root and is a
 * separate, explicit step — see deploy/bootstrap-ubuntu.sh), and on Linux
 * specifically must never contain a Windows-style "C:\" path.
 */
class CollectorSupervisorConfigCommandTest extends TestCase
{
    public function test_it_generates_a_config_with_the_real_project_path_and_required_directives(): void
    {
        $outputPath = storage_path('app/testing-supervisor-output.conf');
        @unlink($outputPath);

        $this->artisan('collector:supervisor-config', [
            '--user' => 'deploy-user',
            '--output' => $outputPath,
            '--timeout' => 1800,
        ])->assertExitCode(0);

        $this->assertFileExists($outputPath);
        $content = File::get($outputPath);

        $this->assertStringContainsString('[program:smart-contract-collector-worker]', $content);
        $this->assertStringContainsString('command='.PHP_BINARY, $content);
        $this->assertStringContainsString(base_path('artisan'), $content);
        $this->assertStringContainsString('directory='.base_path(), $content);
        $this->assertStringContainsString('queue:work database', $content);
        $this->assertStringContainsString('--queue=default', $content);
        $this->assertStringContainsString('--sleep=3', $content);
        $this->assertStringContainsString('--tries=1', $content);
        $this->assertStringContainsString('--timeout=1800', $content);
        $this->assertStringContainsString('autostart=true', $content);
        $this->assertStringContainsString('autorestart=true', $content);
        $this->assertStringContainsString('stopasgroup=true', $content);
        $this->assertStringContainsString('killasgroup=true', $content);
        $this->assertStringContainsString('numprocs=1', $content);
        // stopwaitsecs must exceed the queue:work --timeout (1800 + 10).
        $this->assertStringContainsString('stopwaitsecs=1810', $content);
        $this->assertStringContainsString(storage_path('logs/queue-worker.log'), $content);
        $this->assertStringContainsString('user=deploy-user', $content);

        @unlink($outputPath);
    }

    public function test_default_output_path_is_deploy_generated_conf(): void
    {
        $defaultPath = base_path('deploy/generated/smart-contract-collector-worker.conf');
        $backup = is_file($defaultPath) ? File::get($defaultPath) : null;

        try {
            $this->artisan('collector:supervisor-config')->assertExitCode(0);

            $this->assertFileExists($defaultPath);
            $this->assertStringContainsString('[program:smart-contract-collector-worker]', File::get($defaultPath));
        } finally {
            if ($backup !== null) {
                File::put($defaultPath, $backup);
            } else {
                @unlink($defaultPath);
            }
        }
    }

    /**
     * The command must never write into /etc/supervisor itself — that is
     * an explicit, separate root step. This is checked by proving the
     * command run here leaves that exact file byte-for-byte unchanged,
     * regardless of whether Supervisor happens to be installed on the
     * machine running this test.
     */
    public function test_it_never_touches_etc_supervisor_conf_d(): void
    {
        $systemTarget = '/etc/supervisor/conf.d/smart-contract-collector-worker.conf';
        $before = is_file($systemTarget) ? file_get_contents($systemTarget) : null;

        $outputPath = storage_path('app/testing-supervisor-isolation.conf');

        $this->artisan('collector:supervisor-config', ['--output' => $outputPath])->assertExitCode(0);

        $after = is_file($systemTarget) ? file_get_contents($systemTarget) : null;
        $this->assertSame($before, $after);

        @unlink($outputPath);
    }

    /**
     * On an actual Linux run, nothing in the generated config may contain
     * a Windows-style drive path — every path must come from this
     * project's own real (Linux) base_path()/PHP_BINARY. On a non-Linux
     * dev machine this is structurally impossible to assert (base_path()
     * itself legitimately starts with "C:\" there), so the test only runs
     * its meaningful assertion on Linux.
     */
    public function test_generated_config_never_contains_a_windows_drive_path_on_linux(): void
    {
        if (PHP_OS_FAMILY !== 'Linux') {
            $this->markTestSkipped('Only meaningful when actually generated on Linux.');
        }

        $outputPath = storage_path('app/testing-supervisor-linux.conf');

        $this->artisan('collector:supervisor-config', ['--output' => $outputPath])->assertExitCode(0);

        $content = File::get($outputPath);
        $this->assertDoesNotMatchRegularExpression('/[A-Za-z]:\\\\/', $content);

        @unlink($outputPath);
    }
}
