<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Generates a Supervisor program config for the Laravel Queue worker from
 * this project's own real, current paths (PHP_BINARY, base_path()) — never
 * a value typed in by hand, so the generated file is always correct for
 * whichever machine it was run on. Only ever writes inside the project
 * (deploy/generated/) — installing it into /etc/supervisor/conf.d requires
 * root and is never done by this command or any other artisan command; see
 * deploy/bootstrap-ubuntu.sh for the one-time root step.
 */
class CollectorSupervisorConfig extends Command
{
    /**
     * @var string
     */
    protected $signature = 'collector:supervisor-config
                            {--user= : Linux user Supervisor should run the worker as (e.g. www-data)}
                            {--program=smart-contract-collector-worker : Supervisor program/group name}
                            {--php-bin= : PHP CLI binary to run artisan with (defaults to PHP_BINARY, the interpreter running this command)}
                            {--timeout=3600 : Passed through to queue:work --timeout}
                            {--output= : Where to write the generated file (defaults to deploy/generated/<program>.conf)}';

    /**
     * @var string
     */
    protected $description = 'Generate a Supervisor config for the queue worker from this project\'s real paths (does not touch /etc/supervisor)';

    public function handle(): int
    {
        $user = $this->option('user');
        $program = (string) $this->option('program');
        $timeout = max(1, (int) $this->option('timeout'));
        $stopwaitsecs = $timeout + 10;
        $phpBinary = (string) ($this->option('php-bin') ?: PHP_BINARY);

        $command = sprintf(
            '%s %s queue:work database --queue=default --sleep=3 --tries=1 --timeout=%d',
            $this->quoteIfNeeded($phpBinary),
            $this->quoteIfNeeded(base_path('artisan')),
            $timeout
        );

        $lines = [
            "[program:{$program}]",
            "command={$command}",
            'directory='.base_path(),
            'autostart=true',
            'autorestart=true',
            'stopasgroup=true',
            'killasgroup=true',
            'numprocs=1',
            "stopwaitsecs={$stopwaitsecs}",
            'stdout_logfile='.storage_path('logs/queue-worker.log'),
            'stdout_logfile_maxbytes=10MB',
            'redirect_stderr=true',
        ];

        if ($user !== null && $user !== '') {
            $lines[] = "user={$user}";
        }

        $content = implode("\n", $lines)."\n";

        $outputPath = $this->option('output') ?: base_path('deploy/generated/'.$program.'.conf');

        File::ensureDirectoryExists(dirname($outputPath));
        File::put($outputPath, $content);

        if (PHP_OS_FAMILY !== 'Linux') {
            $this->warn('Note: running on '.PHP_OS_FAMILY.', not Linux — Supervisor only runs on the actual Ubuntu server. Re-run this command there (or via deploy/bootstrap-ubuntu.sh) so PHP_BINARY and every path reflect the real server, not this machine.');
            $this->newLine();
        }

        $this->line($content);
        $this->info("Supervisor config written to: {$outputPath}");
        $this->newLine();
        $this->line('This file was NOT copied into /etc/supervisor — that requires root and is never done automatically.');
        $this->line('To finish installing it as root, run:');
        $this->line("  sudo cp \"{$outputPath}\" /etc/supervisor/conf.d/{$program}.conf");
        $this->line('  sudo supervisorctl reread');
        $this->line('  sudo supervisorctl update');
        $this->line("  sudo supervisorctl restart {$program}:*");

        return self::SUCCESS;
    }

    /**
     * Supervisor's command= line is split on whitespace; wrap a path that
     * contains a space in double quotes so it stays one argument. This is
     * output formatting for a generated config file, not a security
     * boundary — no shell is invoked anywhere in this command.
     */
    private function quoteIfNeeded(string $value): string
    {
        return str_contains($value, ' ') ? '"'.$value.'"' : $value;
    }
}
