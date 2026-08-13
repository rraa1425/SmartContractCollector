<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Models\User;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers the canonical contract-level report that aggregates tools while
 * preserving every AnalysisRun as an independent historical execution.
 */
class ContractAnalysisReportTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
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

    public function test_the_public_report_lists_each_tools_latest_result_instead_of_only_the_newest_run(): void
    {
        $contract = $this->makeContract();
        $slither = $this->makeTool('slither', 'Slither', 'Slither 0.11.6');
        $solhint = $this->makeTool('solhint', 'Solhint', '6.2.3');
        $slitherRun = $this->completedRun($slither, $contract);
        $solhintRun = $this->completedRun($solhint, $contract);

        $response = $this->get(route('contract-analysis-reports.show', $contract));

        $response->assertOk();
        $response->assertSee('Slither');
        $response->assertSee('Solhint');
        $response->assertSee(route('analysis-runs.show', $slitherRun), false);
        $response->assertSee(route('analysis-runs.show', $solhintRun), false);
        $response->assertSee('2/2');
    }

    public function test_a_failed_latest_attempt_does_not_hide_the_same_tools_last_success(): void
    {
        $contract = $this->makeContract();
        $tool = $this->makeTool('slither', 'Slither', 'Slither 0.11.6');
        $successfulRun = $this->completedRun($tool, $contract);
        $failedRun = $this->failedRun($tool, $contract);

        $response = $this->get(route('contract-analysis-reports.show', $contract));

        $response->assertOk();
        $response->assertSee(route('analysis-runs.show', $failedRun), false);
        $response->assertSee(route('analysis-runs.show', $successfulRun), false);
        $response->assertSee(__('contract_analysis_report.view_last_success'));
    }

    public function test_unified_findings_never_silently_reuse_an_older_success_after_a_new_failure(): void
    {
        $contract = $this->makeContract();
        $tool = $this->makeTool('slither', 'Slither', 'Slither 0.11.6');
        $successfulRun = $this->completedRun($tool, $contract, 1);
        $contractRun = AnalysisContractRun::query()->where('analysis_run_id', $successfulRun->id)->firstOrFail();
        $raw = ToolFindingRaw::create([
            'analysis_contract_run_id' => $contractRun->id,
            'analysis_tool_id' => $tool->id,
            'contract_id' => $contract->id,
            'raw_finding_key' => 'old-finding',
            'raw_category' => 'old-category',
            'raw_severity' => 'High',
            'raw_message' => 'STALE_FINDING_MUST_NOT_APPEAR',
            'raw_payload' => ['id' => 'old-finding'],
        ]);
        NormalizedFinding::create([
            'tool_finding_raw_id' => $raw->id,
            'analysis_run_id' => $successfulRun->id,
            'contract_id' => $contract->id,
            'analysis_tool_id' => $tool->id,
            'taxonomy' => 'swc',
            'category_code' => 'SWC-000',
            'category_name' => 'Old finding',
            'severity' => NormalizedFinding::SEVERITY_HIGH,
            'message' => 'STALE_FINDING_MUST_NOT_APPEAR',
            'normalized_fingerprint' => hash('sha256', 'stale-finding'),
            'status' => NormalizedFinding::STATUS_UNMAPPED,
        ]);
        $this->failedRun($tool, $contract);

        $response = $this->get(route('contract-analysis-reports.show', $contract));

        $response->assertOk();
        $response->assertDontSee('STALE_FINDING_MUST_NOT_APPEAR');
    }

    public function test_a_finding_from_the_latest_current_success_is_included_with_its_tool(): void
    {
        $contract = $this->makeContract();
        $tool = $this->makeTool('solhint', 'Solhint', '6.2.3');
        $run = $this->completedRun($tool, $contract, 1);
        $contractRun = AnalysisContractRun::query()->where('analysis_run_id', $run->id)->firstOrFail();
        $raw = ToolFindingRaw::create([
            'analysis_contract_run_id' => $contractRun->id,
            'analysis_tool_id' => $tool->id,
            'contract_id' => $contract->id,
            'raw_finding_key' => 'current-finding',
            'raw_category' => 'avoid-tx-origin',
            'raw_severity' => 'warning',
            'raw_message' => 'CURRENT_FINDING_IS_VISIBLE',
            'raw_payload' => ['ruleId' => 'avoid-tx-origin'],
        ]);
        NormalizedFinding::create([
            'tool_finding_raw_id' => $raw->id,
            'analysis_run_id' => $run->id,
            'contract_id' => $contract->id,
            'analysis_tool_id' => $tool->id,
            'taxonomy' => 'swc',
            'category_code' => 'SWC-115',
            'category_name' => 'Authorization through tx.origin',
            'severity' => NormalizedFinding::SEVERITY_MEDIUM,
            'message' => 'CURRENT_FINDING_IS_VISIBLE',
            'normalized_fingerprint' => hash('sha256', 'current-finding'),
            'status' => NormalizedFinding::STATUS_MAPPED,
        ]);

        $response = $this->get(route('contract-analysis-reports.show', $contract));

        $response->assertOk();
        $response->assertSee('CURRENT_FINDING_IS_VISIBLE');
        $response->assertSee('Solhint');
    }

    public function test_new_runs_capture_the_tool_version_and_contract_source_fingerprint(): void
    {
        $contract = $this->makeContract();
        $tool = $this->makeTool('solhint', 'Solhint', '6.2.3');

        $run = app(AnalysisRunService::class)->createRun(
            $tool,
            AnalysisRun::TYPE_SINGLE_CONTRACT,
            $contract->dataset,
            null,
            null,
            null,
            $contract,
        );

        $this->assertSame('6.2.3', $run->tool_version);
        $this->assertSame(
            $contract->source_hash,
            AnalysisContractRun::query()->where('analysis_run_id', $run->id)->value('source_fingerprint')
        );
    }

    public function test_the_contract_result_action_points_to_the_cross_tool_report(): void
    {
        $contract = $this->makeContract();
        $tool = $this->makeTool('slither', 'Slither', 'Slither 0.11.6');
        $this->completedRun($tool, $contract);
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $response = $this->actingAs($admin)->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee(route('contract-analysis-reports.show', $contract), false);
    }

    private function completedRun(AnalysisTool $tool, Contract $contract, int $findings = 0): AnalysisRun
    {
        $run = $this->createRun($tool, $contract);
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update([
            'status' => AnalysisContractRun::STATUS_SUCCEEDED,
            'completed_at' => now(),
            'findings_count' => $findings,
        ]);
        $run->update([
            'status' => AnalysisRun::STATUS_COMPLETED,
            'completed_at' => now(),
            'contracts_processed' => 1,
            'contracts_succeeded' => 1,
            'findings_count' => $findings,
        ]);

        return $run->fresh();
    }

    private function failedRun(AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        $run = $this->createRun($tool, $contract);
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update([
            'status' => AnalysisContractRun::STATUS_FAILED,
            'completed_at' => now(),
            'failure_category' => AnalysisContractRun::FAILURE_TOOL_ERROR,
        ]);
        $run->update([
            'status' => AnalysisRun::STATUS_FAILED,
            'failed_at' => now(),
            'contracts_processed' => 1,
            'contracts_failed' => 1,
        ]);

        return $run->fresh();
    }

    private function createRun(AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        return app(AnalysisRunService::class)->createRun(
            $tool,
            AnalysisRun::TYPE_SINGLE_CONTRACT,
            $contract->dataset,
            null,
            null,
            null,
            $contract,
        );
    }

    private function makeTool(string $key, string $name, string $version): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => $key,
            'name' => $name,
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => $key === 'solhint' ? AnalysisTool::TYPE_LINTER : AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/'.$key,
            'version_command' => '--version',
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_version' => $version,
        ]);
    }

    private function makeContract(): Contract
    {
        $dataset = Dataset::create([
            'name' => 'Cross-tool report '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
            'completed_at' => now(),
        ]);
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        $source = 'contract ReportFixture {}';
        $path = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        File::ensureDirectoryExists($path.'/contracts/'.$address);
        File::put($path.'/contracts/'.$address.'/ReportFixture.sol', $source);
        $this->dirsToCleanUp[] = $path;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'ReportFixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['ReportFixture.sol'],
            'source_hash' => hash('sha256', $source),
            'collected_at_utc' => now(),
        ]);
    }
}
