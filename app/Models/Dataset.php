<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Dataset extends Model
{
    /**
     * The full Dataset lifecycle. A dataset always starts as a draft (never
     * runs anything), moves to queued when the user explicitly starts it,
     * to collecting once RunCollectorJob actually begins, and finally to
     * completed/failed/cancelled.
     */
    public const STATUS_DRAFT = 'draft';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_COLLECTING = 'collecting';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_FAILED = 'failed';

    public const STATUS_CANCELLED = 'cancelled';

    /**
     * Statuses considered "an active run" — at most one dataset may be in
     * one of these states at any given time.
     *
     * @var list<string>
     */
    public const ACTIVE_STATUSES = [self::STATUS_QUEUED, self::STATUS_COLLECTING];

    /**
     * Statuses from which a (re)start is allowed.
     *
     * @var list<string>
     */
    public const RESTARTABLE_STATUSES = [self::STATUS_DRAFT, self::STATUS_FAILED, self::STATUS_CANCELLED];

    /**
     * The only network currently supported by collector/collect_etherscan.py
     * (it hardcodes "Ethereum Mainnet", chainid=1). Every start-point lookup
     * in App\Services\CollectorStartPointService is already scoped by the
     * `network` column rather than assuming this value, so a second network
     * can be added later without changing this schema again.
     */
    public const NETWORK_ETHEREUM_MAINNET = 'ethereum-mainnet';

    /**
     * The three ways a new dataset's block-scan starting point can be
     * chosen — see App\Services\CollectorStartPointService. `continue` is
     * the default (never "start from the latest block").
     */
    public const START_MODE_CONTINUE = 'continue';

    public const START_MODE_RESTART = 'restart';

    public const START_MODE_CUSTOM = 'custom';

    /**
     * @var list<string>
     */
    public const START_MODES = [self::START_MODE_CONTINUE, self::START_MODE_RESTART, self::START_MODE_CUSTOM];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'name',
        'network',
        'status',
        'import_session_id',
        'import_batch_number',
        'target_count',
        'start_mode',
        'requested_start_block',
        'resolved_start_block',
        'contracts_count',
        'accepted_count',
        'rejected_count',
        'duplicate_count',
        'quality_status',
        'verification_status',
        'current_block',
        'blocks_scanned',
        'started_at',
        'completed_at',
        'failed_at',
        'failure_message',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'import_batch_number' => 'integer',
            'target_count' => 'integer',
            'requested_start_block' => 'integer',
            'resolved_start_block' => 'integer',
            'contracts_count' => 'integer',
            'accepted_count' => 'integer',
            'rejected_count' => 'integer',
            'duplicate_count' => 'integer',
            'current_block' => 'integer',
            'blocks_scanned' => 'integer',
            'started_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    /**
     * The individual contracts collected as part of this dataset.
     */
    public function contracts(): HasMany
    {
        return $this->hasMany(Contract::class);
    }

    /**
     * Published, versioned snapshots of this dataset — see
     * App\Services\DatasetReleaseService / App\Models\DatasetRelease.
     */
    public function releases(): HasMany
    {
        return $this->hasMany(DatasetRelease::class);
    }

    /**
     * Phase 2 security-analysis runs against this dataset's contracts —
     * see App\Models\AnalysisRun / App\Services\Analysis\AnalysisRunService.
     */
    public function analysisRuns(): HasMany
    {
        return $this->hasMany(AnalysisRun::class);
    }

    /**
     * Phase 2 batch 7 — published, versioned analysis release packages
     * (findings + labels + reports) — see App\Services\Analysis\
     * AnalysisReleaseService / App\Models\AnalysisRelease. Deliberately a
     * separate relation/table from releases() above.
     */
    public function analysisReleases(): HasMany
    {
        return $this->hasMany(AnalysisRelease::class);
    }

    /**
     * The ImportSession (ZIP dataset import) this dataset was produced from
     * as one batch — null for a dataset that was actually collected live
     * (or imported before this feature existed).
     */
    public function importSession(): BelongsTo
    {
        return $this->belongsTo(ImportSession::class);
    }

    /**
     * A dataset only counts as a genuinely active *live collection* run
     * when:
     *   - it does not belong to an ImportSession (an import batch reuses
     *     the "collecting" status purely as "gathering data for this
     *     dataset" while it runs — see App\Services\Imports\
     *     ImportSessionBatchService — and must never block, or be blocked
     *     by, the single-live-Python-process guard in
     *     CollectorController::start(); the two are entirely unrelated
     *     resources), and
     *   - status is "queued" (a real run that has not started collecting
     *     yet), or
     *   - status is "collecting" AND started_at is not null.
     *
     * RunCollectorJob::handle() always sets status=collecting and
     * started_at=now() together, in the same update() call — there is no
     * code path that sets one without the other. So a row with
     * status=collecting and started_at=null is structurally impossible to
     * produce from a real run; it can only be a leftover/orphaned row (for
     * example, the dataset was moved to "collecting" once but the queue
     * worker never actually processed it). This scope treats such rows as
     * inactive so they stop blocking new collections, without changing the
     * row itself in any way.
     */
    public function scopeGenuinelyActive(Builder $query): Builder
    {
        return $query->whereNull('import_session_id')->where(function (Builder $outer) {
            $outer->where('status', self::STATUS_QUEUED)
                ->orWhere(function (Builder $inner) {
                    $inner->where('status', self::STATUS_COLLECTING)
                        ->whereNotNull('started_at');
                });
        });
    }
}
