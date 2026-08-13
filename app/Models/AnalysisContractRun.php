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

    /**
     * The tool's own self-reported analysis/compilation failure (e.g.
     * Slither's JSON envelope `{"success": false, "error": "..."}` when the
     * contract itself could not be compiled) — distinct from
     * FAILURE_COMPILER_INCOMPATIBLE, which is this application's own
     * pre-check against a tool's configured supported_solc_min/max and never
     * even invokes the tool. See App\Services\Analysis\ToolRawOutputParser
     * ::parseSlitherOutput().
     */
    public const FAILURE_COMPILATION_FAILED = 'compilation_failed';

    /**
     * The tool's own self-reported error indicates no usable Solidity
     * compiler was found on this machine at all (distinct from a
     * compilation failure against a real compiler).
     */
    public const FAILURE_MISSING_COMPILER = 'missing_compiler';

    /**
     * The tool's raw stdout was truncated by App\Services\Analysis\
     * AnalysisCommandRunner's output-size ceiling before it could be parsed
     * as JSON — a distinct, more informative category than a generic
     * invalid_output.
     */
    public const FAILURE_OUTPUT_OVERFLOW = 'output_overflow';

    /**
     * An exception escaped App\Jobs\Analysis\AnalyzeContractWithToolJob's
     * own real-work section (after the pending->running transition it made
     * itself) — never a tool-reported failure. Written by that job's own
     * catch block and, as a backstop, by its failed() — always with the
     * original exception's message (bounded, never a trace) in
     * stderr_excerpt, since this table has no separate failure-message
     * column.
     */
    public const FAILURE_UNEXPECTED_ERROR = 'unexpected_error';

    protected $fillable = [
        'analysis_run_id',
        'contract_id',
        'source_fingerprint',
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
