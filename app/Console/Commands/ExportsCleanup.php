<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Deletes leftover files under storage/app/exports/tmp/ (merged-export ZIP
 * temp files — see App\Services\MergedExportZipBuilder) older than
 * config('export.merged_temp_retention_hours'). Only a safety net: the
 * normal path already deletes each ZIP immediately after it is streamed
 * back (deleteFileAfterSend(true) in App\Http\Controllers\
 * MergedExportController::zip()) — this only catches a file left behind by
 * a request that never finished (e.g. the process was killed mid-response).
 * CSV/JSON merged exports never touch disk at all, so there is nothing for
 * this command to do for those formats.
 */
class ExportsCleanup extends Command
{
    protected $signature = 'exports:cleanup';

    protected $description = 'Delete expired merged-export temp files (storage/app/exports/tmp/*)';

    public function handle(): int
    {
        $tmpDir = storage_path('app/exports/tmp');

        if (! is_dir($tmpDir)) {
            $this->info('Nothing to clean up — storage/app/exports/tmp does not exist yet.');

            return self::SUCCESS;
        }

        $retentionHours = (int) config('export.merged_temp_retention_hours');
        $cutoff = now()->subHours($retentionHours)->getTimestamp();
        $deleted = 0;

        foreach (File::files($tmpDir) as $file) {
            if ($file->getMTime() < $cutoff) {
                File::delete($file->getPathname());
                $deleted++;
            }
        }

        $this->info("Cleaned up {$deleted} expired merged-export temp file(s) (older than {$retentionHours}h).");

        return self::SUCCESS;
    }
}
