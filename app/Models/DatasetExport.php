<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per successful CSV/JSON/ZIP download from /export — written only
 * by App\Services\ExportService::recordExport(), and only after a download
 * actually succeeds (never on a blocked/forbidden attempt). No updated_at:
 * an export record is never modified after it's written.
 */
class DatasetExport extends Model
{
    public $timestamps = false;

    /**
     * @var list<string>
     */
    protected $fillable = [
        'dataset_id',
        'format',
        'exported_by',
        'exported_at',
    ];

    /**
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dataset_id' => 'integer',
            'exported_by' => 'integer',
            'exported_at' => 'datetime',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function exportedByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'exported_by');
    }
}
