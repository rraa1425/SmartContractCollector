<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A grouping of AnalysisRun rows created from one "عمليات التحليل"
 * central-page submission (see App\Http\Controllers\Admin\
 * AnalysisOperationsController::store()) — see the create_analysis_batches
 * migration's own docblock for why this table deliberately has no
 * status/progress column. Always dataset-scoped, same as AnalysisRun
 * itself (never a benchmark equivalent — grouping only exists for Phase 1
 * dataset audits started from this one page).
 */
class AnalysisBatch extends Model
{
    protected $fillable = [
        'dataset_id',
        'requested_by',
        'runs_total',
        'config_snapshot',
    ];

    protected function casts(): array
    {
        return [
            'runs_total' => 'integer',
            'config_snapshot' => 'array',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AnalysisRun::class, 'analysis_batch_id');
    }
}
