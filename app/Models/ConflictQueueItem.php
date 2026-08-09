<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class ConflictQueueItem extends Model
{
    public const STATUS_OPEN = 'open';

    public const STATUS_ASSIGNED = 'assigned';

    public const STATUS_IN_REVIEW = 'in_review';

    public const STATUS_RESOLVED = 'resolved';

    public const STATUS_DEFERRED = 'deferred';

    protected $fillable = [
        'agreement_record_id',
        'priority',
        'status',
        'assigned_to',
        'adjudication_required',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'priority' => 'integer',
            'adjudication_required' => 'boolean',
        ];
    }

    public function agreementRecord(): BelongsTo
    {
        return $this->belongsTo(AgreementRecord::class);
    }

    public function assignedTo(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_to');
    }

    public function adjudications(): HasMany
    {
        return $this->hasMany(Adjudication::class);
    }

    public function currentAdjudication(): ?Adjudication
    {
        return $this->adjudications()->where('is_final', true)->latest('id')->first();
    }
}
