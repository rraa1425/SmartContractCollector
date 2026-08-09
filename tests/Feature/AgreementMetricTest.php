<?php

namespace Tests\Feature;

use App\Models\AgreementRecord;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AgreementMetricService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 5: App\Services\Analysis\AgreementMetricService —
 * pairwise agreement, Cohen's kappa (Group A vs Group B), and Fleiss' kappa,
 * against hand-computable vote scenarios, plus the null/"undefined" edge
 * cases each metric must return rather than a fabricated number.
 *
 * Builds App\Models\AgreementRecord rows directly (bypassing
 * AgreementRecordService, which is covered by tests\Feature\
 * ConflictQueueTest) so each scenario's vote matrix is exact and
 * independently hand-verifiable.
 */
class AgreementMetricTest extends TestCase
{
    use RefreshDatabase;

    public function test_pairwise_agreement_rate_matches_hand_computation(): void
    {
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        // 3 of 4 subjects agree (c1, c2, c3); c4 disagrees.
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        $this->makeRecord($dataset, [$toolA->id => 'negative', $toolB->id => 'negative']);
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'negative']);

        $result = app(AgreementMetricService::class)->pairwiseAgreement($dataset);

        $pair = array_values($result)[0];
        $this->assertSame(4, $pair['total']);
        $this->assertSame(3, $pair['agreed']);
        $this->assertEqualsWithDelta(0.75, $pair['agreement_rate'], 0.0001);
    }

    public function test_pairwise_agreement_ignores_subjects_a_tool_never_voted_on(): void
    {
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        // toolB never ran on this subject (e.g. its run failed there) — not comparable.
        $this->makeRecord($dataset, [$toolA->id => 'negative']);

        $result = app(AgreementMetricService::class)->pairwiseAgreement($dataset);

        $pair = array_values($result)[0];
        $this->assertSame(1, $pair['total']);
        $this->assertSame(1, $pair['agreed']);
    }

    public function test_group_cohen_kappa_matches_hand_computation(): void
    {
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        // po=0.75, pA=0.75, pB=0.5, pe=0.5, kappa=(0.75-0.5)/(1-0.5)=0.5
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        $this->makeRecord($dataset, [$toolA->id => 'negative', $toolB->id => 'negative']);
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'negative']);

        $result = app(AgreementMetricService::class)->groupCohenKappa($dataset);

        $this->assertSame(4, $result['subjects']);
        $this->assertNull($result['reason']);
        $this->assertEqualsWithDelta(0.5, $result['kappa'], 0.0001);
    }

    public function test_group_cohen_kappa_is_null_when_both_groups_show_zero_variance(): void
    {
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        // Both groups vote positive on every single subject: pe = 1, kappa undefined.
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);
        $this->makeRecord($dataset, [$toolA->id => 'positive', $toolB->id => 'positive']);

        $result = app(AgreementMetricService::class)->groupCohenKappa($dataset);

        $this->assertNull($result['kappa']);
        $this->assertSame('undefined_zero_variance', $result['reason']);
    }

    public function test_group_cohen_kappa_is_null_when_no_comparable_subjects_exist(): void
    {
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        // No Group B tool voted anywhere in the dataset.
        $this->makeRecord($dataset, [$toolA->id => 'positive']);

        $result = app(AgreementMetricService::class)->groupCohenKappa($dataset);

        $this->assertNull($result['kappa']);
        $this->assertSame(0, $result['subjects']);
        $this->assertSame('no_comparable_subjects', $result['reason']);
    }

    public function test_fleiss_kappa_matches_hand_computation_for_perfect_but_split_agreement(): void
    {
        $dataset = $this->makeDataset();
        $tool1 = $this->makeTool(AnalysisTool::GROUP_A);
        $tool2 = $this->makeTool(AnalysisTool::GROUP_A);
        $tool3 = $this->makeTool(AnalysisTool::GROUP_B);

        // Subject 1: all 3 raters positive. Subject 2: all 3 raters negative.
        // pBar = 1, pPositive = pNegative = 0.5, pBarE = 0.5 -> kappa = 1.
        $this->makeRecord($dataset, [$tool1->id => 'positive', $tool2->id => 'positive', $tool3->id => 'positive']);
        $this->makeRecord($dataset, [$tool1->id => 'negative', $tool2->id => 'negative', $tool3->id => 'negative']);

        $result = app(AgreementMetricService::class)->fleissKappa($dataset);

        $this->assertSame(3, $result['raters']);
        $this->assertSame(2, $result['subjects']);
        $this->assertNull($result['reason']);
        $this->assertEqualsWithDelta(1.0, $result['kappa'], 0.0001);
    }

    public function test_fleiss_kappa_excludes_subjects_not_rated_by_every_tool(): void
    {
        $dataset = $this->makeDataset();
        $tool1 = $this->makeTool(AnalysisTool::GROUP_A);
        $tool2 = $this->makeTool(AnalysisTool::GROUP_B);

        $this->makeRecord($dataset, [$tool1->id => 'positive', $tool2->id => 'positive']);
        // Only tool1 voted here (tool2's run failed on this contract) — unusable.
        $this->makeRecord($dataset, [$tool1->id => 'negative']);

        $result = app(AgreementMetricService::class)->fleissKappa($dataset);

        $this->assertSame(1, $result['subjects']);
    }

    public function test_fleiss_kappa_is_null_with_fewer_than_two_raters(): void
    {
        $dataset = $this->makeDataset();
        $tool1 = $this->makeTool(AnalysisTool::GROUP_A);
        $this->makeRecord($dataset, [$tool1->id => 'positive']);

        $result = app(AgreementMetricService::class)->fleissKappa($dataset);

        $this->assertNull($result['kappa']);
        $this->assertSame('fewer_than_two_raters', $result['reason']);
    }

    public function test_fleiss_kappa_is_null_when_every_subject_is_unanimous_in_the_same_direction(): void
    {
        $dataset = $this->makeDataset();
        $tool1 = $this->makeTool(AnalysisTool::GROUP_A);
        $tool2 = $this->makeTool(AnalysisTool::GROUP_B);

        // Every subject unanimous positive across both raters: pBarE = 1.
        $this->makeRecord($dataset, [$tool1->id => 'positive', $tool2->id => 'positive']);
        $this->makeRecord($dataset, [$tool1->id => 'positive', $tool2->id => 'positive']);

        $result = app(AgreementMetricService::class)->fleissKappa($dataset);

        $this->assertNull($result['kappa']);
        $this->assertSame('undefined_zero_variance', $result['reason']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeDataset(): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Metric Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDataset();
        }

        return $dataset;
    }

    private function makeTool(string $groupKey): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'metric-test-tool-'.uniqid(),
            'name' => 'Metric Test Tool',
            'group_key' => $groupKey,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/metric-test-tool',
            'is_enabled' => true,
        ]);
    }

    /**
     * @param  array<int, string>  $toolVotes  tool_id => 'positive'|'negative'
     */
    private function makeRecord(Dataset $dataset, array $toolVotes): AgreementRecord
    {
        static $contractSuffix = 0;
        $contractSuffix++;

        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_pad((string) $contractSuffix, 40, '0', STR_PAD_LEFT),
            'contract_name' => 'MetricFixture'.$contractSuffix,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        $positiveCount = count(array_filter($toolVotes, fn ($v) => $v === 'positive'));

        return AgreementRecord::create([
            'dataset_id' => $dataset->id, 'contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107',
            'tools_expected' => count($toolVotes), 'tools_succeeded' => count($toolVotes),
            'tools_positive' => $positiveCount, 'tools_negative' => count($toolVotes) - $positiveCount,
            'group_a_positive' => 0, 'group_b_positive' => 0,
            'agreement_tier' => AgreementRecord::TIER_PARTIAL_AGREEMENT, 'status' => AgreementRecord::STATUS_PENDING,
            'evidence' => ['tool_votes' => $toolVotes],
        ]);
    }
}
