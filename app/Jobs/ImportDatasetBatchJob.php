<?php

namespace App\Jobs;

use App\Models\ImportSession;
use App\Services\Imports\ImportSessionBatchService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Imports one batch (or, with $importAll, every remaining batch in a loop)
 * for an ImportSession — never inside an HTTP request. The heavy lifting
 * (which contracts, which Dataset, resumability) lives entirely in
 * App\Services\Imports\ImportSessionBatchService; this job is only the
 * queue wrapper, plus the "import all" loop.
 */
class ImportDatasetBatchJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * Not auto-retried by the queue — a failed batch is recorded safely on
     * both the batch's Dataset and the session (see
     * ImportSessionBatchService::importNextBatch()'s catch branch) and is
     * meant to be retried explicitly by the user pressing "Retry", which
     * resumes it correctly rather than blindly re-running.
     */
    public int $tries = 1;

    public int $timeout;

    public function __construct(public int $importSessionId, public bool $importAll = false)
    {
        $this->timeout = (int) config('collector.process_timeout_seconds', 3600);
    }

    /**
     * @return array<int, object>
     */
    public function middleware(): array
    {
        return [(new WithoutOverlapping('import-session-'.$this->importSessionId))->releaseAfter(5)->expireAfter($this->timeout)];
    }

    public function handle(ImportSessionBatchService $batches): void
    {
        $session = ImportSession::find($this->importSessionId);

        if ($session === null) {
            Log::warning('ImportDatasetBatchJob: session not found', ['import_session_id' => $this->importSessionId]);

            return;
        }

        if (! in_array($session->status, ImportSession::BATCH_STARTABLE_STATUSES, true)) {
            Log::info('ImportDatasetBatchJob: session not in a batch-startable state, skipping', [
                'import_session_id' => $session->id,
                'status' => $session->status,
            ]);

            return;
        }

        try {
            do {
                $result = $batches->importNextBatch($session->fresh());
                $processedSomething = $result['dataset'] !== null;
            } while ($this->importAll && $processedSomething && $result['remaining_pending'] > 0);
        } catch (Throwable $exception) {
            Log::error('ImportDatasetBatchJob crashed', [
                'import_session_id' => $this->importSessionId,
                'error' => $exception->getMessage(),
            ]);

            ImportSession::where('id', $this->importSessionId)->update([
                'status' => ImportSession::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => __('app.import_batch_failed_generic'),
            ]);
        }
    }

    /**
     * Guards on STATUS_IMPORTING *and* every BATCH_STARTABLE_STATUSES value
     * (ready/paused/failed) — not just IMPORTING — because handle()'s own
     * try/catch already covers a throw from importNextBatch() itself
     * (always updates unconditionally, see above); this failed() callback
     * only ever runs for a failure Laravel catches outside that try/catch:
     * before handle() starts (e.g. a transient "database is locked" during
     * job reservation) or from the catch block's own write failing. In
     * either case the session's status is still whatever it was *before*
     * this attempt, which is any BATCH_STARTABLE_STATUSES value, not
     * necessarily IMPORTING. See docs/PROGRESS_LOG.md for the matching real
     * incident on PreviewDatasetImportJob that motivated this same fix here.
     */
    public function failed(?Throwable $exception): void
    {
        ImportSession::where('id', $this->importSessionId)
            ->whereIn('status', [...ImportSession::BATCH_STARTABLE_STATUSES, ImportSession::STATUS_IMPORTING])
            ->update([
                'status' => ImportSession::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => __('app.import_batch_failed_generic'),
            ]);
    }
}
