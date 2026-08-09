<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

class AgreementRecord extends Model
{
    public const TIER_UNANIMOUS_POSITIVE = 'unanimous_positive';

    public const TIER_UNANIMOUS_NEGATIVE = 'unanimous_negative';

    public const TIER_PARTIAL_AGREEMENT = 'partial_agreement';

    public const TIER_INTER_GROUP_CONFLICT = 'inter_group_conflict';

    public const TIER_INSUFFICIENT_EVIDENCE = 'insufficient_evidence';

    /**
     * Tiers that require manual review — see
     * App\Services\Analysis\AgreementRecordService::conflictTiers().
     *
     * @var list<string>
     */
    public const CONFLICT_TIERS = [self::TIER_PARTIAL_AGREEMENT, self::TIER_INTER_GROUP_CONFLICT];

    public const STATUS_PENDING = 'pending';

    public const STATUS_LABELED = 'labeled';

    protected $fillable = [
        'dataset_id',
        'contract_id',
        'taxonomy',
        'category_code',
        'tools_expected',
        'tools_succeeded',
        'tools_positive',
        'tools_negative',
        'group_a_positive',
        'group_b_positive',
        'agreement_tier',
        'status',
        'confidence_score',
        'evidence',
    ];

    protected function casts(): array
    {
        return [
            'tools_expected' => 'integer',
            'tools_succeeded' => 'integer',
            'tools_positive' => 'integer',
            'tools_negative' => 'integer',
            'group_a_positive' => 'integer',
            'group_b_positive' => 'integer',
            'confidence_score' => 'float',
            'evidence' => 'array',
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

    public function conflictQueueItem(): HasOne
    {
        return $this->hasOne(ConflictQueueItem::class);
    }
}
