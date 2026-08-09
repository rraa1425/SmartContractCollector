<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One real-time milestone in an ImportSession's lifecycle (uploaded,
 * preview queued/started, ZIP inspected, contracts classified, preview
 * ready/failed, batch started/completed/failed, session completed/
 * cancelled) — written by the existing preview/batch code as each moment
 * actually happens (see the migration's docblock). Purely a read model for
 * the "سجل تقدم الجلسة" UI — never consulted by any import/batch decision.
 */
class ImportSessionEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_UPLOADED = 'uploaded';

    public const TYPE_PREVIEW_QUEUED = 'preview_queued';

    public const TYPE_PREVIEW_STARTED = 'preview_started';

    public const TYPE_ZIP_INSPECTED = 'zip_inspected';

    public const TYPE_CONTRACTS_CLASSIFIED = 'contracts_classified';

    public const TYPE_PREVIEW_READY = 'preview_ready';

    public const TYPE_PREVIEW_FAILED = 'preview_failed';

    public const TYPE_BATCH_STARTED = 'batch_started';

    public const TYPE_BATCH_COMPLETED = 'batch_completed';

    public const TYPE_BATCH_FAILED = 'batch_failed';

    public const TYPE_SESSION_COMPLETED = 'session_completed';

    public const TYPE_SESSION_CANCELLED = 'session_cancelled';

    protected $fillable = [
        'import_session_id',
        'event_type',
        'message_key',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'context' => 'array',
            'created_at' => 'datetime',
        ];
    }

    public function importSession(): BelongsTo
    {
        return $this->belongsTo(ImportSession::class);
    }

    /**
     * Write one event row. Never throws into the caller — a logging
     * failure must never abort or alter the real preview/batch operation
     * it is describing (same "logging is best-effort, never load-bearing"
     * principle already used by RunCollectorJob::syncProgress()).
     *
     * @param  array<string, mixed>|null  $context
     */
    public static function record(int $importSessionId, string $eventType, string $messageKey, ?array $context = null): void
    {
        try {
            self::create([
                'import_session_id' => $importSessionId,
                'event_type' => $eventType,
                'message_key' => $messageKey,
                'context' => $context,
            ]);
        } catch (\Throwable) {
            // Best-effort only — see docblock above.
        }
    }
}
