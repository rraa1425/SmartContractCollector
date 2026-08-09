<?php

namespace App\Console\Commands;

use App\Models\ImportSession;
use App\Support\ImportSessionStoragePath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Read-only diagnostic for the ZIP dataset-import pipeline — never touches
 * a queue, a session, or the filesystem beyond checking whether a path is
 * writable/exists. Exists because a session stuck on status=uploaded gives
 * no obvious signal of *why* (no worker running? jobs piling up? a prior
 * failure?) — see docs/PROGRESS_LOG.md for the incident this command was
 * added for. Never prints a full filesystem path or any secret — only
 * booleans/counts and short, safe summaries.
 */
class ImportsDoctor extends Command
{
    protected $signature = 'imports:doctor';

    protected $description = 'Read-only diagnostics for the ZIP dataset-import queue pipeline (uploaded sessions, pending/failed jobs, storage writability)';

    public function handle(): int
    {
        $healthy = true;

        $connection = config('queue.default');
        $this->line("Queue connection: {$connection}");

        if ($connection !== 'database') {
            $this->warn('Queue connection is not "database" — PreviewDatasetImportJob/ImportDatasetBatchJob still need whatever worker matches this connection to be running.');
        }

        $pendingJobs = (int) DB::table('jobs')->count();
        $this->{$pendingJobs > 0 ? 'warn' : 'info'}("Pending jobs in the queue: {$pendingJobs}");

        $oldestPending = DB::table('jobs')->orderBy('created_at')->first();
        if ($oldestPending !== null) {
            $ageSeconds = now()->getTimestamp() - (int) $oldestPending->created_at;
            $this->warn("Oldest pending job age: {$ageSeconds}s".($ageSeconds > 300 ? ' — likely no worker is currently processing this queue.' : ''));
            $healthy = $healthy && $ageSeconds <= 300;
        }

        $failedJobs = (int) DB::table('failed_jobs')->count();
        $this->{$failedJobs > 0 ? 'warn' : 'info'}("Failed jobs on record: {$failedJobs}");

        $stuckSessions = ImportSession::query()->where('status', ImportSession::STATUS_UPLOADED)->count();
        $this->{$stuckSessions > 0 ? 'warn' : 'info'}("Import sessions sitting at status=uploaded: {$stuckSessions}");

        $importsRoot = ImportSessionStoragePath::root();
        $storageWritable = is_dir($importsRoot) ? is_writable($importsRoot) : is_writable(dirname($importsRoot));
        $this->{$storageWritable ? 'info' : 'error'}('storage/app/imports writable: '.($storageWritable ? 'yes' : 'no'));
        $healthy = $healthy && $storageWritable;

        foreach (ImportSession::query()->where('status', ImportSession::STATUS_UPLOADED)->get() as $session) {
            $zipExists = is_file(ImportSessionStoragePath::zipFileForId($session->id));
            $this->line("  session #{$session->id}: zip present = ".($zipExists ? 'yes' : 'no').', preview_dispatched_at = '.($session->preview_dispatched_at?->toDateTimeString() ?? 'null').', preview_started_at = '.($session->preview_started_at?->toDateTimeString() ?? 'null'));
        }

        $this->newLine();
        $this->line($healthy ? 'Overall: looks healthy.' : 'Overall: at least one check needs attention — see warnings above.');

        return $healthy ? self::SUCCESS : self::FAILURE;
    }
}
