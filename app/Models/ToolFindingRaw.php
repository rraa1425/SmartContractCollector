<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One unparsed finding exactly as a tool reported it. Immutable evidence —
 * see App\Models\NormalizedFinding (Phase 2 batch 4) for the mapped/
 * unified version derived from this row.
 */
class ToolFindingRaw extends Model
{
    /**
     * Laravel's naive pluralization would guess "tool_finding_raws" —
     * the real migration name ("tool_findings_raw", pluralizing only
     * "finding") does not match, so the table must be named explicitly.
     */
    protected $table = 'tool_findings_raw';

    protected $fillable = [
        'analysis_contract_run_id',
        'analysis_tool_id',
        'contract_id',
        'benchmark_contract_id',
        'raw_finding_key',
        'raw_category',
        'raw_severity',
        'raw_message',
        'raw_location',
        'raw_confidence',
        'raw_payload',
    ];

    protected function casts(): array
    {
        return [
            'raw_location' => 'array',
            'raw_payload' => 'array',
        ];
    }

    public function contractRun(): BelongsTo
    {
        return $this->belongsTo(AnalysisContractRun::class, 'analysis_contract_run_id');
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(AnalysisTool::class, 'analysis_tool_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function benchmarkContract(): BelongsTo
    {
        return $this->belongsTo(BenchmarkContract::class);
    }
}
