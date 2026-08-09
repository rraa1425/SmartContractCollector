<?php

namespace App\Services\Imports;

use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Models\ImportSessionEvent;
use App\Support\DatasetStoragePath;
use App\Support\ImportSessionStoragePath;
use Illuminate\Support\Facades\File;
use Throwable;

/**
 * Imports the next batch of an ImportSession — or resumes one that crashed
 * partway through — into its own new Dataset. Never re-extracts or
 * re-reads the ZIP (that already happened once, during preview); only ever
 * selects still-pending App\Models\ImportSessionContract rows.
 *
 * Resumability (section 10): a batch dataset is created with
 * status=collecting *before* any contract is processed. If a later call
 * finds a dataset already sitting in that state for this session (i.e. a
 * prior attempt never reached completion), it resumes into that exact same
 * Dataset instead of creating a new one — filling in only the remaining
 * slots up to the batch size, since some of the batch's rows may already
 * be marked imported from the earlier attempt. This relies entirely on
 * each row's own persisted status (never a raw line number), so an
 * already-imported row can never be processed twice.
 */
class ImportSessionBatchService
{
    public function __construct(
        private readonly ImportRecordCollector $recordCollector,
        private readonly DatasetBatchPopulator $populator,
        private readonly ImportSessionReportWriter $reports,
    ) {
    }

    /**
     * @return array{dataset: ?Dataset, remaining_pending: int}
     */
    public function importNextBatch(ImportSession $session): array
    {
        $batchSize = max(1, (int) config('imports.max_import_contracts_per_batch'));

        $dataset = Dataset::query()
            ->where('import_session_id', $session->id)
            ->where('status', Dataset::STATUS_COLLECTING)
            ->orderByDesc('import_batch_number')
            ->first();

        $isResume = $dataset !== null;

        $alreadyHandledForThisDataset = $isResume
            ? ImportSessionContract::query()->where('imported_dataset_id', $dataset->id)->count()
            : 0;

        $remainingSlots = $isResume ? max(0, $batchSize - $alreadyHandledForThisDataset) : $batchSize;

        $pendingRows = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->where('status', ImportSessionContract::STATUS_PENDING_NEXT_BATCH)
            ->orderBy('sequence_index')
            ->limit($remainingSlots)
            ->get();

        if ($pendingRows->isEmpty()) {
            if ($isResume) {
                $this->finalizeBatchDataset($dataset);
            }

            $this->refreshSessionState($session);

            return ['dataset' => null, 'remaining_pending' => (int) $session->fresh()->pending_count];
        }

        if (! $isResume) {
            $dataset = Dataset::create([
                'name' => $session->name.' - Batch '.($session->batches_count + 1),
                'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
                'status' => Dataset::STATUS_COLLECTING,
                'import_session_id' => $session->id,
                'import_batch_number' => $session->batches_count + 1,
                'target_count' => $pendingRows->count(),
                'started_at' => now(),
            ]);

            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_BATCH_STARTED,
                'app.import_session_event_batch_started',
                ['batch_number' => $dataset->import_batch_number, 'target_count' => $dataset->target_count]
            );
        }

        $session->update(['status' => ImportSession::STATUS_IMPORTING]);

        $stagingRoot = $this->recordCollector->resolveRoot(ImportSessionStoragePath::stagingForId($session->id));
        $datasetPath = DatasetStoragePath::forId($dataset->id);

        try {
            $this->populator->populate($dataset, $datasetPath, $stagingRoot, $pendingRows);
        } catch (Throwable $exception) {
            $dataset->update([
                'status' => Dataset::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => __('app.import_batch_failed_generic'),
            ]);

            $session->update([
                'status' => ImportSession::STATUS_FAILED,
                'failed_at' => now(),
                'failure_message' => __('app.import_batch_failed_generic'),
            ]);

            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_BATCH_FAILED,
                'app.import_session_event_batch_failed',
                ['batch_number' => $dataset->import_batch_number]
            );

            $this->reports->write($session->fresh());

            return ['dataset' => $dataset->fresh(), 'remaining_pending' => (int) $session->fresh()->pending_count];
        }

        $isNewBatch = ! $isResume;
        $this->finalizeBatchDataset($dataset, isNewBatch: $isNewBatch, session: $session);
        $this->refreshSessionState($session);

        return ['dataset' => $dataset->fresh(), 'remaining_pending' => (int) $session->fresh()->pending_count];
    }

    /**
     * Marks a batch's dataset completed once every row assigned to it has
     * been either imported or has permanently failed — never leaves an
     * empty Dataset behind if nothing in the batch actually succeeded.
     */
    private function finalizeBatchDataset(Dataset $dataset, bool $isNewBatch = false, ?ImportSession $session = null): void
    {
        $importedCount = ImportSessionContract::query()
            ->where('imported_dataset_id', $dataset->id)
            ->where('status', ImportSessionContract::STATUS_IMPORTED)
            ->count();

        if ($importedCount === 0) {
            $datasetId = $dataset->id;
            $dataset->delete();

            try {
                File::deleteDirectory(DatasetStoragePath::forId($datasetId));
            } catch (Throwable) {
                // Nothing was ever written for this id — nothing to clean up.
            }

            return;
        }

        $dataset->update([
            'contracts_count' => $importedCount,
            'accepted_count' => $importedCount,
            'rejected_count' => 0,
            'duplicate_count' => 0,
            'target_count' => $importedCount,
            'status' => Dataset::STATUS_COMPLETED,
            'completed_at' => now(),
            'verification_status' => $this->readVerificationStatus($dataset->id),
        ]);

        if ($isNewBatch && $session !== null) {
            $session->increment('batches_count');
        }

        ImportSessionEvent::record(
            $dataset->import_session_id,
            ImportSessionEvent::TYPE_BATCH_COMPLETED,
            'app.import_session_event_batch_completed',
            ['batch_number' => $dataset->import_batch_number, 'imported_count' => $importedCount]
        );
    }

    private function readVerificationStatus(int $datasetId): ?string
    {
        try {
            $path = DatasetStoragePath::forId($datasetId).'/verification_report.json';
        } catch (Throwable) {
            return null;
        }

        if (! is_file($path)) {
            return null;
        }

        $decoded = json_decode((string) File::get($path), true);

        return is_array($decoded) && is_string($decoded['status'] ?? null) ? $decoded['status'] : null;
    }

    private function refreshSessionState(ImportSession $session): void
    {
        $pending = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->where('status', ImportSessionContract::STATUS_PENDING_NEXT_BATCH)
            ->count();

        $imported = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->where('status', ImportSessionContract::STATUS_IMPORTED)
            ->count();

        $wasAlreadyCompleted = $session->status === ImportSession::STATUS_COMPLETED;

        $session->update([
            'pending_count' => $pending,
            'imported_count' => $imported,
            'status' => $pending > 0 ? ImportSession::STATUS_READY : ImportSession::STATUS_COMPLETED,
            'completed_at' => $pending > 0 ? null : now(),
        ]);

        if ($pending === 0 && ! $wasAlreadyCompleted) {
            ImportSessionEvent::record(
                $session->id,
                ImportSessionEvent::TYPE_SESSION_COMPLETED,
                'app.import_session_event_session_completed',
                ['imported_count' => $imported]
            );
        }

        $this->reports->write($session->fresh());
    }
}
