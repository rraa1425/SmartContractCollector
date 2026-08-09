<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per successful merged-export download — see the migration's
 * docblock for why this is a separate table from App\Models\DatasetExport.
 * Written only by App\Services\MergedExportService::recordExport(), only
 * after a download actually succeeds.
 */
class MergedExport extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'exported_by',
        'format',
        'dataset_ids',
        'datasets_count',
        'deduplication_policy',
        'contracts_before_deduplication',
        'contracts_exported',
        'duplicates_removed',
        'conflicts_count',
        'exported_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'exported_by' => 'integer',
            'dataset_ids' => 'array',
            'datasets_count' => 'integer',
            'contracts_before_deduplication' => 'integer',
            'contracts_exported' => 'integer',
            'duplicates_removed' => 'integer',
            'conflicts_count' => 'integer',
            'exported_at' => 'datetime',
        ];
    }

    public function exportedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }
}
