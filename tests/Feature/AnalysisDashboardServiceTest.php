<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisDashboardService;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\AnalysisDashboardService — the single place
 * that turns real analysis_contract_runs/analysis_runs rows into Dataset-
 * level and Contract-level analysis progress for the "عمليات التحليل"
 * master-detail dashboard. Every status here is computed live from real
 * rows (never a stored/cached column) — these tests build the real rows
 * through the same App\Services\Analysis\AnalysisRunService pipeline every
 * other analysis test in this project uses, never a hand-built fixture.
 *
 * Two AnalysisTool rows with distinct `key` values are used in the multi-
 * tool tests below (partially_completed can only occur once at least 2
 * tools are "required") — datasetSummaries()/contractStatuses() accept
 * whichever Collection<AnalysisTool> is passed to them, so this does not
 * depend on this project's real ContractAnalysisStateResolver::
 * OPERATIONAL_TOOL_KEYS allow-list (which today only contains 'slither').
 */
class AnalysisDashboardServiceTest extends TestCase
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

    private function service(): AnalysisDashboardService
    {
        return app(AnalysisDashboardService::class);
    }

    // ---------------------------------------------------------------
    // requiredTools() / allOperationalTools() / unavailableReason()
    // ---------------------------------------------------------------

    public function test_required_tools_only_includes_enabled_and_available_operational_tools(): void
    {
        $this->makeTool('slither', 'Slither', enabled: true, status: AnalysisTool::STATUS_AVAILABLE);
        $this->makeTool('mythril', 'Mythril', enabled: false, status: AnalysisTool::STATUS_AVAILABLE);

        $required = $this->service()->requiredTools();

        // Only 'slither' is in OPERATIONAL_TOOL_KEYS, so 'mythril' (an
        // unrecognized key) is never a candidate regardless of its own
        // enabled/available flags — and a disabled tool is excluded even
        // though its key is recognized.
        $this->assertCount(1, $required);
        $this->assertSame('slither', $required->first()->key);
    }

    public function test_unavailable_reason_reports_disabled_before_checking_availability(): void
    {
        $tool = $this->makeTool('slither', 'Slither', enabled: false, status: AnalysisTool::STATUS_AVAILABLE);

        $this->assertSame('disabled', $this->service()->unavailableReason($tool));
    }

    public function test_unavailable_reason_reports_the_real_last_checked_status(): void
    {
        $missing = $this->makeTool('slither', 'Slither', enabled: true, status: AnalysisTool::STATUS_MISSING);

        $this->assertSame(AnalysisTool::STATUS_MISSING, $this->service()->unavailableReason($missing));
    }

    public function test_unavailable_reason_is_null_for_a_genuinely_available_tool(): void
    {
        $tool = $this->makeTool('slither', 'Slither', enabled: true, status: AnalysisTool::STATUS_AVAILABLE);

        $this->assertNull($this->service()->unavailableReason($tool));
    }

    // ---------------------------------------------------------------
    // contractStatuses() — all 6 contract-level states
    // ---------------------------------------------------------------

    public function test_contract_status_not_started_when_no_required_tool_has_ever_run(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$tool]));

        $this->assertSame('not_started', $states[$contract->id]['status']);
        $this->assertSame(0, $states[$contract->id]['succeeded_count']);
        $this->assertSame(1, $states[$contract->id]['not_started_count']);
        $this->assertSame(1, $states[$contract->id]['required_count']);
    }

    public function test_contract_status_completed_when_every_required_tool_succeeded(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$tool]));

        $this->assertSame('completed', $states[$contract->id]['status']);
        $this->assertSame(1, $states[$contract->id]['succeeded_count']);
    }

    public function test_contract_status_partially_completed_when_some_but_not_all_required_tools_succeeded(): void
    {
        $toolA = $this->makeTool('slither', 'Slither');
        $toolB = $this->makeTool('mythril', 'Mythril');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        $this->makeContractRun($toolA, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        // $toolB never attempted.

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$toolA, $toolB]));

        $this->assertSame('partially_completed', $states[$contract->id]['status']);
        $this->assertSame(1, $states[$contract->id]['succeeded_count']);
        $this->assertSame(1, $states[$contract->id]['not_started_count']);
    }

    public function test_contract_status_running_takes_priority_even_with_other_succeeded_tools(): void
    {
        $toolA = $this->makeTool('slither', 'Slither');
        $toolB = $this->makeTool('mythril', 'Mythril');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        $this->makeContractRun($toolA, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeContractRun($toolB, $dataset, $contract, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING);

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$toolA, $toolB]));

        $this->assertSame('running', $states[$contract->id]['status']);
        $this->assertSame('Mythril', $states[$contract->id]['running_tool_name']);
    }

    public function test_contract_status_queued_when_nothing_succeeded_or_running_but_something_is_pending(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        // createRun() alone leaves the contract-run at STATUS_PENDING —
        // exactly "queued" for this dashboard's own vocabulary.
        app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$tool]));

        $this->assertSame('queued', $states[$contract->id]['status']);
        $this->assertSame(1, $states[$contract->id]['queued_count']);
    }

    public function test_contract_status_failed_when_the_latest_row_for_a_required_tool_failed(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$tool]));

        $this->assertSame('failed', $states[$contract->id]['status']);
        $this->assertSame(1, $states[$contract->id]['failed_count']);
        $this->assertNotNull($states[$contract->id]['failed_run_id']);
    }

    public function test_contract_status_uses_only_the_latest_row_per_tool_not_a_stale_earlier_one(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);

        // First attempt failed...
        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);
        // ...retried and this time succeeded. Only the second (latest) row
        // may ever be counted — the contract must read as fully completed,
        // never "failed", once a later successful row exists.
        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);

        $states = $this->service()->contractStatuses(collect([$contract]), collect([$tool]));

        $this->assertSame('completed', $states[$contract->id]['status']);
        $this->assertSame(0, $states[$contract->id]['failed_count']);
    }

    // ---------------------------------------------------------------
    // datasetSummaries() — counts, percent, and all 5 dataset-level states
    // ---------------------------------------------------------------

    public function test_dataset_summary_counts_and_percent_are_correct(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();

        $completed = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $completed, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);

        $failed = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $failed, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);

        $this->makeContract($dataset); // not started
        $this->makeContract($dataset); // not started

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        $this->assertSame(4, $summary['total_ready_contracts']);
        $this->assertSame(1, $summary['completed_contracts']);
        $this->assertSame(1, $summary['failed_contracts']);
        $this->assertSame(2, $summary['not_started_contracts']);
        $this->assertSame(25, $summary['percent']);
    }

    public function test_dataset_status_not_started_when_nothing_has_happened(): void
    {
        $dataset = $this->makeDataset();
        $this->makeContract($dataset);

        $summary = $this->service()->datasetSummary($dataset, collect([$this->makeTool('slither', 'Slither')]));

        $this->assertSame('not_started', $summary['status']);
    }

    public function test_dataset_status_completed_when_every_ready_contract_is_completed(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        $this->assertSame('completed', $summary['status']);
        $this->assertSame(100, $summary['percent']);
    }

    public function test_dataset_status_running_when_any_contract_is_running(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING);

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        $this->assertSame('running', $summary['status']);
    }

    public function test_dataset_status_partially_completed_when_some_but_not_all_contracts_completed(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();

        $done = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $done, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeContract($dataset); // still not started

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        $this->assertSame('partially_completed', $summary['status']);
    }

    public function test_dataset_status_partially_completed_even_with_failures_once_real_progress_exists(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();

        $done = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $done, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);

        $failed = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $failed, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        // Real completed progress exists, so this is reported as
        // partially_completed rather than failed — see
        // AnalysisDashboardService::classifyDatasetStatus()'s own
        // docblock for the reasoning.
        $this->assertSame('partially_completed', $summary['status']);
    }

    public function test_dataset_status_failed_when_only_failures_exist_and_nothing_ever_completed(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $dataset = $this->makeDataset();
        $contract = $this->makeContract($dataset);
        $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);

        $summary = $this->service()->datasetSummary($dataset, collect([$tool]));

        $this->assertSame('failed', $summary['status']);
    }

    public function test_dataset_summaries_is_n_plus_one_safe_across_multiple_datasets(): void
    {
        $tool = $this->makeTool('slither', 'Slither');
        $datasets = collect();

        for ($i = 0; $i < 4; $i++) {
            $dataset = $this->makeDataset();
            $contract = $this->makeContract($dataset);
            $this->makeContractRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
            $datasets->push($dataset);
        }

        \Illuminate\Support\Facades\DB::enableQueryLog();
        $summaries = $this->service()->datasetSummaries($datasets, collect([$tool]));
        $queryCount = count(\Illuminate\Support\Facades\DB::getQueryLog());
        \Illuminate\Support\Facades\DB::disableQueryLog();
        \Illuminate\Support\Facades\DB::flushQueryLog();

        $this->assertCount(4, $summaries);
        foreach ($datasets as $dataset) {
            $this->assertSame('completed', $summaries[$dataset->id]['status']);
        }
        // One query for the ready-contract id list, two more (via
        // latestToolRuns()'s own two-step technique) for their latest
        // per-tool status — never one query per dataset regardless of how
        // many datasets were passed in.
        $this->assertLessThanOrEqual(3, $queryCount);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeTool(string $key, string $name, bool $enabled = true, string $status = AnalysisTool::STATUS_AVAILABLE): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => $key, 'name' => $name, 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/'.$key, 'is_enabled' => $enabled,
            'last_checked_status' => $status, 'last_checked_version' => $name.' 1.0',
        ]);
    }

    private function makeDataset(): Dataset
    {
        return Dataset::create([
            'name' => 'Dashboard Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);
    }

    private function makeContract(Dataset $dataset): Contract
    {
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture'.$dataset->id.substr($address, -4),
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Source.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'.$address),
            'collected_at_utc' => now(),
        ]);
    }

    /**
     * Creates one AnalysisRun (via the real App\Services\Analysis\
     * AnalysisRunService, never a hand-built row) for ($tool, $contract)
     * and forces both the run and its single contract-run row to the given
     * terminal status — mirrors the exact pattern App\Tests\Feature\
     * AnalysisOperationsTest.php already uses for "already completed"
     * fixtures.
     */
    private function makeContractRun(AnalysisTool $tool, Dataset $dataset, Contract $contract, string $contractRunStatus, string $runStatus): AnalysisRun
    {
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );

        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update(['status' => $contractRunStatus]);
        $run->update(['status' => $runStatus, 'completed_at' => in_array($runStatus, [AnalysisRun::STATUS_RUNNING, AnalysisRun::STATUS_QUEUED], true) ? null : now()]);

        return $run->fresh();
    }
}
