<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class BenchmarkContract extends Model
{
    protected $fillable = [
        'benchmark_dataset_id',
        'external_id',
        'address',
        'contract_name',
        'source_path',
        'compiler_version',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'metadata' => 'array',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(BenchmarkDataset::class, 'benchmark_dataset_id');
    }

    public function labels(): HasMany
    {
        return $this->hasMany(BenchmarkLabel::class);
    }
}
