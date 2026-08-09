<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ToolValidationReport extends Model
{
    protected $fillable = [
        'analysis_run_id',
        'benchmark_dataset_id',
        'analysis_tool_id',
        'taxonomy',
        'metrics',
        'macro_precision',
        'macro_recall',
        'macro_f1',
        'micro_precision',
        'micro_recall',
        'micro_f1',
        'generated_at',
    ];

    protected function casts(): array
    {
        return [
            'metrics' => 'array',
            'macro_precision' => 'float',
            'macro_recall' => 'float',
            'macro_f1' => 'float',
            'micro_precision' => 'float',
            'micro_recall' => 'float',
            'micro_f1' => 'float',
            'generated_at' => 'datetime',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'analysis_run_id');
    }

    public function benchmarkDataset(): BelongsTo
    {
        return $this->belongsTo(BenchmarkDataset::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(AnalysisTool::class, 'analysis_tool_id');
    }
}
