<?php

namespace Tests\Feature;

use App\Exceptions\Analysis\AdjudicationException;
use App\Models\Adjudication;
use App\Models\AgreementRecord;
use App\Models\ConflictQueueItem;
use App\Models\ConsensusLabel;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AdjudicationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 6: App\Services\Analysis\AdjudicationService and the
 * /conflict-queue routes it backs — reviewer permissions (admin always,
 * member only when granted, viewer never), mandatory rationale, and the
 * "immutable final decision" rule (a decision row is never mutated, only
 * superseded by a new row that requires a documented, supervisor-only
 * reopening).
 */
class AdjudicationTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_member_without_reviewer_permission_cannot_adjudicate(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true, 'is_reviewer' => false]);
        $item = $this->makeConflictItem();

        $response = $this->actingAs($member)->post(route('conflict-queue.adjudicate', $item), [
            'decision' => Adjudication::DECISION_POSITIVE, 'rationale' => 'Confirmed by manual review.',
        ]);

        $response->assertForbidden();
        $this->assertDatabaseCount('adjudications', 0);
    }

    public function test_a_member_with_reviewer_permission_can_adjudicate(): void
    {
        $reviewer = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true, 'is_reviewer' => true]);
        $item = $this->makeConflictItem();

        $response = $this->actingAs($reviewer)->post(route('conflict-queue.adjudicate', $item), [
            'decision' => Adjudication::DECISION_POSITIVE, 'rationale' => 'Confirmed by manual review.',
        ]);

        $response->assertRedirect(route('conflict-queue.index'));
        $this->assertDatabaseCount('adjudications', 1);
    }

    public function test_a_viewer_can_never_adjudicate_even_with_the_reviewer_flag_set(): void
    {
        // The is_reviewer flag is only ever exposed for role=member in the
        // UI, but User::canAdjudicate() must still refuse a viewer even if
        // the underlying column were somehow set.
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true, 'is_reviewer' => true]);
        $item = $this->makeConflictItem();

        $response = $this->actingAs($viewer)->post(route('conflict-queue.adjudicate', $item), [
            'decision' => Adjudication::DECISION_POSITIVE, 'rationale' => 'Confirmed by manual review.',
        ]);

        $response->assertForbidden();
    }

    public function test_admin_can_always_adjudicate(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();

        $response = $this->actingAs($admin)->post(route('conflict-queue.adjudicate', $item), [
            'decision' => Adjudication::DECISION_NEGATIVE, 'rationale' => 'No real exploit path found.',
        ]);

        $response->assertRedirect(route('conflict-queue.index'));
    }

    public function test_rationale_is_mandatory(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();

        $this->expectException(AdjudicationException::class);

        app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_POSITIVE, '   ');
    }

    public function test_a_positive_decision_finalizes_a_consensus_label_and_marks_the_agreement_record_labeled(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();

        app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_POSITIVE, 'Manually confirmed exploit.', 'high');

        $record = $item->agreementRecord->fresh();
        $this->assertSame(AgreementRecord::STATUS_LABELED, $record->status);

        $label = ConsensusLabel::where('contract_id', $record->contract_id)->where('category_code', $record->category_code)->firstOrFail();
        $this->assertSame(ConsensusLabel::LABEL_POSITIVE, $label->label);
        $this->assertSame(ConsensusLabel::SOURCE_MANUAL_ADJUDICATION, $label->source);
        $this->assertSame('high', $label->severity);
        $this->assertSame($admin->id, $label->adjudicated_by);

        $this->assertSame(ConflictQueueItem::STATUS_RESOLVED, $item->fresh()->status);
    }

    public function test_a_defer_decision_creates_no_consensus_label_and_marks_the_item_deferred(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();

        app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_DEFER, 'Need a second opinion.');

        $this->assertDatabaseCount('consensus_labels', 0);
        $this->assertSame(ConflictQueueItem::STATUS_DEFERRED, $item->fresh()->status);
        $this->assertSame(AgreementRecord::STATUS_PENDING, $item->agreementRecord->fresh()->status);
    }

    public function test_a_final_decision_is_never_mutated_only_superseded(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();

        $first = app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_NEGATIVE, 'Initial review: no exploit found.');
        $originalRationale = $first->rationale;
        $originalCreatedAt = $first->created_at->toIso8601String();

        // A second admin reopens with a different decision.
        $secondAdmin = $this->makeAdmin();
        app(AdjudicationService::class)->finalize($item, $secondAdmin, Adjudication::DECISION_POSITIVE, 'Reopened: exploit confirmed after deeper review.');

        $first->refresh();
        $this->assertSame($originalRationale, $first->rationale);
        $this->assertSame($originalCreatedAt, $first->created_at->toIso8601String());
        $this->assertFalse($first->is_final);

        $this->assertDatabaseCount('adjudications', 2);
        $current = $item->currentAdjudication();
        $this->assertSame(Adjudication::DECISION_POSITIVE, $current->decision);
        $this->assertTrue($current->is_final);
    }

    public function test_reopening_a_finalized_decision_requires_a_supervisor(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();
        app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_NEGATIVE, 'Initial review.');

        $reviewer = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true, 'is_reviewer' => true]);

        $this->expectException(AdjudicationException::class);

        app(AdjudicationService::class)->finalize($item, $reviewer, Adjudication::DECISION_POSITIVE, 'Trying to reopen without permission.');
    }

    public function test_reopening_forces_the_consensus_label_source_to_supervisor_decision(): void
    {
        $admin = $this->makeAdmin();
        $item = $this->makeConflictItem();
        app(AdjudicationService::class)->finalize($item, $admin, Adjudication::DECISION_NEGATIVE, 'Initial review.');

        $secondAdmin = $this->makeAdmin();
        // Even though the caller requests manual_adjudication, a reopening
        // must always be tagged supervisor_decision.
        app(AdjudicationService::class)->finalize($item, $secondAdmin, Adjudication::DECISION_POSITIVE, 'Reopened after new evidence.', null, ConsensusLabel::TIER_MEDIUM, ConsensusLabel::SOURCE_MANUAL_ADJUDICATION);

        $record = $item->agreementRecord->fresh();
        $label = ConsensusLabel::where('contract_id', $record->contract_id)->where('category_code', $record->category_code)->firstOrFail();
        $this->assertSame(ConsensusLabel::SOURCE_SUPERVISOR_DECISION, $label->source);
    }

    public function test_only_a_workflow_manager_can_assign_a_reviewer(): void
    {
        $reviewer = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true, 'is_reviewer' => true]);
        $item = $this->makeConflictItem();

        $response = $this->actingAs($reviewer)->post(route('conflict-queue.assign', $item), ['assigned_to' => $reviewer->id]);

        $response->assertForbidden();
        $this->assertNull($item->fresh()->assigned_to);
    }

    public function test_an_admin_can_assign_a_reviewer(): void
    {
        $admin = $this->makeAdmin();
        $reviewer = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true, 'is_reviewer' => true]);
        $item = $this->makeConflictItem();

        $response = $this->actingAs($admin)->post(route('conflict-queue.assign', $item), ['assigned_to' => $reviewer->id]);

        $response->assertRedirect(route('conflict-queue.show', $item));
        $item->refresh();
        $this->assertSame($reviewer->id, $item->assigned_to);
        $this->assertSame(ConflictQueueItem::STATUS_ASSIGNED, $item->status);
    }

    public function test_a_guest_sees_the_conflict_queue_but_cannot_adjudicate(): void
    {
        $item = $this->makeConflictItem();

        $this->get(route('conflict-queue.index'))
            ->assertOk()
            ->assertSee('data-conflict-queue-summary', false)
            ->assertSee('data-conflict-queue-item', false)
            ->assertSee($item->reason)
            ->assertSee(__('app.conflict_queue_review_button'));
        $this->get(route('conflict-queue.show', $item))->assertOk();
        $this->post(route('conflict-queue.adjudicate', $item), ['decision' => 'positive', 'rationale' => 'x'])->assertRedirect(route('login'));
    }

    public function test_an_empty_conflict_queue_explains_the_review_workflow(): void
    {
        $this->get(route('conflict-queue.index'))
            ->assertOk()
            ->assertSee(__('app.conflict_queue_empty_title'))
            ->assertSee(__('app.conflict_queue_step_detect'))
            ->assertDontSee('<table', false);
    }

    public function test_filters_with_no_match_offer_a_reset_action(): void
    {
        $this->makeConflictItem();

        $this->get(route('conflict-queue.index', ['status' => ConflictQueueItem::STATUS_RESOLVED]))
            ->assertOk()
            ->assertSee(__('app.conflict_queue_empty_filtered_title'))
            ->assertSee(__('app.conflict_queue_filter_reset'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeConflictItem(): ConflictQueueItem
    {
        static $counter = 0;
        $counter++;

        $dataset = Dataset::create([
            'name' => 'Adjudication Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_pad((string) $counter, 40, '0', STR_PAD_LEFT),
            'contract_name' => 'AdjudicationFixture'.$counter,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        $record = AgreementRecord::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107',
            'tools_expected' => 2, 'tools_succeeded' => 2, 'tools_positive' => 1, 'tools_negative' => 1,
            'group_a_positive' => 1, 'group_b_positive' => 0,
            'agreement_tier' => AgreementRecord::TIER_PARTIAL_AGREEMENT, 'status' => AgreementRecord::STATUS_PENDING,
            'evidence' => ['tool_votes' => []],
        ]);

        return ConflictQueueItem::create([
            'agreement_record_id' => $record->id, 'priority' => 30, 'status' => ConflictQueueItem::STATUS_OPEN,
            'adjudication_required' => true, 'reason' => 'Tools disagree.',
        ]);
    }
}
