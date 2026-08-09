<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Generates queue-worker.bat (the file the local Windows Task Scheduler job
 * runs) from this machine's real PHP_BINARY and project path, instead of a
 * PHP version hardcoded in source. Task Scheduler itself is a per-machine,
 * GUI/CLI-configured resource this project does not touch programmatically
 * — this command only ever writes the .bat file's contents.
 */
class CollectorWindowsWorker extends Command
{
    /**
     * @var string
     */
    protected $signature = 'collector:windows-worker
                            {--output= : Where to write the .bat file (defaults to queue-worker.bat in the project root)}
                            {--force : Overwrite the file if it already exists}';

    /**
     * @var string
     */
    protected $description = 'Generate queue-worker.bat using this machine\'s real PHP_BINARY and project path (never overwrites an existing file without --force)';

    public function handle(): int
    {
        $outputPath = $this->option('output') ?: base_path('queue-worker.bat');
        $content = $this->buildContent();

        if (is_file($outputPath) && ! $this->option('force')) {
            $this->warn("{$outputPath} already exists — leaving it untouched (the existing Windows Task Scheduler job depends on it).");
            $this->line('Re-run with --force to overwrite it with a freshly generated version. Preview of what would be written:');
            $this->newLine();
            $this->line($content);

            return self::SUCCESS;
        }

        File::put($outputPath, $content);

        $this->info("Written: {$outputPath}");
        $this->newLine();
        $this->line('Windows Task Scheduler is a local, per-machine setting and is not reconfigured automatically by this command.');
        $this->line('Task Scheduler is local-machine only — it is not part of the deployable project and must be set up again on each Windows machine that needs it, pointing at this .bat file.');

        return self::SUCCESS;
    }

    /**
     * --max-time=3600 makes `queue:work` exit *cleanly* (code 0) after at
     * most an hour — deliberately, so a long-running worker periodically
     * picks up code changes instead of caching stale class definitions
     * forever. But a clean exit is not a Task Scheduler "failure", so the
     * task's RestartOnFailure setting never fires for it — and with only a
     * LogonTrigger (no repeating trigger), nothing then restarts the
     * worker until the next Windows logon. In production this left the
     * `database` queue's jobs (e.g. PreviewDatasetImportJob) sitting
     * unpicked for hours whenever the last logon was more than ~1 hour
     * before a job was dispatched — see docs/PROGRESS_LOG.md for the
     * incident this fixed. The `:loop`/`goto loop` here closes that gap
     * entirely at the script level: every time queue:work exits (whether
     * via --max-time or a transient crash Task Scheduler's own
     * RestartOnFailure would otherwise have to catch), this same process
     * immediately restarts it — no dependency on Task Scheduler's trigger
     * granularity at all.
     */
    private function buildContent(): string
    {
        $phpBinary = PHP_BINARY;
        $projectPath = base_path();
        $logPath = storage_path('logs/queue-worker.log');

        return "@echo off\r\n"
            ."cd /d \"{$projectPath}\"\r\n"
            ."\r\n"
            .":loop\r\n"
            ."\"{$phpBinary}\" artisan queue:work database --queue=default --sleep=3 --tries=1 --timeout=3600 --max-time=3600 >> \"{$logPath}\" 2>&1\r\n"
            ."goto loop\r\n";
    }
}
