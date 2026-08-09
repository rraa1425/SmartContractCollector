<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One ground-truth label on a benchmark contract — is_positive marks
 * whether category_code genuinely applies, independent of any tool finding.
 */
class BenchmarkLabel extends Model
{
    protected $fillable = [
        'benchmark_contract_id',
        'taxonomy',
        'category_code',
        'category_name',
        'severity',
        'location',
        'is_positive',
        'source_reference',
    ];

    protected function casts(): array
    {
        return [
            'location' => 'array',
            'is_positive' => 'boolean',
        ];
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(BenchmarkContract::class, 'benchmark_contract_id');
    }
}
