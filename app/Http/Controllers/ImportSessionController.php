<?php

namespace App\Http\Controllers;

use App\Jobs\ImportDatasetBatchJob;
use App\Jobs\PreviewDatasetImportJob;
use App\Models\ImportSession;
use App\Models\ImportSessionEvent;
use App\Services\ExportService;
use App\Services\Imports\ImportSessionProgressService;
use App\Support\ImportSessionStoragePath;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\View\View;

/**
 * The official, single entry point for importing a Dataset from a ZIP
 * (Phase C, extended): upload -> ImportSession -> Preview -> batch
 * import(s). No synchronous single-shot import path exists anywhere in the
 * app anymore — see docs/PROGRESS_LOG.md for the migration note. Same
 * public access level as the rest of /collect/* today (no auth/admin
 * middleware) — only the permanent-delete action is admin-only, mirroring
 * Admin\DatasetsController::destroy().
 */
class ImportSessionController extends Controller
{
    public function __construct(
        private readonly ImportSessionProgressService $progress,
        private readonly ExportService $exports,
    ) {
    }

    public function store(Request $request): RedirectResponse
    {
        $maxKilobytes = intdiv((int) config('imports.max_zip_size_bytes'), 1024);

        $validated = $request->validate([
            'import_name' => ['required', 'string', 'max:255'],
            'dataset_zip' => ['required', 'file', 'mimes:zip', 'max:'.$maxKilobytes],
        ]);

        /** @var \Illuminate\Http\UploadedFile $file */
        $file = $request->file('dataset_zip');
        $sha256 = hash_file('sha256', $file->getRealPath()) ?: '';

        // Only an active admin can explicitly force a re-scan of a file
        // that was already fully imported — a plain checked checkbox from
        // a non-admin request is never honoured, regardless of what the
        // client sends.
        $forceRescan = (bool) $request->boolean('force_rescan') && (bool) $request->user()?->isActiveAdmin();

        if (! $forceRescan) {
            $completedDuplicate = ImportSession::query()
                ->where('zip_sha256', $sha256)
                ->where('status', ImportSession::STATUS_COMPLETED)
                ->latest('id')
                ->first();

            // The file was already fully imported before — never create a
            // new ImportSession, never touch the Queue, never re-run
            // Preview/Import for it. The uploaded temp file is discarded
            // by Laravel automatically since it is never moved anywhere.
            if ($completedDuplicate !== null) {
                return redirect()->route('collect.index')
                    ->withInput()
                    ->with('status', 'zip-already-imported')
                    ->with('duplicateSession', [
                        'id' => $completedDuplicate->id,
                        'name' => $completedDuplicate->name,
                        'completed_at' => optional($completedDuplicate->completed_at)->toIso8601String(),
                        'imported_count' => (int) $completedDuplicate->imported_count,
                        'show_url' => route('import-sessions.show', $completedDuplicate),
                    ]);
            }
        }

        $session = ImportSession::create([
            'name' => $validated['import_name'],
            // The original filename is stored for display only — never
            // used to build any path (see ImportSessionStoragePath, which
            // builds every path from the session's numeric id alone).
            'original_filename' => $file->getClientOriginalName(),
            'zip_sha256' => $sha256,
            'stored_zip_path' => '', // filled in right below, once the id exists
            'status' => ImportSession::STATUS_UPLOADED,
            'created_by' => $request->user()?->id,
        ]);

        $zipPath = ImportSessionStoragePath::zipFileForId($session->id);
        File::ensureDirectoryExists(dirname($zipPath));
        $file->move(dirname($zipPath), basename($zipPath));

        $session->update(['stored_zip_path' => $zipPath]);

        ImportSessionEvent::record(
            $session->id,
            ImportSessionEvent::TYPE_UPLOADED,
            'app.import_session_event_uploaded',
            $forceRescan ? ['forced_rescan' => true] : null
        );

        Log::info('Import session created', [
            'import_session_id' => $session->id,
            'original_filename' => $session->original_filename,
            'zip_sha256' => substr($sha256, 0, 12),
            'queue_connection' => config('queue.default'),
        ]);

        $hadPreviousSession = ImportSession::query()
            ->where('zip_sha256', $sha256)
            ->where('id', '!=', $session->id)
            ->exists();

        PreviewDatasetImportJob::dispatch($session->id);
        $session->update(['preview_dispatched_at' => now()]);

        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_PREVIEW_QUEUED, 'app.import_session_event_preview_queued');

        Log::info('Preview job dispatched', [
            'import_session_id' => $session->id,
            'job' => PreviewDatasetImportJob::class,
            'queue' => 'default',
        ]);

