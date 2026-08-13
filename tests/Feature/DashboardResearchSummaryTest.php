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
use App\Services\DashboardService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DashboardResearchSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_research_summary_uses_only_the_latest_result_for_the_current_source(): void
    {
        $dataset = Dataset::create([
            'name' => 'Research Dashboard',
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
            'contracts_count' => 1,
            'completed_at' => now(),
        ]);
        $currentFingerprint = hash('sha256', 'current-source');
        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat('1', 40),
            'contract_name' => 'ResearchContract',
            'category' => 'token',
            'verification_status' => 'Ready',
            'source_hash' => $currentFingerprint,
            'source_files' => ['ResearchContract.sol' => 'contract ResearchContract {}'],
            'collected_at_utc' => now(),
        ]);
        $tool = AnalysisTool::create([
            'key' => 'slither',
            'name' => 'Slither',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => 'slither',
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_version' => '0.11.3',
        ]);

        $staleRun = $this->createRun($dataset, $tool, 4);
        $this->createContractResult($staleRun, $contract, $tool, hash('sha256', 'old-source'), 4, 'medium');

        $olderCurrentRun = $this->createRun($dataset, $tool, 3);
        $this->createContractResult($olderCurrentRun, $contract, $tool, $currentFingerprint, 3, 'critical');

        $latestCurrentRun = $this->createRun($dataset, $tool, 1);
        $this->createContractResult($latestCurrentRun, $contract, $tool, $currentFingerprint, 1, 'high');

        $summary = app(DashboardService::class)->researchSummary();

        $this->assertSame(1, $summary['operational_tools']);
        $this->assertSame(1, $summary['completed_tool_results']);
        $this->assertSame(1, $summary['findings_total']);
        $this->assertSame(1, $summary['tools'][0]['succeeded']);
        $this->assertSame(1, $summary['tools'][0]['findings']);
        $this->assertSame(100.0, $summary['tools'][0]['coverage']);
        $this->assertSame('high', $summary['severities'][0]['name']);
        $this->assertSame(1, $summary['severities'][0]['count']);
    }

    public function test_sidebar_groups_admin_links_and_hides_them_from_regular_members(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $memberResponse = $this->actingAs($member)->get(route('dashboard'));

        $memberResponse->assertOk();
        $memberResponse->assertSee(__('app.nav_section_data'));
        $memberResponse->assertSee(__('app.nav_section_analysis'));
        $memberResponse->assertSee(__('app.nav_section_research'));
        $memberResponse->assertSee(__('app.nav_section_outputs'));
        $memberResponse->assertDontSee('href="'.route('admin.index').'"', false);
        $memberResponse->assertDontSee('href="'.route('admin.members.index').'"', false);

        $admin = User::factory()->create(['role' => User::ROLE_ADMIN]);
        $adminResponse = $this->actingAs($admin)->get(route('dashboard'));

        $adminResponse->assertOk();
        $adminResponse->assertSee(__('app.nav_section_administration'));
        $adminResponse->assertSee('href="'.route('admin.index').'"', false);
        $adminResponse->assertSee('href="'.route('admin.members.index').'"', false);
    }

    private function createRun(Dataset $dataset, AnalysisTool $tool, int $findings): AnalysisRun
    {
        return AnalysisRun::create([
            'dataset_id' => $dataset->id,
            'analysis_tool_id' => $tool->id,
            'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED,
            'contracts_total' => 1,
            'contracts_processed' => 1,
            'contracts_succeeded' => 1,
            'findings_count' => $findings,
            'config_snapshot' => [],
            'completed_at' => now(),
        ]);
    }

    private function createContractResult(
        AnalysisRun $run,
        Contract $contract,
        AnalysisTool $tool,
        string $sourceFingerprint,
        int $findings,
        string $severity,
    ): void {
        $contractRun = AnalysisContractRun::create([
            'analysis_run_id' => $run->id,
            'contract_id' => $contract->id,
            'source_fingerprint' => $sourceFingerprint,
            'status' => AnalysisContractRun::STATUS_SUCCEEDED,
            'findings_count' => $findings,
            'completed_at' => now(),
        ]);
        $rawFinding = ToolFindingRaw::create([
            'analysis_contract_run_id' => $contractRun->id,
            'analysis_tool_id' => $tool->id,
            'contract_id' => $contract->id,
            'raw_category' => 'reentrancy',
            'raw_payload' => [],
        ]);

        NormalizedFinding::create([
            'tool_finding_raw_id' => $rawFinding->id,
            'analysis_run_id' => $run->id,
            'contract_id' => $contract->id,
            'analysis_tool_id' => $tool->id,
            'taxonomy' => 'swc',
            'category_code' => 'SWC-107',
            'category_name' => 'Reentrancy',
            'severity' => $severity,
            'message' => 'Reentrancy risk',
            'normalized_fingerprint' => hash('sha256', $run->id.'-'.$contract->id),
            'status' => NormalizedFinding::STATUS_MAPPED,
        ]);
    }
}
