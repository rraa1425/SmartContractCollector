<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\PreviewDatasetImportJob;
use App\Models\ImportSession;
use App\Support\ImportSessionStoragePath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;

/**
 * Permanently deletes an ImportSession — its own storage folder
 * (storage/app/imports/sessions/{id}/, i.e. the uploaded ZIP and the
 * extracted staging copy) and, via the database foreign keys themselves,
 * every App\Models\ImportSessionContract row that belonged to it
 * (cascadeOnDelete). Every Dataset the session ever produced is left
 * completely untouched — datasets.import_session_id is nullOnDelete, not
 * cascadeOnDelete, specifically so batch results always survive deleting
 * the session that produced them. Admin-only, mirroring
 * Admin\DatasetsController::destroy() exactly (same `admin` middleware
 * group in routes/web.php).
 */
class ImportSessionsController extends Controller
{
    public function destroy(ImportSession $importSession): RedirectResponse
    {
        if (in_array($importSession->status, ImportSession::ACTIVE_STATUSES, true)) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['delete' => __('app.import_session_delete_forbidden_active')]);
        }

        File::deleteDirectory(ImportSessionStoragePath::forId($importSession->id));

        $importSession->delete();

        return redirect()->route('logs.index')->with('status', 'import-session-deleted');
    }

    /**
     * Admin-only recovery action for a session stuck on status=uploaded
     * (the preview job was dispatched but never actually ran — e.g. no
     * queue worker was running at the time — see docs/PROGRESS_LOG.md for
     * the incident this exists for). Re-dispatches
     * PreviewDatasetImportJob for the *same* session id: never creates a
     * new session, never re-uploads or deletes the ZIP. Guarded inside a
     * transaction with lockForUpdate() so two concurrent clicks cannot
     * both dispatch — only the request that actually observes status
     * still exactly "uploaded" (and no import_session_contracts rows yet)
     * proceeds; the loser sees a clear "no longer eligible" error instead
     * of silently double-dispatching.
     */
    public function resendPreview(ImportSession $importSession): RedirectResponse
    {
        $dispatched = DB::transaction(function () use ($importSession) {
            $locked = ImportSession::query()->lockForUpdate()->find($importSession->id);

            if (
                $locked === null
                || $locked->status !== ImportSession::STATUS_UPLOADED
                || $locked->contracts()->exists()
            ) {
                return false;
            }

            $locked->update(['preview_dispatched_at' => now()]);

            return true;
        });

        if (! $dispatched) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['resend' => __('app.import_session_resend_forbidden')]);
        }

        PreviewDatasetImportJob::dispatch($importSession->id);

        Log::info('Preview job re-dispatched by admin', ['import_session_id' => $importSession->id]);

        return redirect()->route('import-sessions.show', $importSession)
            ->with('status', 'preview-resent');
    }
}
