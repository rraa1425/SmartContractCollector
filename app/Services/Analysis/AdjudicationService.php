<?php

namespace App\Services\Analysis;

use App\Exceptions\Analysis\AdjudicationException;
use App\Models\Adjudication;
use App\Models\AgreementRecord;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * The manual half of Phase 2 batch 6's workflow (see
 * App\Services\Analysis\ConsensusLabelService for the automatic half).
 * Every decision is an INSERT, never an UPDATE — App\Models\Adjudication is
 * itself the audit log required by section 6.3. A decision is only a
 * "reopening" (requiring App\Models\User::canManageAdjudicationWorkflow(),
 * i.e. a supervisor — section 6.2 rule 7) when the backing
 * App\Models\AgreementRecord is already status=labeled from a previous
 * finalize() call; the resulting label's source is then forced to
 * supervisor_decision regardless of what the caller requested, so an
 * override is always visibly distinct in the trail.
 */
class AdjudicationService
{
    public function assign(ConflictQueueItem $item, User $assignee): ConflictQueueItem
    {
        $item->forceFill([
            'assigned_to' => $assignee->id,
            'status' => in_array($item->status, [ConflictQueueItem::STATUS_RESOLVED, ConflictQueueItem::STATUS_DEFERRED], true)
                ? $item->status
                : ConflictQueueItem::STATUS_ASSIGNED,
        ])->save();

        return $item;
    }

    /**
     * @param  string  $decision  one of App\Models\Adjudication::DECISIONS
     * @param  string  $confidenceTier  one of App\Models\ConsensusLabel::TIERS — ignored for decision=defer
     * @param  string  $source  one of App\Models\ConsensusLabel::SOURCES — ignored for decision=defer; forced to supervisor_decision on a reopening
     */
    public function finalize(
        ConflictQueueItem $item,
        User $reviewer,
        string $decision,
        string $rationale,
        ?string $finalSeverity = null,
        string $confidenceTier = ConsensusLabel::TIER_MEDIUM,
        string $source = ConsensusLabel::SOURCE_MANUAL_ADJUDICATION,
    ): Adjudication {
        if (! in_array($decision, Adjudication::DECISIONS, true)) {
            throw new AdjudicationException(__('app.adjudication_error_invalid_decision'));
        }

        if (trim($rationale) === '') {
            throw new AdjudicationException(__('app.adjudication_error_rationale_required'));
        }

        $agreementRecord = $item->agreementRecord;
        $isReopening = $agreementRecord->status === AgreementRecord::STATUS_LABELED;

        if ($isReopening && ! $reviewer->canManageAdjudicationWorkflow()) {
            throw new AdjudicationException(__('app.adjudication_error_reopen_requires_supervisor'));
        }

        return DB::transaction(function () use ($item, $reviewer, $decision, $rationale, $finalSeverity, $confidenceTier, $source, $agreementRecord, $isReopening) {
            Adjudication::query()
                ->where('conflict_queue_item_id', $item->id)
                ->where('is_final', true)
                ->update(['is_final' => false]);

            $adjudication = Adjudication::create([
                'conflict_queue_item_id' => $item->id,
                'reviewer_id' => $reviewer->id,
                'decision' => $decision,
                'taxonomy' => $agreementRecord->taxonomy,
                'category_code' => $agreementRecord->category_code,
                'final_severity' => $finalSeverity,
                'rationale' => $rationale,
                'evidence' => $agreementRecord->evidence,
                'is_final' => true,
            ]);

            if ($decision === Adjudication::DECISION_DEFER) {
                $item->forceFill(['status' => ConflictQueueItem::STATUS_DEFERRED])->save();

                return $adjudication;
            }

            $item->forceFill(['status' => ConflictQueueItem::STATUS_RESOLVED])->save();

            $label = match ($decision) {
                Adjudication::DECISION_POSITIVE => ConsensusLabel::LABEL_POSITIVE,
                Adjudication::DECISION_NEGATIVE => ConsensusLabel::LABEL_NEGATIVE,
                default => ConsensusLabel::LABEL_UNCERTAIN,
            };

            ConsensusLabel::updateOrCreate(
                [
                    'dataset_id' => $agreementRecord->dataset_id,
                    'contract_id' => $agreementRecord->contract_id,
                    'taxonomy' => $agreementRecord->taxonomy,
                    'category_code' => $agreementRecord->category_code,
                ],
                [
                    'label' => $label,
                    'severity' => $finalSeverity,
                    'confidence_tier' => $confidenceTier,
                    'source' => $isReopening ? ConsensusLabel::SOURCE_SUPERVISOR_DECISION : $source,
                    'rationale' => $rationale,
                    'adjudicated_by' => $reviewer->id,
                    'finalized_at' => now(),
                ]
            );

            $agreementRecord->forceFill(['status' => AgreementRecord::STATUS_LABELED])->save();

            return $adjudication;
        });
    }
}
