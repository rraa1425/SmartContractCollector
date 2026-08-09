<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkDataset;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Models\ToolValidationReport;
use App\Services\Analysis\AgreementRecordService;
use App\Services\Analysis\AnalysisReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 7: App\Services\Analysis\AnalysisReportService's
 * four research reports (Tool Accuracy, Disagreement, Audit Execution,
 * Consensus Label) — each returns real, computed numbers, never a
 * fabricated placeholder.
 */
class AnalysisReportTest extends TestCase
{
    use RefreshDatabase;

    public function test_tool_accuracy_report_reports_the_latest_benchmark_measurement_per_tool(): void
    {
        [$dataset, , $toolA,] = $this->makeScenario();

        $benchmark = BenchmarkDataset::create([
            'key' => 'bench-'.uniqid(), 'name' => 'Bench', 'source_name' => 'test', 'taxonomy' => 'swc', 'status' => 'ready',
        ]);

        $benchmarkRun = AnalysisRun::create([
            'benchmark_dataset_id' => $benchmark->id, 'analysis_tool_id' => $toolA->id, 'run_type' => AnalysisRun::TYPE_BENCHMARK,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => 0, 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        ToolValidationReport::create([
            'analysis_run_id' => $benchmarkRun->id, 'benchmark_dataset_id' => $benchmark->id, 'analysis_tool_id' => $toolA->id, 'taxonomy' => 'swc',
            'metrics' => ['per_category' => []], 'macro_precision' => 0.9, 'macro_recall' => 0.8, 'macro_f1' => 0.85,
            'generated_at' => now(),
        ]);

        $report = app(AnalysisReportService::class)->toolAccuracyReport($dataset);

        $this->assertSame('tool_accuracy', $report['report_type']);
        $row = collect($report['tools'])->firstWhere('tool', $toolA->name);
        $this->assertNotNull($row);
        $this->assertSame(0.9, $row['macro']['precision']);
    }

    public function test_disagreement_report_includes_kappa_and_tier_counts(): void
    {
        [$dataset] = $this->makeScenario();

        $report = app(AnalysisReportService::class)->disagreementReport($dataset);

        $this->assertSame('disagreement', $report['report_type']);
        $this->assertArrayHasKey('group_cohen_kappa', $report);
        $this->assertArrayHasKey('fleiss_kappa', $report);
        $this->assertGreaterThan(0, array_sum($report['tier_counts']->all()));
    }

    public function test_audit_execution_report_lists_tool_versions_and_contract_totals(): void
    {
        [$dataset, , $toolA] = $this->makeScenario();

        $report = app(AnalysisReportService::class)->auditExecutionReport($dataset);

        $row = collect($report['tools'])->firstWhere('tool', $toolA->name);
        $this->assertNotNull($row);
        $this->assertSame(2, $row['contracts_total']);
        $this->assertSame(2, $row['contracts_succeeded']);
    }

    public function test_consensus_label_report_counts_by_label_and_source(): void
    {
        [$dataset] = $this->makeScenario();

        $report = app(AnalysisReportService::class)->consensusLabelReport($dataset);

        $this->assertSame('consensus_label', $report['report_type']);
        $this->assertGreaterThanOrEqual(1, $report['total_labels']);
        $this->assertArrayHasKey('unanimous_tools', $report['by_source']->all());
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Builds one dataset with 2 contracts and 2 tools (group_a/group_b),
     * where contract A gets a unanimous-positive SWC-107 finding from both
     * tools (auto-labeled by App\Services\Analysis\ConsensusLabelService)
     * and contract B gets a partial disagreement on SWC-101.
     *
     * @return array{0: Dataset, 1: Contract, 2: AnalysisTool, 3: AnalysisTool}
     */
    private function makeScenario(): array
    {
        $dataset = Dataset::create([
            'name' => 'Report Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 2, 'completed_at' => now(),
        ]);

        $contractA = $this->makeContract($dataset, 'a');
        $contractB = $this->makeContract($dataset, 'b');

        $toolA = $this->makeTool(AnalysisTool::GROUP_A);
        $toolB = $this->makeTool(AnalysisTool::GROUP_B);

        $this->runTool($dataset, $toolA, [
            $contractA->id => ['SWC-107' => true],
            $contractB->id => ['SWC-101' => true],
        ]);
        $this->runTool($dataset, $toolB, [
            $contractA->id => ['SWC-107' => true],
            $contractB->id => ['SWC-101' => false],
        ]);

        $agreement = app(AgreementRecordService::class);
        $agreement->computeForDataset($dataset);
        app(\App\Services\Analysis\ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        return [$dataset, $contractA, $toolA, $toolB];
    }

    private function makeContract(Dataset $dataset, string $suffix): Contract
    {
        static $counter = 0;
        $counter++;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_pad((string) $counter, 40, '0', STR_PAD_LEFT),
            'contract_name' => 'ReportFixture'.$suffix.$counter,
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
    }

    private function makeTool(string $groupKey): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'report-test-tool-'.uniqid(),
            'name' => 'Report Test Tool '.$groupKey,
            'group_key' => $groupKey,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/report-test-tool',
            'is_enabled' => true,
            'last_checked_version' => '1.2.3',
        ]);
    }

    /**
     * @param  array<int, array<string, bool>>  $contractCategoryVotes  contract_id => [category_code => isPositive]
     */
    private function runTool(Dataset $dataset, AnalysisTool $tool, array $contractCategoryVotes): AnalysisRun
    {
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $tool->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => count($contractCategoryVotes),
            'contracts_processed' => count($contractCategoryVotes), 'contracts_succeeded' => count($contractCategoryVotes), 'contracts_failed' => 0,
            'config_snapshot' => [], 'completed_at' => now(),
        ]);

        foreach ($contractCategoryVotes as $contractId => $categories) {
            $findingsCount = count(array_filter($categories));

            $contractRun = AnalysisContractRun::create([
                'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => $findingsCount,
                'duration_ms' => 1200, 'completed_at' => now(),
            ]);

            foreach ($categories as $categoryCode => $isPositive) {
                if (! $isPositive) {
                    continue;
                }

                $rawFinding = ToolFindingRaw::create([
                    'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contractId,
                    'raw_category' => strtolower($categoryCode), 'raw_payload' => [],
                ]);

                NormalizedFinding::create([
                    'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contractId,
                    'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => $categoryCode, 'category_name' => $categoryCode,
                    'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
                    'status' => NormalizedFinding::STATUS_MAPPED,
                ]);
            }
        }

        return $run;
    }
}