        return redirect()->route('import-sessions.show', $session)
            ->with('status', $hadPreviousSession ? 'session-created-duplicate-zip' : 'session-created');
    }

    public function show(ImportSession $importSession): View
    {
        $batches = $importSession->datasets()->orderBy('import_batch_number')->get();

        // "Export all batches" (section 5 of the merged-export feature)
        // only ever appears for a completed session with more than one
        // batch, all of which currently pass the exact same eligibility
        // check the /export page itself enforces — never a looser rule.
        $canExportAllBatches = $importSession->status === ImportSession::STATUS_COMPLETED
            && $batches->count() > 1
            && $batches->every(fn ($dataset) => $this->exports->isExportable($dataset));

        return view('import-sessions.show', [
            'session' => $importSession,
            'datasets' => $batches,
            'queueWaitWarning' => $this->queueWaitWarning($importSession),
            'canResendPreview' => $importSession->status === ImportSession::STATUS_UPLOADED
                && ! $importSession->contracts()->exists(),
            'progress' => $this->progress->build($importSession),
            'canExportAllBatches' => $canExportAllBatches,
            'exportAllBatchesIds' => $canExportAllBatches ? $batches->pluck('id')->values()->all() : [],
        ]);
    }

    /**
     * Safe JSON snapshot polled by the session page while a preview or
     * batch job is running — never exposes a filesystem path or raw
     * exception text. Includes every raw counter the page already showed
     * (unchanged, for backward compatibility) plus the derived progress
     * payload from ImportSessionProgressService (phase/message/percent/
     * timeline/batches/events) so the page can re-render fully from one
     * response without a full-page reload on every poll.
     */
    public function status(ImportSession $importSession): JsonResponse
    {
        $batchSize = max(1, (int) config('imports.max_import_contracts_per_batch'));
        $valid = (int) $importSession->valid_contracts_count;

        return response()->json(array_merge([
            'status' => $importSession->status,
            'total_entries' => $importSession->total_entries,
            'candidate_contracts_count' => $importSession->candidate_contracts_count,
            'valid_contracts_count' => $importSession->valid_contracts_count,
            'duplicate_count' => $importSession->duplicate_count,
            'rejected_count' => $importSession->rejected_count,
            'pending_count' => $importSession->pending_count,
            'imported_count' => $importSession->imported_count,
            'batches_count' => $importSession->batches_count,
            'current_batch_number' => in_array($importSession->status, [ImportSession::STATUS_IMPORTING, ImportSession::STATUS_PAUSED], true)
                ? $importSession->batches_count + 1
                : null,
            'estimated_batches_count' => $valid > 0 ? (int) ceil($valid / $batchSize) : null,
            'failure_message' => $importSession->status === ImportSession::STATUS_FAILED ? $importSession->failure_message : null,
            'queue_wait_warning' => $this->queueWaitWarning($importSession),
            'updated_at' => optional($importSession->updated_at)->toIso8601String(),
        ], $this->progress->build($importSession)));
    }

    /**
     * True only when the session is still sitting at status=uploaded and
     * preview_dispatched_at is older than the configured warning
     * threshold — a UI hint only (see config('imports.
     * queue_wait_warning_seconds')), never a status change.
     */
    private function queueWaitWarning(ImportSession $importSession): bool
    {
        if ($importSession->status !== ImportSession::STATUS_UPLOADED || $importSession->preview_dispatched_at === null) {
            return false;
        }

        $thresholdSeconds = (int) config('imports.queue_wait_warning_seconds');

        return $importSession->preview_dispatched_at->diffInSeconds(now()) > $thresholdSeconds;
    }

    public function startBatch(ImportSession $importSession): RedirectResponse
    {
        if (! in_array($importSession->status, ImportSession::BATCH_STARTABLE_STATUSES, true)) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['batch' => __('app.import_session_batch_forbidden')]);
        }

        ImportDatasetBatchJob::dispatch($importSession->id, importAll: false);

        return redirect()->route('import-sessions.show', $importSession)
            ->with('status', 'batch-started');
    }

    public function importAll(ImportSession $importSession): RedirectResponse
    {
        if (! in_array($importSession->status, ImportSession::BATCH_STARTABLE_STATUSES, true)) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['batch' => __('app.import_session_batch_forbidden')]);
        }

        ImportDatasetBatchJob::dispatch($importSession->id, importAll: true);

        return redirect()->route('import-sessions.show', $importSession)
            ->with('status', 'all-batches-started');
    }

    public function retry(ImportSession $importSession): RedirectResponse
    {
        if ($importSession->status !== ImportSession::STATUS_FAILED) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['batch' => __('app.import_session_batch_forbidden')]);
        }

        // A session that failed before a single ImportSessionContract row
        // was ever classified (preview itself failed) retries the preview;
        // otherwise it resumes batch importing exactly where it left off.
        if ($importSession->contracts()->exists()) {
            ImportDatasetBatchJob::dispatch($importSession->id, importAll: false);
        } else {
            PreviewDatasetImportJob::dispatch($importSession->id);
        }

        return redirect()->route('import-sessions.show', $importSession)
            ->with('status', 'retry-started');
    }

    public function cancel(ImportSession $importSession): RedirectResponse
    {
        $cancellable = [
            ImportSession::STATUS_UPLOADED,
            ImportSession::STATUS_READY,
            ImportSession::STATUS_PAUSED,
            ImportSession::STATUS_FAILED,
        ];

        if (! in_array($importSession->status, $cancellable, true)) {
            return redirect()->route('import-sessions.show', $importSession)
                ->withErrors(['cancel' => __('app.import_session_cancel_forbidden')]);
        }

        $importSession->update(['status' => ImportSession::STATUS_CANCELLED]);

        ImportSessionEvent::record($importSession->id, ImportSessionEvent::TYPE_SESSION_CANCELLED, 'app.import_session_event_cancelled');

        return redirect()->route('import-sessions.show', $importSession)
            ->with('status', 'session-cancelled');
    }
}
