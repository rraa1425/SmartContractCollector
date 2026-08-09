<?php

namespace App\Services\Imports;

use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionEvent;
use Illuminate\Support\Collection;

/**
 * Turns one ImportSession's real, already-persisted columns (plus its
 * batch Dataset rows and its App\Models\ImportSessionEvent log) into the
 * structured payload the session's progress page renders — a percentage
 * (or an honest "indeterminate" flag when no real fraction can be
 * computed), a phase/message, an 8-step timeline, per-batch progress, and
 * a short real-time event log. Never queries Etherscan, never runs Python,
 * never changes any import/batch state — read-only derivation only.
 *
 * Percent is only ever computed from real counters (imported_count /
 * valid_contracts_count) — see B2's "no invented percentages" rule. A
 * single batch import runs as one atomic queue job with no incremental
 * per-contract commit (see App\Services\Imports\DatasetBatchPopulator), so
 * a batch that is still status=collecting has no real fractional progress
 * of its own yet — it is intentionally reported as indeterminate (0 known,
 * running) rather than a fabricated percentage, exactly the same principle
 * applied to the whole-session "previewing" phase.
 */
class ImportSessionProgressService
{
    /**
     * @var list<string>
     */
    private const TIMELINE_STEPS = [
        'upload',
        'queue',
        'inspect_zip',
        'classify_contracts',
        'prepare_batches',
        'import_batches',
        'verification_reports',
        'done',
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(ImportSession $session): array
    {
        $batches = $session->datasets()->orderBy('import_batch_number')->get();
        $events = $session->events()->latest('id')->limit(40)->get()->reverse()->values();
        $eventTypes = $events->pluck('event_type');

        $progress = $this->progressFor($session);

        return [
            'status' => $session->status,
            'status_label' => __('app.import_session_status_'.$session->status),
            'phase' => $progress['phase'],
            'phase_label' => __('app.import_session_phase_label_'.$progress['phase']),
            'message' => $progress['message'],
            'progress_percent' => $progress['percent'],
            'progress_indeterminate' => $progress['indeterminate'],
            'eta' => $this->eta($session, $progress),
            'timeline' => $this->timeline($session, $eventTypes),
            'batches' => $batches->map(fn (Dataset $batch) => $this->batchPayload($batch))->all(),
            'events' => $events->map(fn (ImportSessionEvent $event) => [
                'type' => $event->event_type,
                'message' => $this->eventMessage($event),
                'created_at' => optional($event->created_at)->toIso8601String(),
            ])->all(),
        ];
    }

    /**
     * @return array{phase: string, message: string, percent: ?int, indeterminate: bool}
     */
    private function progressFor(ImportSession $session): array
    {
        $importing = fn () => $this->importFraction($session);

        return match ($session->status) {
            ImportSession::STATUS_UPLOADED => [
                'phase' => 'queue',
                'message' => __('app.import_session_phase_queued'),
                'percent' => null,
                'indeterminate' => true,
            ],
            ImportSession::STATUS_PREVIEWING => [
                'phase' => 'previewing',
                'message' => __('app.import_session_phase_previewing'),
                'percent' => null,
                'indeterminate' => true,
            ],
            ImportSession::STATUS_READY => [
                'phase' => 'prepare_batches',
                'message' => __('app.import_session_message_ready', ['count' => (int) $session->valid_contracts_count]),
                'percent' => 0,
                'indeterminate' => false,
            ],
            ImportSession::STATUS_IMPORTING, ImportSession::STATUS_PAUSED => [
                'phase' => 'import_batches',
                'message' => __('app.import_session_message_importing', [
                    'current' => max(1, (int) $session->batches_count + 1),
                ]),
                'percent' => $importing(),
                'indeterminate' => false,
            ],
            ImportSession::STATUS_COMPLETED => [
                'phase' => 'done',
                'message' => __('app.import_session_message_completed'),
                'percent' => 100,
                'indeterminate' => false,
            ],
            ImportSession::STATUS_FAILED => [
                'phase' => 'failed',
                'message' => $session->failure_message ?: __('app.import_session_preview_failed'),
                'percent' => $importing(),
                'indeterminate' => false,
            ],
            ImportSession::STATUS_CANCELLED => [
                'phase' => 'cancelled',
                'message' => __('app.import_session_message_cancelled'),
                'percent' => $importing(),
                'indeterminate' => false,
            ],
            default => [
                'phase' => 'queue',
                'message' => '',
                'percent' => null,
                'indeterminate' => true,
            ],
        };
    }

    /**
     * imported_count / valid_contracts_count as a whole percent, clamped to
     * 0-100 and guarded against a zero/null denominator. Used for the
     * importing/paused live percentage and as the frozen "last known
     * progress" for failed/cancelled sessions that had already started
     * importing.
     */
    private function importFraction(ImportSession $session): int
    {
        $valid = max(0, (int) $session->valid_contracts_count);
        $imported = max(0, (int) $session->imported_count);

        if ($valid <= 0) {
            return 0;
        }

        return (int) max(0, min(100, round($imported / $valid * 100)));
    }

    /**
     * @return array{available: bool, label: string, seconds: ?int}
     */
    private function eta(ImportSession $session, array $progress): array
    {
        if ($session->status !== ImportSession::STATUS_IMPORTING || $progress['percent'] === null) {
            return ['available' => false, 'label' => __('app.import_session_eta_not_applicable'), 'seconds' => null];
        }

        $imported = (int) $session->imported_count;
        $pending = (int) $session->pending_count;
        $startedAt = $session->started_at;

        if ($imported <= 0 || $pending <= 0 || $startedAt === null) {
            return ['available' => false, 'label' => __('app.import_session_eta_calculating'), 'seconds' => null];
        }

        $elapsedSeconds = max(1, $startedAt->diffInSeconds(now()));
        $rate = $imported / $elapsedSeconds; // contracts per second

        if ($rate <= 0) {
            return ['available' => false, 'label' => __('app.import_session_eta_unavailable'), 'seconds' => null];
        }

        $remainingSeconds = (int) round($pending / $rate);

        return [
            'available' => true,
            'label' => __('app.import_session_eta_minutes', ['minutes' => max(1, (int) ceil($remainingSeconds / 60))]),
            'seconds' => $remainingSeconds,
        ];
    }

    /**
     * @param  Collection<int, string>  $eventTypes
     * @return list<array{step: string, label: string, state: string}>
     */
    private function timeline(ImportSession $session, Collection $eventTypes): array
    {
        $has = fn (string $type) => $eventTypes->contains($type);
        $status = $session->status;

        $states = [];

        // 1. upload — the session existing at all proves this happened.
        $states['upload'] = 'completed';

        // 2. queue — completed once a worker actually picked the preview
        // job up (preview_started event), regardless of current status. A
        // session that has already reached status=completed must show this
        // step as completed too, even if the individual event row is
        // missing (e.g. older data, or a status set directly without going
        // through every event) — a completed session unambiguously passed
        // through this phase.
        $states['queue'] = ($has(ImportSessionEvent::TYPE_PREVIEW_STARTED) || $status === ImportSession::STATUS_COMPLETED)
            ? 'completed'
            : ($status === ImportSession::STATUS_UPLOADED ? 'current' : 'pending');

        // 3. inspect_zip
        $states['inspect_zip'] = match (true) {
            $has(ImportSessionEvent::TYPE_ZIP_INSPECTED) => 'completed',
            $status === ImportSession::STATUS_COMPLETED => 'completed',
            $status === ImportSession::STATUS_PREVIEWING => 'current',
            $status === ImportSession::STATUS_FAILED && $has(ImportSessionEvent::TYPE_PREVIEW_STARTED) => 'failed',
            default => 'pending',
        };

        // 4. classify_contracts
        $states['classify_contracts'] = match (true) {
            $has(ImportSessionEvent::TYPE_CONTRACTS_CLASSIFIED) => 'completed',
            $status === ImportSession::STATUS_COMPLETED => 'completed',
            $status === ImportSession::STATUS_PREVIEWING && $has(ImportSessionEvent::TYPE_ZIP_INSPECTED) => 'current',
            $status === ImportSession::STATUS_FAILED && $has(ImportSessionEvent::TYPE_ZIP_INSPECTED) && ! $has(ImportSessionEvent::TYPE_CONTRACTS_CLASSIFIED) => 'failed',
            default => 'pending',
        };

        // 5. prepare_batches — completes at the same real moment preview
        // finishes (pending_count/valid_contracts_count become real
        // together with status=ready); there is no separate observable
        // gap between "classified" and "batches ready" in the real code.
        $states['prepare_batches'] = match (true) {
            in_array($status, [ImportSession::STATUS_READY, ImportSession::STATUS_IMPORTING, ImportSession::STATUS_PAUSED, ImportSession::STATUS_COMPLETED], true) => 'completed',
            $status === ImportSession::STATUS_FAILED && $has(ImportSessionEvent::TYPE_PREVIEW_READY) => 'completed',
            default => 'pending',
        };

        // 6. import_batches
        $states['import_batches'] = match (true) {
            $status === ImportSession::STATUS_COMPLETED => 'completed',
            in_array($status, [ImportSession::STATUS_IMPORTING, ImportSession::STATUS_PAUSED], true) => 'current',
            $status === ImportSession::STATUS_FAILED && $has(ImportSessionEvent::TYPE_BATCH_STARTED) => 'failed',
            default => 'pending',
        };

        // 7. verification_reports — a side effect of each batch completing
        // (see DatasetBatchPopulator::buildReports()), not an independently
        // observable phase; reported completed at the same instant the
        // whole session completes.
        $states['verification_reports'] = $status === ImportSession::STATUS_COMPLETED ? 'completed' : 'pending';

        // 8. done
        $states['done'] = $status === ImportSession::STATUS_COMPLETED ? 'completed' : 'pending';

        return array_map(
            fn (string $step) => [
                'step' => $step,
                'label' => __('app.import_session_timeline_'.$step),
                'state' => $states[$step],
            ],
            self::TIMELINE_STEPS
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function batchPayload(Dataset $batch): array
    {
        $target = max(0, (int) $batch->target_count);
        $imported = max(0, (int) $batch->contracts_count);
        $isRunning = $batch->status === Dataset::STATUS_COLLECTING;

        return [
            'id' => $batch->id,
            'batch_number' => $batch->import_batch_number,
            'name' => $batch->name,
            'target_count' => $target,
            'imported_count' => $imported,
            'status' => $batch->status,
            'status_label' => __('app.status_'.$batch->status),
            // See class docblock: a running batch has no real intra-batch
            // fraction available (atomic job, no incremental commits), so
            // it is reported indeterminate rather than a fabricated 0%/N%.
            'progress_percent' => $isRunning ? null : ($target > 0 ? (int) min(100, round($imported / $target * 100)) : 100),
            'progress_indeterminate' => $isRunning,
            'started_at' => optional($batch->started_at)->toIso8601String(),
            'completed_at' => optional($batch->completed_at)->toIso8601String(),
            'show_url' => route('collect.show', $batch),
        ];
    }

    private function eventMessage(ImportSessionEvent $event): string
    {
        $context = $event->context ?? [];

        return match ($event->message_key) {
            'app.import_session_event_zip_inspected' => __('app.import_session_event_zip_inspected', ['count' => $context['total_entries'] ?? 0]),
            'app.import_session_event_contracts_classified' => __('app.import_session_event_contracts_classified', ['count' => $context['valid_contracts_count'] ?? 0]),
            'app.import_session_event_preview_ready' => __('app.import_session_event_preview_ready', ['count' => $context['valid_contracts_count'] ?? 0]),
            'app.import_session_event_batch_started' => __('app.import_session_event_batch_started', ['number' => $context['batch_number'] ?? '?']),
            'app.import_session_event_batch_completed' => __('app.import_session_event_batch_completed', [
                'number' => $context['batch_number'] ?? '?',
                'count' => $context['imported_count'] ?? 0,
            ]),
            'app.import_session_event_batch_failed' => __('app.import_session_event_batch_failed', ['number' => $context['batch_number'] ?? '?']),
            'app.import_session_event_session_completed' => __('app.import_session_event_session_completed', ['count' => $context['imported_count'] ?? 0]),
            default => __($event->message_key),
        };
    }
}
