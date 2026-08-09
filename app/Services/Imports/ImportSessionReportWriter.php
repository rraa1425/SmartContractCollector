<?php

namespace App\Services\Imports;

use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Support\ImportSessionStoragePath;
use Illuminate\Support\Facades\File;

/**
 * Writes the three session-level JSON reports (section 13) into
 * storage/app/imports/sessions/{id}/ — never into a Dataset's own storage
 * folder, and never containing an internal filesystem path. Called once
 * after preview classification, and refreshed after every batch (pending
 * counts change as batches consume pending_next_batch rows).
 */
class ImportSessionReportWriter
{
    /**
     * One row of removed_contracts.json — enriches a globally-duplicate
     * row with a localized "already exists in Dataset #X — name
     * (Batch Y)" line, built from the structured (never pre-translated)
     * existing_dataset_* fields ImportSessionClassifier stored in
     * `details`. Rows without that info (rejected/in-zip-duplicate rows)
     * are returned unchanged.
     *
     * @return array<string, mixed>
     */
    public function removedContractPayload(ImportSessionContract $row): array
    {
        $payload = [
            'sequence_index' => $row->sequence_index,
            'address' => $row->address,
            'status' => $row->status,
            'reason' => $row->reason,
        ];

        $details = $row->details !== null ? json_decode($row->details, true) : null;

        if (is_array($details) && isset($details['existing_dataset_id'])) {
            $payload['existing_dataset_id'] = $details['existing_dataset_id'];
            $payload['existing_dataset_name'] = $details['existing_dataset_name'] ?? null;
            $payload['existing_batch_number'] = $details['existing_batch_number'] ?? null;
            $payload['source_description'] = __('app.import_session_duplicate_source_label', [
                'id' => $details['existing_dataset_id'],
                'name' => $details['existing_dataset_name'] ?? '',
                'batch' => $details['existing_batch_number'] ?? '?',
            ]);
        }

        return $payload;
    }

    public function write(ImportSession $session): void
    {
        $sessionPath = ImportSessionStoragePath::forId($session->id);
        File::ensureDirectoryExists($sessionPath);

        $removed = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->whereIn('status', ImportSessionContract::REMOVED_STATUSES)
            ->orderBy('sequence_index')
            ->get(['sequence_index', 'address', 'status', 'reason', 'details']);

        $pending = ImportSessionContract::query()
            ->where('import_session_id', $session->id)
            ->where('status', ImportSessionContract::STATUS_PENDING_NEXT_BATCH)
            ->orderBy('sequence_index')
            ->get(['sequence_index', 'address']);

        File::put(
            $sessionPath.'/removed_contracts.json',
            json_encode($removed->map([$this, 'removedContractPayload'])->values(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        File::put(
            $sessionPath.'/pending_contracts.json',
            json_encode($pending->values(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );

        $datasets = $session->datasets()
            ->orderBy('import_batch_number')
            ->get(['id', 'import_batch_number', 'contracts_count', 'status'])
            ->map(static fn ($dataset) => [
                'dataset_id' => $dataset->id,
                'batch_number' => $dataset->import_batch_number,
                'contracts_count' => $dataset->contracts_count,
                'status' => $dataset->status,
            ])->values();

        File::put(
            $sessionPath.'/import_session_report.json',
            json_encode([
                'generated_at_utc' => now()->toIso8601String(),
                'zip_sha256' => $session->zip_sha256,
                'candidate_contracts_count' => $session->candidate_contracts_count,
                'valid_contracts_count' => $session->valid_contracts_count,
                'imported_count' => $session->imported_count,
                'duplicate_count' => $session->duplicate_count,
                'rejected_count' => $session->rejected_count,
                'pending_count' => $session->pending_count,
                'batches_count' => $session->batches_count,
                'datasets' => $datasets,
                'status' => $session->status,
                'started_at' => optional($session->started_at)->toIso8601String(),
                'completed_at' => optional($session->completed_at)->toIso8601String(),
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
        );
    }
}
