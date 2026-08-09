<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One immutable review decision against a App\Models\ConflictQueueItem —
 * see App\Services\Analysis\AdjudicationService, the only place a row here
 * is ever written. A row is never updated after creation; "reopening" a
 * final decision inserts a new row and flips the previous one's is_final
 * to false, so this table itself is the required audit trail.
 */
class Adjudication extends Model
{
    public const DECISION_POSITIVE = 'positive';

    public const DECISION_NEGATIVE = 'negative';

    public const DECISION_INCONCLUSIVE = 'inconclusive';

    public const DECISION_DEFER = 'defer';

    /**
     * @var list<string>
     */
    public const DECISIONS = [
        self::DECISION_POSITIVE, self::DECISION_NEGATIVE, self::DECISION_INCONCLUSIVE, self::DECISION_DEFER,
    ];

    protected $fillable = [
        'conflict_queue_item_id',
        'reviewer_id',
        'decision',
        'taxonomy',
        'category_code',
        'final_severity',
        'rationale',
        'evidence',
        'is_final',
    ];

    protected function casts(): array
    {
        return [
            'evidence' => 'array',
            'is_final' => 'boolean',
        ];
    }

    public function conflictQueueItem(): BelongsTo
    {
        return $this->belongsTo(ConflictQueueItem::class);
    }

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewer_id');
    }
}
