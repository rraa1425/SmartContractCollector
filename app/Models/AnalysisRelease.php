<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One published, versioned, checksummed Phase 2 analysis package — see
 * App\Services\Analysis\AnalysisReleaseService for how the row and its
 * package ZIP are built. Deliberately its own table (never a `release_type`
 * column mixed into App\Models\DatasetRelease) so a Phase 1 immutable
 * dataset package and a Phase 2 analysis package are never ambiguous.
 */
class AnalysisRelease extends Model
{
    public const STATUS_DRAFT = 'draft';

    public const STATUS_BUILDING = 'building';

    public const STATUS_RELEASED = 'released';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'dataset_id',
        'source_dataset_release_id',
        'version',
        'taxonomy_version',
        'status',
        'fingerprint_sha256',
        'package_path',
        'package_sha256',
        'contracts_count',
        'findings_count',
        'labels_count',
        'unresolved_conflicts_count',
        'released_by',
        'released_at',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'contracts_count' => 'integer',
            'findings_count' => 'integer',
            'labels_count' => 'integer',
            'unresolved_conflicts_count' => 'integer',
            'released_at' => 'datetime',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function sourceDatasetRelease(): BelongsTo
    {
        return $this->belongsTo(DatasetRelease::class, 'source_dataset_release_id');
    }

    public function releasedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'released_by');
    }
}
