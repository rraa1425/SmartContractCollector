<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AgreementRecordService;
use App\Services\Analysis\AnalysisReportService;
use App\Services\Analysis\ConsensusDatasetExportService;
use App\Services\Analysis\ConsensusLabelService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 7's "no N+1" requirement (section 11): building the
 * four research reports and the three CSV/JSON exports must run a small,
 * fixed number of queries regardless of how many contracts/findings/labels
 * the dataset has.
 */
class AnalysisPerformanceTest extends TestCase
{
    use RefreshDatabase;

    public function test_report_generation_does_not_scale_queries_with_contract_count(): void
    {
        $dataset = $this->makeScenario(contractCount: 15);

        DB::enableQueryLog();
        $reports = app(AnalysisReportService::class);
        $reports->toolAccuracyReport($dataset);
        $reports->disagreementReport($dataset);
        $reports->auditExecutionReport($dataset);
        $reports->consensusLabelReport($dataset);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // A small, fixed number of queries for all four reports combined —
        // never one (or a multiple) per contract/finding row.
        $this->assertLessThan(40, $queryCount);
    }

    public function test_dataset_export_does_not_scale_queries_with_finding_count(): void
    {
        $dataset = $this->makeScenario(contractCount: 15);

        DB::enableQueryLog();
        $export = app(ConsensusDatasetExportService::class);
        $export->consensusLabelRows($dataset);
        $export->toolFindingRows($dataset);
        $export->normalizedFindingRows($dataset);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(15, $queryCount);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeScenario(int $contractCount): Dataset
    {
        $dataset = Dataset::create([
            'name' => 'Perf Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => $contractCount, 'completed_at' => now(),
        ]);

        $toolA = AnalysisTool::create([
            'key' => 'perf-tool-a-'.uniqid(), 'name' => 'Perf Tool A', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/perf-tool-a', 'is_enabled' => true, 'last_checked_version' => '1.0.0',
        ]);
        $toolB = AnalysisTool::create([
            'key' => 'perf-tool-b-'.uniqid(), 'name' => 'Perf Tool B', 'group_key' => AnalysisTool::GROUP_B,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/perf-tool-b', 'is_enabled' => true, 'last_checked_version' => '1.0.0',
        ]);

        $runA = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $toolA->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => $contractCount, 'contracts_processed' => $contractCount,
            'contracts_succeeded' => $contractCount, 'contracts_failed' => 0, 'config_snapshot' => [], 'completed_at' => now(),
        ]);
        $runB = AnalysisRun::create([
            'dataset_id' => $dataset->id, 'analysis_tool_id' => $toolB->id, 'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED, 'contracts_total' => $contractCount, 'contracts_processed' => $contractCount,
            'contracts_succeeded' => $contractCount, 'contracts_failed' => 0, 'config_snapshot' => [], 'completed_at' => now(),
        ]);

        for ($i = 0; $i < $contractCount; $i++) {
            $contract = Contract::create([
                'dataset_id' => $dataset->id, 'address' => '0x'.str_pad((string) $i, 40, '0', STR_PAD_LEFT),
                'contract_name' => 'PerfFixture'.$i, 'category' => 'token', 'verification_status' => 'Ready',
                'source_files' => [], 'collected_at_utc' => now(),
            ]);

            $categoryCode = 'SWC-'.(100 + ($i % 3));

            foreach ([[$toolA, $runA], [$toolB, $runB]] as [$tool, $run]) {
                $contractRun = AnalysisContractRun::create([
                    'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
                    'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => 1, 'duration_ms' => 400, 'completed_at' => now(),
                ]);

                $rawFinding = ToolFindingRaw::create([
                    'analysis_contract_run_id' => $contractRun->id, 'analysis_tool_id' => $tool->id, 'contract_id' => $contract->id,
                    'raw_category' => strtolower($categoryCode), 'raw_payload' => [],
                ]);

                NormalizedFinding::create([
                    'tool_finding_raw_id' => $rawFinding->id, 'analysis_run_id' => $run->id, 'contract_id' => $contract->id,
                    'analysis_tool_id' => $tool->id, 'taxonomy' => 'swc', 'category_code' => $categoryCode, 'category_name' => $categoryCode,
                    'severity' => 'high', 'message' => 'found', 'normalized_fingerprint' => hash('sha256', uniqid('', true)),
                    'status' => NormalizedFinding::STATUS_MAPPED,
                ]);
            }
        }

        app(AgreementRecordService::class)->computeForDataset($dataset);
        app(ConsensusLabelService::class)->syncAutomaticForDataset($dataset);

        return $dataset;
    }
}
