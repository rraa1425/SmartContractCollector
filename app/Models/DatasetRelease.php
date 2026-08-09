<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One published, versioned, checksummed snapshot of a Dataset — see
 * App\Services\DatasetReleaseService for how the row and its package ZIP
 * are built.
 */
class DatasetRelease extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_BUILDING = 'building';

    public const STATUS_RELEASED = 'released';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'dataset_id',
        'version',
        'schema_version',
        'fingerprint_sha256',
        'status',
        'release_notes',
        'contracts_count',
        'package_path',
        'package_sha256',
        'released_by',
        'released_at',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'contracts_count' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function releasedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
