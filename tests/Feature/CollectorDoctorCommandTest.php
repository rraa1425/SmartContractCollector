<?php

namespace Tests\Feature;

use App\Services\SystemSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Tests\TestCase;

/**
 * Covers `php artisan collector:doctor` — the read-only readiness check
 * meant to be run right after moving the project to a new machine. Never
 * asserts the overall exit code is SUCCESS (several checks are genuinely
 * environment-dependent — e.g. phpunit.xml sets QUEUE_CONNECTION=sync for
 * the whole test suite, which the command correctly reports as a failing
 * check), only that it runs, reports every documented check, and never
 * leaks a secret value.
 */
class CollectorDoctorCommandTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_reports_every_documented_check(): void
    {
        Artisan::call('collector:doctor');
        $output = Artisan::output();

        foreach ([
            'Operating system',
            'PHP executable',
            'Python executable',
            'Python version',
            'Collector script',
            'Collector script runs',
            'Python "requests" module',
            'QUEUE_CONNECTION',
            'Queue "jobs" table',
            'Writable: storage',
            'Writable: bootstrap/cache',
            'Writable: storage/app/datasets',
            'Etherscan API key',
            'PHP ZipArchive extension',
        ] as $label) {
            $this->assertStringContainsString($label, $output);
        }
    }

    public function test_it_never_prints_the_admin_configured_etherscan_api_key(): void
    {
        app(SystemSettingsService::class)->set('etherscan_api_key', 'super-secret-key-value-123456');

        Artisan::call('collector:doctor');
        $output = Artisan::output();

        $this->assertStringContainsString('Etherscan API key', $output);
        $this->assertStringNotContainsString('super-secret-key-value-123456', $output);
    }

    public function test_it_never_prints_the_env_fallback_etherscan_api_key(): void
    {
        $previous = $_ENV['ETHERSCAN_API_KEY'] ?? null;
        putenv('ETHERSCAN_API_KEY=another-secret-999999');
        $_ENV['ETHERSCAN_API_KEY'] = 'another-secret-999999';

        try {
            Artisan::call('collector:doctor');
            $output = Artisan::output();

            $this->assertStringNotContainsString('another-secret-999999', $output);
        } finally {
            if ($previous === null) {
                putenv('ETHERSCAN_API_KEY');
                unset($_ENV['ETHERSCAN_API_KEY']);
            } else {
                putenv("ETHERSCAN_API_KEY={$previous}");
                $_ENV['ETHERSCAN_API_KEY'] = $previous;
            }
        }
    }

    /**
     * phpunit.xml pins QUEUE_CONNECTION=sync for the whole test suite (see
     * config/queue.php's default), which the command must treat as a
     * genuine failure — this project's design assumes a real background
     * queue, matching docs/PROJECT_PLAN.md.
     */
    public function test_the_command_fails_the_queue_connection_check_under_sync(): void
    {
        $this->assertSame('sync', config('queue.default'));

        $exitCode = Artisan::call('collector:doctor');
        $output = Artisan::output();

        $this->assertStringContainsString('FAIL', $output);
        $this->assertMatchesRegularExpression('/FAIL.*QUEUE_CONNECTION.*sync/', $output);
        $this->assertNotSame(0, $exitCode);
    }

    public function test_it_reports_a_configured_etherscan_key_as_passing_without_showing_it(): void
    {
        app(SystemSettingsService::class)->set('etherscan_api_key', 'configured-value-abc123');

        Artisan::call('collector:doctor');
        $output = Artisan::output();

        $this->assertMatchesRegularExpression('/PASS.*Etherscan API key/', $output);
    }
}
