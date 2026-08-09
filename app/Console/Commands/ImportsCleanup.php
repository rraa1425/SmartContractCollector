<?php

namespace App\Console\Commands;

use App\Models\ImportSession;
use App\Support\ImportSessionStoragePath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

/**
 * Deletes the on-disk ZIP/staging folder (storage/app/imports/sessions/{id}/)
 * for import sessions that reached a terminal state more than
 * config('imports.temporary_zip_retention_hours') ago. Read-only regarding
 * every other table: never touches `datasets` or `contracts`, never deletes
 * an ImportSession row itself (only its files — see
 * Admin\ImportSessionsController::destroy() for the actual session
 * deletion, which is a separate, explicit, admin-only action), and never
 * touches a still-active session's files regardless of age. Every path
 * deleted is built exclusively from App\Support\ImportSessionStoragePath,
 * which refuses to resolve outside storage/app/imports.
 */
class ImportsCleanup extends Command
{
    protected $signature = 'imports:cleanup';

    protected $description = 'Delete expired ZIP dataset-import staging folders (storage/app/imports/sessions/*) for finished sessions';

    public function handle(): int
    {
        $retentionHours = (int) config('imports.temporary_zip_retention_hours');
        $cutoff = now()->subHours($retentionHours);

        $expired = ImportSession::query()
            ->whereNotIn('status', ImportSession::ACTIVE_STATUSES)
            ->where(function ($query) use ($cutoff) {
                $query->where('completed_at', '<', $cutoff)
                    ->orWhere('failed_at', '<', $cutoff)
                    ->orWhere(function ($inner) use ($cutoff) {
                        $inner->whereNull('completed_at')->whereNull('failed_at')->where('updated_at', '<', $cutoff);
                    });
            })
            ->get();

        $deleted = 0;

        foreach ($expired as $session) {
            $path = ImportSessionStoragePath::forId($session->id);

            if (is_dir($path)) {
                File::deleteDirectory($path);
                $deleted++;
            }
        }

        $this->info("Cleaned up staging files for {$deleted} expired import session(s) (older than {$retentionHours}h).");

        return self::SUCCESS;
    }
}
