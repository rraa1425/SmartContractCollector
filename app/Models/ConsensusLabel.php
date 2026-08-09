<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ConsensusLabel extends Model
{
    public const LABEL_POSITIVE = 'positive';

    public const LABEL_NEGATIVE = 'negative';

    public const LABEL_UNCERTAIN = 'uncertain';

    public const TIER_HIGH = 'high';

    public const TIER_MEDIUM = 'medium';

    public const TIER_LOW = 'low';

    /**
     * @var list<string>
     */
    public const TIERS = [self::TIER_HIGH, self::TIER_MEDIUM, self::TIER_LOW];

    /**
     * source=unanimous_tools is the only value ever written automatically
     * (App\Services\Analysis\ConsensusLabelService); manual_adjudication
     * and supervisor_decision come from App\Services\Analysis\
     * AdjudicationService (the latter exclusively for a documented
     * reopening/override — see section 6.2 rule 7). weighted_agreement is
     * a selectable-but-never-inferred source: a reviewer may explicitly
     * choose it when their decision is grounded in the tool-reliability-
     * weighted confidence_score rather than a strict vote count, but the
     * pipeline itself never assigns it automatically (that would fabricate
     * a judgment call the system is not actually making).
     */
    public const SOURCE_UNANIMOUS_TOOLS = 'unanimous_tools';

    public const SOURCE_WEIGHTED_AGREEMENT = 'weighted_agreement';

    public const SOURCE_MANUAL_ADJUDICATION = 'manual_adjudication';

    public const SOURCE_SUPERVISOR_DECISION = 'supervisor_decision';

    /**
     * @var list<string>
     */
    public const SOURCES = [
        self::SOURCE_UNANIMOUS_TOOLS, self::SOURCE_WEIGHTED_AGREEMENT,
        self::SOURCE_MANUAL_ADJUDICATION, self::SOURCE_SUPERVISOR_DECISION,
    ];

    /**
     * Sources that mark a row as manually decided — never silently
     * overwritten by App\Services\Analysis\ConsensusLabelService's
     * dataset-wide automatic sync.
     *
     * @var list<string>
     */
    public const MANUAL_SOURCES = [self::SOURCE_MANUAL_ADJUDICATION, self::SOURCE_SUPERVISOR_DECISION];

    protected $fillable = [
        'dataset_id',
        'contract_id',
        'taxonomy',
        'category_code',
        'label',
        'severity',
        'confidence_tier',
        'source',
        'rationale',
        'adjudicated_by',
        'finalized_at',
    ];

    protected function casts(): array
    {
        return [
            'finalized_at' => 'datetime',
        ];
    }

    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }

    public function contract(): BelongsTo
    {
        return $this->belongsTo(Contract::class);
    }

    public function adjudicatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'adjudicated_by');
    }
}
