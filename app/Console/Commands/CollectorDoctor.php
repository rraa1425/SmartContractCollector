<?php

namespace App\Console\Commands;

use App\Services\CollectorService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;
use Illuminate\Support\Facades\Schema;

/**
 * A read-only readiness check for the Smart Contract Collector and the
 * Laravel Queue it runs behind — never collects a single contract, never
 * writes to the database, never prints a secret. Meant to be run right
 * after moving the project to a new machine (Windows dev → Ubuntu
 * production, or vice versa) to answer "is this actually ready?" in one
 * command instead of clicking through the admin settings page and reading
 * storage/logs/laravel.log by hand.
 */
class CollectorDoctor extends Command
{
    /**
     * @var string
     */
    protected $signature = 'collector:doctor';

    /**
     * @var string
     */
    protected $description = 'Check whether the Collector (Python + Queue) is ready to run, without collecting anything';

    private bool $allPassed = true;

    public function __construct(private readonly CollectorService $collector)
    {
        parent::__construct();
    }

    public function handle(): int
    {
        $this->line('Smart Contract Collector — readiness check');
        $this->line(str_repeat('-', 60));

        $this->checkOperatingSystem();
        $this->checkPhpExecutable();
        $pythonReady = $this->checkPythonExecutable();
        $this->checkPythonVersion($pythonReady);
        $scriptReady = $this->checkCollectorScript();
        $this->checkCollectorHelp($pythonReady, $scriptReady);
        $this->checkRequestsModule($pythonReady);
        $this->checkQueueConnection();
        $this->checkJobsTable();
        $this->checkWritablePaths();
        $this->checkEtherscanKey();
        $this->checkZipArchive();

        $this->line(str_repeat('-', 60));
        $this->line($this->allPassed ? 'Result: all checks passed.' : 'Result: one or more checks FAILED — see fixes above.');

        return $this->allPassed ? self::SUCCESS : self::FAILURE;
    }

    private function checkOperatingSystem(): void
    {
        $this->report('Operating system', true, PHP_OS_FAMILY.' (PHP '.PHP_VERSION.')');
    }

    private function checkPhpExecutable(): void
    {
        $this->report('PHP executable', PHP_BINARY !== '', PHP_BINARY);
    }

    private function checkPythonExecutable(): bool
    {
        $path = $this->collector->pythonExecutable();
        $extraArgs = $this->collector->pythonExtraArgs();
        $pass = $path !== '' && is_file($path);

        $detail = $path !== '' ? $path : '(none resolved)';
        if ($extraArgs !== []) {
            $detail .= ' '.implode(' ', $extraArgs);
        }

        $this->report(
            'Python executable',
            $pass,
            $detail,
            'Install Python 3 and make sure it is on PATH, or set COLLECTOR_PYTHON in .env, or fill in the Python path in the admin settings page.'
        );

        return $pass;
    }

    private function checkPythonVersion(bool $pythonReady): void
    {
        if (! $pythonReady) {
            $this->report('Python version', false, null, 'Fix the Python executable check above first.');

            return;
        }

        $result = Process::path(base_path())
            ->timeout(10)
            ->run([$this->collector->pythonExecutable(), ...$this->collector->pythonExtraArgs(), '--version']);

        $version = trim($result->output().$result->errorOutput());

        $this->report(
            'Python version',
            $result->successful(),
            $version !== '' ? $version : null,
            'Running "--version" against the resolved Python executable failed — verify it is a real Python 3 interpreter.'
        );
    }

    private function checkCollectorScript(): bool
    {
        $path = $this->collector->scriptPath();
        $pass = $path !== '' && is_file($path);

        $this->report(
            'Collector script',
            $pass,
            $path !== '' ? $path : '(none resolved)',
            'Make sure collector/collect_etherscan.py exists in the project, or set COLLECTOR_SCRIPT in .env, or fill in the script path in the admin settings page.'
        );

        return $pass;
    }

