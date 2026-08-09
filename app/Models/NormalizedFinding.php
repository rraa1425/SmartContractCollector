<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class NormalizedFinding extends Model
{
    public const STATUS_MAPPED = 'mapped';

    public const STATUS_UNMAPPED = 'unmapped';

    public const STATUS_IGNORED = 'ignored';

    public const STATUS_NEEDS_REVIEW = 'needs_review';

    public const SEVERITY_INFORMATIONAL = 'informational';

    public const SEVERITY_LOW = 'low';

    public const SEVERITY_MEDIUM = 'medium';

    public const SEVERITY_HIGH = 'high';

    public const SEVERITY_CRITICAL = 'critical';

    public const SEVERITY_UNKNOWN = 'unknown';

    /**
     * @var list<string>
     */
    public const SEVERITIES = [
        self::SEVERITY_INFORMATIONAL, self::SEVERITY_LOW, self::SEVERITY_MEDIUM,
        self::SEVERITY_HIGH, self::SEVERITY_CRITICAL, self::SEVERITY_UNKNOWN,
    ];

    protected $fillable = [
        'tool_finding_raw_id',
        'analysis_run_id',
        'contract_id',
        'analysis_tool_id',
        'taxonomy',
        'category_code',
        'category_name',
        'severity',
        'confidence',
        'file_path',
        'line_start',
        'line_end',
        'function_name',
        'message',
        'normalized_fingerprint',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'line_start' => 'integer',
            'line_end' => 'integer',
        ];
    }

    public function rawFinding(): BelongsTo
    {
        return $this->belongsTo(ToolFindingRaw::class, 'tool_finding_raw_id');
    }

    public function run(): BelongsTo
    {
        return $this->belongsTo(AnalysisRun::class, 'analysis_run_id');
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function tool(): BelongsTo
    {
        return $this->belongsTo(AnalysisTool::class, 'analysis_tool_id');
    }
}
