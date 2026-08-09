<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class TaxonomyMapping extends Model
{
    protected $fillable = [
        'analysis_tool_id',
        'raw_category',
        'taxonomy',
        'category_code',
        'category_name',
        'default_severity',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
        ];
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(AnalysisTool::class, 'analysis_tool_id');
    }
}
