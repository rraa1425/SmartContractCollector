<?php

namespace App\Jobs;

use App\Models\ImportSession;
use App\Models\ImportSessionEvent;
use App\Services\Imports\ImportSessionPreviewService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

/**
 * Runs the one-time preview scan for an ImportSession in the background —
 * never inside the upload HTTP request, so a large ZIP can never cause a
 * request timeout. All the actual work (extraction, validation,
 * classification) lives in App\Services\Imports\ImportSessionPreviewService;
 * this job is only the queue wrapper.
 */
class PreviewDatasetImportJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Not auto-retried: a preview failure is either a permanent validation
     * problem (corrupt ZIP, Zip Slip, over a limit — retrying changes
     * nothing) or a genuine bug, and both cases are recorded safely on the
     * session itself for a human to review — matching the same
     * never-auto-retry philosophy already used by App\Jobs\RunCollectorJob.
     */
    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $importSessionId)
    {
        $this->timeout = (int) config('collector.process_timeout_seconds', 3600);
    }

    /**
     * One preview job per session at a time.
     *
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('import-session-'.$this->importSessionId))->releaseAfter(5)->expireAfter($this->timeout)];
    }

    public function handle(ImportSessionPreviewService $preview): void
    {
        Log::info('Preview job started', ['import_session_id' => $this->importSessionId]);

        $session = ImportSession::find($this->importSessionId);

        if ($session === null) {
            Log::warning('PreviewDatasetImportJob: session not found', ['import_session_id' => $this->importSessionId]);

            return;
        }

        Log::info('Preview job found session', ['import_session_id' => $session->id, 'status' => $session->status]);

        // The very first write this job makes — a session stuck on
        // status=uploaded with preview_started_at still null proves the
        // job was never actually picked up by a worker (dispatched but
        // sitting in the `jobs` table); one with preview_started_at set
        // but no further progress proves it started and then crashed
        // before handle() returned. See ImportSessionController::store()
        // for the matching preview_dispatched_at, set right after dispatch.
        $session->update(['preview_started_at' => $session->preview_started_at ?? now()]);

        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_PREVIEW_STARTED, 'app.import_session_event_preview_started');

        $preview->preview($session);
    }

    /**
     * Guards on both STATUS_UPLOADED and STATUS_PREVIEWING — not just
     * PREVIEWING — because handle()'s very first statement (marking
     * preview_started_at) is itself a database write that can fail before
     * ImportSessionPreviewService::preview() ever runs its own
     * status=previewing update (e.g. a transient "database is locked").
     * A crash at that exact moment used to leave the session stuck showing
     * status=uploaded forever — the job had already permanently failed
     * (tries=1, no retry) but nothing ever told the session so. See
     * docs/PROGRESS_LOG.md for the real incident this guard was widened for.
     */
    public function failed(?\Throwable $exception): void
    {
        ImportSession::where('id', $this->importSessionId)
            ->whereIn('status', [ImportSession::STATUS_UPLOADED, ImportSession::STATUS_PREVIEWING])
            ->update([
                'status' => ImportSession::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => __('app.import_session_preview_failed'),
            ]);
    }
}