    private function checkCollectorHelp(bool $pythonReady, bool $scriptReady): void
    {
        if (! $pythonReady || ! $scriptReady) {
            $this->report('Collector script runs ("--help")', false, null, 'Fix the Python executable and/or collector script checks above first.');

            return;
        }

        $result = Process::path(base_path())
            ->timeout(15)
            ->run([
                $this->collector->pythonExecutable(),
                ...$this->collector->pythonExtraArgs(),
                $this->collector->scriptPath(),
                '--help',
            ]);

        $this->report(
            'Collector script runs ("--help")',
            $result->successful(),
            $result->successful() ? 'exit code 0' : 'exit code '.$result->exitCode(),
            'Run the command shown above manually to see the full error — likely a syntax error or a missing import in collect_etherscan.py.'
        );
    }

    private function checkRequestsModule(bool $pythonReady): void
    {
        if (! $pythonReady) {
            $this->report('Python "requests" module', false, null, 'Fix the Python executable check above first.');

            return;
        }

        $result = Process::path(base_path())
            ->timeout(10)
            ->run([$this->collector->pythonExecutable(), ...$this->collector->pythonExtraArgs(), '-c', 'import requests']);

        $this->report(
            'Python "requests" module',
            $result->successful(),
            null,
            'Install it for this exact interpreter: run deploy/install-collector-dependencies.sh (Ubuntu) or "python -m pip install -r collector/requirements.txt" for the resolved interpreter above.'
        );
    }

    private function checkQueueConnection(): void
    {
        $connection = (string) config('queue.default');
        $pass = $connection !== 'sync';

        $this->report(
            'QUEUE_CONNECTION',
            $pass,
            $connection,
            'Collection runs in the background via a queue worker — set QUEUE_CONNECTION=database in .env (the project default) instead of "sync".'
        );
    }

    private function checkJobsTable(): void
    {
        $pass = false;
        $detail = null;

        try {
            $pass = Schema::hasTable('jobs');
            $detail = $pass ? 'table exists' : 'table missing';
        } catch (\Throwable) {
            $detail = 'could not check (database unreachable)';
        }

        $this->report(
            'Queue "jobs" table',
            $pass,
            $detail,
            'Run: php artisan queue:table && php artisan migrate --force'
        );
    }

    private function checkWritablePaths(): void
    {
        $paths = [
            'storage' => storage_path(),
            'bootstrap/cache' => base_path('bootstrap/cache'),
            'storage/app/datasets' => storage_path('app/datasets'),
        ];

        foreach ($paths as $label => $path) {
            $pass = is_dir($path) && is_writable($path);

            $this->report(
                "Writable: {$label}",
                $pass,
                $path,
                "Create the directory if missing and grant the web/queue user write access — never chmod 777. Example: mkdir -p \"{$path}\" && chown -R <site-user> \"{$path}\" && chmod -R 775 \"{$path}\""
            );
        }
    }

    private function checkEtherscanKey(): void
    {
        $configured = $this->collector->apiKey() !== null;

        $this->report(
            'Etherscan API key',
            $configured,
            $configured ? 'configured' : 'not configured',
            'Set it in the admin settings page, or ETHERSCAN_API_KEY in .env. The value itself is never shown by this command.'
        );
    }

    private function checkZipArchive(): void
    {
        $this->report(
            'PHP ZipArchive extension',
            class_exists('ZipArchive'),
            null,
            'Needed for the /export ZIP download — install the PHP zip extension (e.g. "apt install php8.3-zip" on Ubuntu) and restart PHP.'
        );
    }

    /**
     * Print one PASS/FAIL line and remember it for the final exit code.
     * $detail and $fix are shown only when present — never fabricated, and
     * never a secret value (callers only ever pass paths, versions,
     * booleans-as-words, or generic advice here).
     */
    private function report(string $label, bool $pass, ?string $detail = null, ?string $fix = null): void
    {
        if (! $pass) {
            $this->allPassed = false;
        }

        $status = $pass ? '<info>PASS</info>' : '<error>FAIL</error>';
        $line = sprintf('[%s] %s', $status, $label);

        if ($detail !== null && $detail !== '') {
            $line .= ' — '.$detail;
        }

        $this->line($line);

        if (! $pass && $fix !== null) {
            $this->line('        fix: '.$fix);
        }
    }
}
