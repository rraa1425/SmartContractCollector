<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A single "import a Dataset from ZIP" attempt — independent of `datasets`.
 * Preview classifies every candidate contract once (see
 * App\Models\ImportSessionContract) into this session; each batch import
 * afterwards produces its own new Dataset row (see Dataset::importSession()
 * / Dataset::$import_batch_number), so one session can end up owning
 * several datasets.
 */
class ImportSession extends Model
{
    public const STATUS_UPLOADED = 'uploaded';

    public const STATUS_PREVIEWING = 'previewing';

    public const STATUS_READY = 'ready';

    public const STATUS_IMPORTING = 'importing';

    public const STATUS_PAUSED = 'paused';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses in which the session's staging files must never be deleted
     * and the session itself must never be hard-deleted.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [self::STATUS_UPLOADED, self::STATUS_PREVIEWING, self::STATUS_IMPORTING];

    /**
     * Statuses from which a batch import may be started/retried.
     *
     * @var list<string>
     */
    public const BATCH_STARTABLE_STATUSES = [self::STATUS_READY, self::STATUS_PAUSED, self::STATUS_FAILED];

    protected $fillable = [
        'name',
        'original_filename',
        'zip_sha256',
        'stored_zip_path',
        'preview_dispatched_at',
        'preview_started_at',
        'status',
        'total_entries',
        'candidate_contracts_count',
        'valid_contracts_count',
        'duplicate_count',
        'rejected_count',
        'pending_count',
        'imported_count',
        'batches_count',
        'last_processed_index',
        'started_at',
        'completed_at',
        'failed_at',
        'failure_message',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'total_entries' => 'integer',
            'candidate_contracts_count' => 'integer',
            'valid_contracts_count' => 'integer',
            'duplicate_count' => 'integer',
            'rejected_count' => 'integer',
            'pending_count' => 'integer',
            'imported_count' => 'integer',
            'batches_count' => 'integer',
            'last_processed_index' => 'integer',
            'preview_dispatched_at' => 'datetime',
            'preview_started_at' => 'datetime',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(ImportSessionContract::class);
    }

    public function datasets(): HasMany
    {
        return $this->hasMany(Dataset::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function events(): HasMany
    {
        return $this->hasMany(ImportSessionEvent::class)->oldest('created_at');
    }
}
