<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A locally-imported, pre-labeled benchmark dataset — see
 * App\Services\Analysis\BenchmarkImportService.
 */
class BenchmarkDataset extends Model
{
    public const TAXONOMY_SWC = 'swc';

    public const TAXONOMY_DASP = 'dasp';

    /**
     * @var list<string>
     */
    public const TAXONOMIES = [self::TAXONOMY_SWC, self::TAXONOMY_DASP];

    public const STATUS_READY = 'ready';

    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'key',
        'name',
        'source_name',
        'source_url',
        'taxonomy',
        'version',
        'license',
        'status',
        'contracts_count',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'contracts_count' => 'integer',
            'metadata' => 'array',
        ];
    }

    public function contracts(): HasMany
    {
        return $this->hasMany(BenchmarkContract::class);
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AnalysisRun::class, 'benchmark_dataset_id');
    }
}
