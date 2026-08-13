<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One (Dataset, Tool) analysis execution — see App\Services\Analysis\
 * AnalysisRunService for the lifecycle this drives and App\Jobs\Analysis\*
 * for the queue jobs that actually run it.
 */
class AnalysisRun extends Model
{
    public const TYPE_BENCHMARK = 'benchmark';

    public const TYPE_FULL_AUDIT = 'full_audit';

    public const TYPE_RETRY_FAILED = 'retry_failed';

    /**
     * A run created from "تحليل العقد" on the verification report / contract
     * details page — always exactly one contract (contracts_total = 1),
     * always targets that contract's own Dataset (dataset_id set, never
     * benchmark_dataset_id). Reuses the exact same AnalysisRun/
     * AnalysisContractRun/AnalyzeContractWithToolJob/FinalizeAnalysisRunJob
     * pipeline as TYPE_FULL_AUDIT — only the contract-selection step differs
     * (see App\Services\Analysis\AnalysisRunService::createRun()'s
     * $onlyContract parameter).
     */
    public const TYPE_SINGLE_CONTRACT = 'single_contract';

    /**
     * @var list<string>
     */
    public const TYPES = [self::TYPE_BENCHMARK, self::TYPE_FULL_AUDIT, self::TYPE_RETRY_FAILED, self::TYPE_SINGLE_CONTRACT];

    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_COMPLETED_WITH_FAILURES = 'completed_with_failures';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses that count as "an active run" for the duplicate-active-run
     * guard in App\Services\Analysis\AnalysisRunService.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    protected $fillable = [
        'dataset_id',
        'analysis_batch_id',
        'benchmark_dataset_id',
        'analysis_tool_id',
        'tool_version',
        'run_type',
        'status',
        'requested_by',
        'started_at',
        'completed_at',
        'failed_at',
        'contracts_total',
        'contracts_processed',
        'contracts_succeeded',
        'contracts_failed',
        'findings_count',
        'config_snapshot',
        'failure_category',
        'failure_message',
    ];

    protected function casts(): array
    {
        return [
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'contracts_total' => 'integer',
            'contracts_processed' => 'integer',
            'contracts_succeeded' => 'integer',
            'contracts_failed' => 'integer',
            'findings_count' => 'integer',
            'config_snapshot' => 'array',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    /**
     * The "عمليات التحليل" batch this run was grouped under, if any — null
     * for every run created outside App\Http\Controllers\Admin\
     * AnalysisOperationsController::store() (see App\Models\AnalysisBatch's
     * own docblock).
     */
    public function batch(): BelongsTo
    {
        return $this->belongsTo(AnalysisBatch::class, 'analysis_batch_id');
    }

    public function benchmarkDataset(): BelongsTo
    {
        return $this->belongsTo(BenchmarkDataset::class);
    }

    /**
     * Whether this run targets a Phase 1 Dataset (full_audit/retry_failed)
     * rather than a benchmark — exactly one of dataset_id/
     * benchmark_dataset_id is ever set (enforced in
     * App\Services\Analysis\AnalysisRunService).
     */
    public function targetsPhaseOneDataset(): bool
    {
        return $this->dataset_id !== null;
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(AnalysisTool::class, 'analysis_tool_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by');
    }

    public function contractRuns(): HasMany
    {
        return $this->hasMany(AnalysisContractRun::class);
    }
}
