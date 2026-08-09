<?php

namespace App\Services\Imports;

use App\Exceptions\InvalidDatasetZipException;
use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Models\ImportSessionEvent;
use App\Support\ImportSessionStoragePath;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Runs the one-time preview scan for an ImportSession: extracts the
 * already-uploaded ZIP, reads its records in deterministic order, classifies
 * every candidate contract (App\Services\Imports\ImportSessionClassifier),
 * persists one App\Models\ImportSessionContract row per candidate, and
 * updates the session's summary counters. Never creates a Dataset — see
 * App\Services\Imports\ImportSessionBatchService for that.
 */
class ImportSessionPreviewService
{
    public function __construct(
        private readonly DatasetZipInspector $inspector,
        private readonly ImportRecordCollector $collector,
        private readonly ImportSessionClassifier $classifier,
        private readonly ImportSessionReportWriter $reports,
        private readonly GlobalContractDuplicateIndex $duplicateIndex,
    ) {
    }

    public function preview(ImportSession $session): ImportSession
    {
        $session->update(['status' => ImportSession::STATUS_PREVIEWING, 'started_at' => $session->started_at ?? now()]);
        Log::info('Preview status changed to previewing', ['import_session_id' => $session->id]);

        try {
            Log::info('Preview ZIP inspection started', ['import_session_id' => $session->id]);

            $zipPath = ImportSessionStoragePath::zipFileForId($session->id);
            $stagingPath = ImportSessionStoragePath::stagingForId($session->id);

            $stats = $this->inspector->inspectAndExtract($zipPath, $stagingPath);

            Log::info('Preview ZIP inspection completed', [
                'import_session_id' => $session->id,
                'total_entries' => $stats['total_entries'],
                'uncompressed_total_bytes' => $stats['uncompressed_total_bytes'],
            ]);

            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_ZIP_INSPECTED,
                'app.import_session_event_zip_inspected',
                ['total_entries' => $stats['total_entries']]
            );

            $root = $this->collector->resolveRoot($stagingPath);
            $collected = $this->collector->collect($root);
            $rawRecords = $collected['records'];

            Log::info('Preview records collected', [
                'import_session_id' => $session->id,
                'records_count' => count($rawRecords),
                'order_source' => $collected['order_source'],
            ]);

            // Built once per preview run (a handful of bulk queries total,
            // never one per candidate contract) so duplicate detection is
            // global — against every contract already collected in any
            // Dataset, not just the records inside this ZIP.
            $globalIndex = $this->duplicateIndex->build();

            $classified = $this->classifier->classify($rawRecords, $root, $globalIndex);

            DB::transaction(function () use ($session, $classified) {
                // Idempotent: a re-run of preview (e.g. retry after a
                // transient failure) always starts from a clean slate of
                // classification rows rather than accumulating duplicates.
                ImportSessionContract::query()->where('import_session_id', $session->id)->delete();

                $now = now();

                foreach (array_chunk($classified, 500) as $chunk) {
                    $insertable = array_map(static function (array $row) use ($session, $now) {
                        $row['import_session_id'] = $session->id;
                        $row['created_at'] = $now;
                        $row['updated_at'] = $now;

                        return $row;
                    }, $chunk);

                    ImportSessionContract::query()->insert($insertable);
                }
            });

            $counts = $this->countsFor($session);

            Log::info('Preview classification completed', [
                'import_session_id' => $session->id,
                'pending' => $counts['pending'],
                'duplicate' => $counts['duplicate'],
                'rejected' => $counts['rejected'],
            ]);

            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_CONTRACTS_CLASSIFIED,
                'app.import_session_event_contracts_classified',
                [
                    'candidate_contracts_count' => count($rawRecords),
                    'valid_contracts_count' => $counts['pending'],
                    'duplicate_count' => $counts['duplicate'],
                    'rejected_count' => $counts['rejected'],
                ]
            );

            $session->update([
                'status' => ImportSession::STATUS_READY,
                'total_entries' => $stats['total_entries'],
                'candidate_contracts_count' => count($rawRecords),
                'valid_contracts_count' => $counts['pending'],
                'duplicate_count' => $counts['duplicate'],
                'rejected_count' => $counts['rejected'],
                'pending_count' => $counts['pending'],
            ]);

            $fresh = $session->fresh();
            $this->reports->write($fresh);

            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_PREVIEW_READY,
                'app.import_session_event_preview_ready',
                ['valid_contracts_count' => $counts['pending']]
            );

            Log::info('Preview completed', ['import_session_id' => $session->id, 'status' => ImportSession::STATUS_READY]);

            return $fresh;
        } catch (Throwable $exception) {
            // A permanent validation failure (corrupt ZIP, Zip Slip,
            // symlink, over a limit, no dataset file, ...) is never
            // auto-retried — see PreviewDatasetImportJob's $tries = 1 — so
            // simply recording it here (never rethrowing) is enough for the
            // session's own state to be the single source of truth the UI
            // reads, without the queue worker also logging a "job failed"
            // entry for something that was never a bug.
            $message = $exception instanceof InvalidDatasetZipException
                ? $exception->getMessage()
                : __('app.import_session_preview_failed');

            // Safe by construction: only the exception's class name and the
            // already-safe, translated $message are logged — never
            // $exception->getMessage() directly (which could contain a raw
            // filesystem path), never stored_zip_path, never ZIP content.
            Log::warning('Preview failed', [
                'import_session_id' => $session->id,
                'exception_class' => get_class($exception),
                'safe_message' => $message,
            ]);

            $session->update([
                'status' => ImportSession::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => $message,
            ]);

            ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_PREVIEW_FAILED, 'app.import_session_event_preview_failed');

            return $session->fresh();
        }
    }

    /**
     * @return array{duplicate: int, rejected: int, pending: int}
     */
    private function countsFor(ImportSession $session): array
    {
        $duplicate = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->whereIn('status', [
                ImportSessionContract::STATUS_DUPLICATE_ADDRESS,
                ImportSessionContract::STATUS_DUPLICATE_SOURCE_HASH,
                ImportSessionContract::STATUS_DUPLICATE_BYTECODE_HASH,
            ])
            ->count();

        $rejected = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->whereIn('status', [
                ImportSessionContract::STATUS_INVALID_ADDRESS,
                ImportSessionContract::STATUS_MISSING_SOLIDITY,
                ImportSessionContract::STATUS_INVALID_OR_MISSING_ABI,
                ImportSessionContract::STATUS_INVALID_OR_MISSING_BYTECODE,
            ])
            ->count();

        $pending = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->where('status', ImportSessionContract::STATUS_PENDING_NEXT_BATCH)
            ->count();

        return ['duplicate' => $duplicate, 'rejected' => $rejected, 'pending' => $pending];
    }
}
