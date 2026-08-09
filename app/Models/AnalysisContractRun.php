<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One tool's execution against one contract, within one AnalysisRun — the
 * unit of work App\Jobs\Analysis\AnalyzeContractWithToolJob processes.
 */
class AnalysisContractRun extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_RUNNING = 'running';

    public const STATUS_SUCCEEDED = 'succeeded';

    public const STATUS_FAILED = 'failed';

    public const STATUS_SKIPPED = 'skipped';

    public const STATUS_CANCELLED = 'cancelled';

    public const FAILURE_TIMEOUT = 'timeout';

    public const FAILURE_COMPILER_INCOMPATIBLE = 'compiler_incompatible';

    public const FAILURE_INVALID_OUTPUT = 'invalid_output';

    public const FAILURE_TOOL_ERROR = 'tool_error';

    public const FAILURE_MISSING_SOURCE = 'missing_source';

    protected $fillable = [
        'analysis_run_id',
        'contract_id',
        'benchmark_contract_id',
        'status',
        'started_at',
        'completed_at',
        'exit_code',
        'duration_ms',
        'raw_output_path',
        'stderr_excerpt',
        'failure_category',
        'findings_count',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'exit_code' => 'integer',
            'duration_ms' => 'integer',
            'findings_count' => 'integer',
        ];
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'analysis_run_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function benchmarkContract(): BelongsTo
    {
        return $this->belongsTo(BenchmarkContract::class);
    }

    public function rawFindings(): HasMany
    {
        return $this->hasMany(ToolFindingRaw::class);
    }
}
