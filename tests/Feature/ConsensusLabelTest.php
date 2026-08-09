<?php

namespace Tests\Feature;

use App\Models\AgreementRecord;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\ConsensusLabel;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\ConsensusLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 6: App\Services\Analysis\ConsensusLabelService — the
 * automatic half of the consensus-label workflow (rules 1/2/5 of section
 * 6.2). Only a full-coverage unanimous tier is ever auto-labeled; a manual
 * decision is never silently overwritten by recomputation.
 */
class ConsensusLabelTest extends TestCase
{
    use RefreshDatabase;

    public function test_unanimous_positive_produces_a_high_confidence_positive_label(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');
        $tool = $this->makeTool();

        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_UNANIMOUS_POSITIVE, 1, 1);
        $this->makeNormalizedFinding($contract, $tool, 'SWC-107', NormalizedFinding::SEVERITY_HIGH);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $label = ConsensusLabel::where('contract_id', $contract->id)->where('category_code', 'SWC-107')->firstOrFail();
        $this->assertSame(ConsensusLabel::LABEL_POSITIVE, $label->label);
        $this->assertSame(ConsensusLabel::TIER_HIGH, $label->confidence_tier);
        $this->assertSame(ConsensusLabel::SOURCE_UNANIMOUS_TOOLS, $label->source);
        $this->assertSame(NormalizedFinding::SEVERITY_HIGH, $label->severity);
        $this->assertNotNull($label->finalized_at);

        $record = AgreementRecord::where('contract_id', $contract->id)->where('category_code', 'SWC-107')->firstOrFail();
        $this->assertSame(AgreementRecord::STATUS_LABELED, $record->status);
    }

    public function test_unanimous_negative_with_full_tool_coverage_produces_a_negative_label(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_UNANIMOUS_NEGATIVE, 2, 2);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $label = ConsensusLabel::where('contract_id', $contract->id)->where('category_code', 'SWC-107')->firstOrFail();
        $this->assertSame(ConsensusLabel::LABEL_NEGATIVE, $label->label);
        $this->assertNull($label->severity);
        $this->assertSame(ConsensusLabel::TIER_HIGH, $label->confidence_tier);
    }

    public function test_unanimous_negative_with_partial_tool_coverage_is_never_auto_labeled(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        // One of the two expected tools failed outright — rule 5: "Failed
        // tools: insufficient evidence, not negative".
        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_UNANIMOUS_NEGATIVE, 2, 1);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $this->assertDatabaseCount('consensus_labels', 0);
    }

    public function test_partial_agreement_is_never_auto_labeled(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_PARTIAL_AGREEMENT, 2, 2);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $this->assertDatabaseCount('consensus_labels', 0);
    }

    public function test_insufficient_evidence_is_never_auto_labeled(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_INSUFFICIENT_EVIDENCE, 1, 0);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $this->assertDatabaseCount('consensus_labels', 0);
    }

    public function test_a_manually_sourced_label_is_never_overwritten_by_the_automatic_sync(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        ConsensusLabel::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107',
            'label' => ConsensusLabel::LABEL_NEGATIVE, 'confidence_tier' => ConsensusLabel::TIER_MEDIUM,
            'source' => ConsensusLabel::SOURCE_MANUAL_ADJUDICATION, 'finalized_at' => now(),
        ]);

        // New evidence now says unanimous_positive — must NOT overwrite the human decision.
        $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_UNANIMOUS_POSITIVE, 1, 1);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $label = ConsensusLabel::where('contract_id', $contract->id)->where('category_code', 'SWC-107')->firstOrFail();
        $this->assertSame(ConsensusLabel::LABEL_NEGATIVE, $label->label);
        $this->assertSame(ConsensusLabel::SOURCE_MANUAL_ADJUDICATION, $label->source);
    }

    public function test_a_stale_automatic_label_is_removed_when_the_tier_changes(): void
    {
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset, 'a');

        $record = $this->makeAgreementRecord($dataset, $contract, 'SWC-107', AgreementRecord::TIER_UNANIMOUS_POSITIVE, 1, 1);
        $tool = $this->makeTool();
        $this->makeNormalizedFinding($contract, $tool, 'SWC-107', NormalizedFinding::SEVERITY_HIGH);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);
        $this->assertDatabaseCount('consensus_labels', 1);

        // New tool evidence flips this into a real disagreement.
        $record->update(['agreement_tier' => AgreementRecord::TIER_PARTIAL_AGREEMENT]);

        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        $this->assertDatabaseCount('consensus_labels', 0);
        $this->assertSame(AgreementRecord::STATUS_PENDING, $record->fresh()->status);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Consensus Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDataset();
        }

        return $dataset;
    }

    private function makeContract(Dataset $dataset, string $suffix): Contract
    {
        static $counter = 0;
        $counter++;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_pad((string) $counter, 40, '0', STR_PAD_LEFT),
            'contract_name' => 'ConsensusFixture'.$suffix.$counter,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'consensus-test-tool-'.uniqid(),
            'name' => 'Consensus Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/consensus-test-tool',
            'is_enabled' => true,
        ]);
    }

    private function makeAgreementRecord(Dataset $dataset, Contract $contract, string $categoryCode, string $tier, int $toolsExpected, int $toolsSucceeded): AgreementRecord
    {
        return AgreementRecord::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => $categoryCode,
            'tools_expected' => $toolsExpected, 'tools_succeeded' => $toolsSucceeded,
            'tools_positive' => $tier === AgreementRecord::TIER_UNANIMOUS_POSITIVE ? $toolsSucceeded : 0,
            'tools_negative' => $tier === AgreementRecord::TIER_UNANIMOUS_NEGATIVE ? $toolsSucceeded : 0,
            'group_a_positive' => 0, 'group_b_positive' => 0,
            'agreement_tier' => $tier, 'status' => AgreementRecord::STATUS_PENDING,
            'evidence' => ['tool_votes' => []],
        ]);
    }

    private function makeNormalizedFinding(Contract $contract, AnalysisTool $tool, string $categoryCode, string $severity): NormalizedFinding
    {
        $run = AnalysisRun::create([
            'dataset_id' => $contract->dataset_id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => 1, 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        $contractRun = AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
            'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => 1, 'completed_at' => now(),
        ]);

        $rawFinding = ToolFindingRaw::create([
            'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contract->id,
            'raw_category' => strtolower($categoryCode), 'raw_payload' => [],
        ]);

        return NormalizedFinding::create([
            'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
            'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => $categoryCode, 'category_name' => $categoryCode,
            'severity' => $severity, 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
            'status' => NormalizedFinding::STATUS_MAPPED,
        ]);
    }
}
