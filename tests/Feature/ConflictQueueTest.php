<?php

namespace Tests\Feature;

use App\Models\AgreementRecord;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\ConflictQueueItem;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Services\Analysis\AgreementRecordService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 5: App\Services\Analysis\AgreementRecordService —
 * agreement tiers (including the previously-unreachable
 * unanimous_negative, now correctly derived from a dataset-wide category
 * universe), that a failed tool is never a negative vote, and that
 * App\Models\ConflictQueueItem is only ever opened for a genuine
 * disagreement.
 */
class ConflictQueueTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $dirsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->dirsToCleanUp as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_unanimous_positive_never_opens_a_conflict(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->finishedRunWithVotes($dataset, $toolA, [$contract->id => true]);
        $this->finishedRunWithVotes($dataset, $toolB, [$contract->id => true]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(AgreementRecord::TIER_UNANIMOUS_POSITIVE, $record->agreement_tier);
        $this->assertDatabaseCount('conflict_queue_items', 0);
    }

    public function test_unanimous_negative_is_reachable_and_never_opens_a_conflict(): void
    {
        $dataset = $this->makeDataset();
        $contractWithFinding = $this->makeContract($dataset, 'a');
        $contractWithoutFinding = $this->makeContract($dataset, 'b');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        // The category exists in the dataset's universe because at least
        // one contract has it — but neither tool found it on the OTHER
        // contract, which must still produce a real unanimous_negative row.
        $this->finishedRunWithVotes($dataset, $toolA, [$contractWithFinding->id => true, $contractWithoutFinding->id => false]);
        $this->finishedRunWithVotes($dataset, $toolB, [$contractWithFinding->id => true, $contractWithoutFinding->id => false]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contractWithoutFinding->id)->firstOrFail();
        $this->assertSame(AgreementRecord::TIER_UNANIMOUS_NEGATIVE, $record->agreement_tier);
        $this->assertSame(0, $record->tools_positive);
        $this->assertNull(ConflictQueueItem::where('agreement_record_id', $record->id)->first());
    }

    public function test_partial_agreement_opens_a_conflict(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA1 = $this->makeTool(AnalysisTool::GROUP_A);
        $toolA2 = $this->makeTool(AnalysisTool::GROUP_A);

        $this->finishedRunWithVotes($dataset, $toolA1, [$contract->id => true]);
        $this->finishedRunWithVotes($dataset, $toolA2, [$contract->id => false]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(AgreementRecord::TIER_PARTIAL_AGREEMENT, $record->agreement_tier);

        $item = ConflictQueueItem::where('agreement_record_id', $record->id)->firstOrFail();
        $this->assertSame(ConflictQueueItem::STATUS_OPEN, $item->status);
        $this->assertTrue($item->adjudication_required);
    }

    public function test_a_whole_group_disagreement_is_an_inter_group_conflict_with_higher_priority(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->finishedRunWithVotes($dataset, $toolA, [$contract->id => true]);
        $this->finishedRunWithVotes($dataset, $toolB, [$contract->id => false]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(AgreementRecord::TIER_INTER_GROUP_CONFLICT, $record->agreement_tier);

        $item = ConflictQueueItem::where('agreement_record_id', $record->id)->firstOrFail();
        $this->assertGreaterThanOrEqual(50, $item->priority);
    }

    public function test_a_failed_tool_is_never_counted_as_a_negative_vote(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->finishedRunWithVotes($dataset, $toolA, [$contract->id => true]);
        // toolB's run finished, but its contract-run failed — never a vote.
        $this->finishedRunWithFailure($dataset, $toolB, $contract);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(2, $record->tools_expected);
        $this->assertSame(1, $record->tools_succeeded);
        $this->assertSame(1, $record->tools_positive);
        $this->assertSame(0, $record->tools_negative);
        // Only one tool succeeded and it was positive → unanimous, not partial.
        $this->assertSame(AgreementRecord::TIER_UNANIMOUS_POSITIVE, $record->agreement_tier);
    }

    public function test_zero_succeeded_tools_is_insufficient_evidence_not_negative(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $otherContract = $this->makeContract($dataset, 'b');
        $tool = $this->makeTool(AnalysisTool::GROUP_A);

        // One run, mixed outcome: succeeds (and finds SWC-107) on
        // $otherContract — seeding the category into the dataset's
        // universe — but fails outright on $contract.
        $this->finishedRunWithMixedResults($dataset, $tool, [
            $otherContract->id => 'positive',
            $contract->id => 'failed',
        ]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(1, $record->tools_expected);
        $this->assertSame(0, $record->tools_succeeded);
        $this->assertSame(0, $record->tools_positive);
        $this->assertSame(0, $record->tools_negative);
        $this->assertSame(AgreementRecord::TIER_INSUFFICIENT_EVIDENCE, $record->agreement_tier);
        $this->assertNull(ConflictQueueItem::where('agreement_record_id', $record->id)->first());
    }

    public function test_recomputing_never_resets_an_already_labeled_records_status(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);

        $this->finishedRunWithVotes($dataset, $toolA, [$contract->id => true]);
        app(AgreementRecordService::class)->computeForDataset($dataset);

        $record = AgreementRecord::where('dataset_id', $dataset->id)->where('contract_id', $contract->id)->firstOrFail();
        $record->update(['status' => AgreementRecord::STATUS_LABELED]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $this->assertSame(AgreementRecord::STATUS_LABELED, $record->fresh()->status);
    }

    public function test_recomputing_removes_a_conflict_item_that_is_no_longer_a_conflict(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $toolA1 = $this->makeTool(AnalysisTool::GROUP_A);
        $toolA2 = $this->makeTool(AnalysisTool::GROUP_A);

        $this->finishedRunWithVotes($dataset, $toolA1, [$contract->id => true]);
        $runA2 = $this->finishedRunWithVotes($dataset, $toolA2, [$contract->id => false]);

        app(AgreementRecordService::class)->computeForDataset($dataset);
        $this->assertDatabaseCount('conflict_queue_items', 1);

        // toolA2 is re-run and now agrees.
        AnalysisContractRun::where('analysis_run_id', $runA2->id)->where('contract_id', $contract->id)->delete();
        NormalizedFinding::where('analysis_run_id', $runA2->id)->delete();
        $this->finishedRunWithVotes($dataset, $toolA2, [$contract->id => true]);

        app(AgreementRecordService::class)->computeForDataset($dataset);

        $this->assertDatabaseCount('conflict_queue_items', 0);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Agreement Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 2, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDataset();
        }

        return $dataset;
    }

    private function makeContract(Dataset $dataset, string $suffix): Contract
    {
        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat($suffix, 40),
            'contract_name' => 'Fixture'.$suffix,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }

    private function makeTool(string $groupKey): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'agreement-test-tool-'.uniqid(),
            'name' => 'Agreement Test Tool',
            'group_key' => $groupKey,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/agreement-test-tool',
            'is_enabled' => true,
        ]);
    }

    /**
     * Directly creates a finished (status=completed) AnalysisRun for
     * $tool against every contract in $dataset, with a succeeded
     * AnalysisContractRun for each — voting "positive" (a NormalizedFinding
     * for category SWC-107) for every contract id mapped to true in
     * $votes, "negative" (succeeded, no finding) for false, and skipping
     * entirely (no contract-run at all) for $skipContractId.
     *
     * @param  array<int, bool>  $votes
     */
    private function finishedRunWithVotes(Dataset $dataset, AnalysisTool $tool, array $votes, ?int $skipContractId = null): AnalysisRun
    {
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => count($votes), 'config_snapshot' => [],
            'completed_at' => now(),
        ]);

        foreach ($votes as $contractId => $isPositive) {
            if ($contractId === $skipContractId) {
                continue;
            }

            $contractRun = AnalysisContractRun::create([
                'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => $isPositive ? 1 : 0,
                'completed_at' => now(),
            ]);

            if ($isPositive) {
                $rawFinding = \App\Models\ToolFindingRaw::create([
                    'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contractId,
                    'raw_category' => 'swc-107', 'raw_payload' => [],
                ]);

                NormalizedFinding::create([
                    'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                    'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107', 'category_name' => 'Reentrancy',
                    'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
                    'status' => NormalizedFinding::STATUS_MAPPED,
                ]);
            }
        }

        return $run;
    }

    /**
     * Like finishedRunWithVotes(), but a single run mixing succeeded
     * ('positive'/'negative') and outright-failed ('failed') contract-runs
     * for the same tool — needed to test that a failure on one contract
     * doesn't affect another contract's succeeded/positive counts within
     * the SAME (latest) run.
     *
     * @param  array<int, string>  $results  contract_id => 'positive'|'negative'|'failed'
     */
    private function finishedRunWithMixedResults(Dataset $dataset, AnalysisTool $tool, array $results): AnalysisRun
    {
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => in_array('failed', $results, true) ? AnalysisRun::STATUS_COMPLETED_WITH_FAILURES : AnalysisRun::STATUS_COMPLETED,
            'contracts_total' => count($results), 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        foreach ($results as $contractId => $outcome) {
            if ($outcome === 'failed') {
                AnalysisContractRun::create([
                    'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                    'status' => AnalysisContractRun::STATUS_FAILED, 'failure_category' => AnalysisContractRun::FAILURE_TOOL_ERROR,
                    'completed_at' => now(),
                ]);

                continue;
            }

            $isPositive = $outcome === 'positive';
            $contractRun = AnalysisContractRun::create([
                'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => $isPositive ? 1 : 0,
                'completed_at' => now(),
            ]);

            if ($isPositive) {
                $rawFinding = \App\Models\ToolFindingRaw::create([
                    'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contractId,
                    'raw_category' => 'swc-107', 'raw_payload' => [],
                ]);

                NormalizedFinding::create([
                    'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                    'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107', 'category_name' => 'Reentrancy',
                    'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
                    'status' => NormalizedFinding::STATUS_MAPPED,
                ]);
            }
        }

        return $run;
    }

    private function finishedRunWithFailure(Dataset $dataset, AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_FAILED, 'contracts_total' => 1, 'config_snapshot' => [], 'failed_at' => now(),
        ]);

        AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
            'status' => AnalysisContractRun::STATUS_FAILED, 'failure_category' => AnalysisContractRun::FAILURE_TOOL_ERROR,
            'completed_at' => now(),
        ]);

        return $run;
    }
}
