<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\TaxonomyMapping;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers the public "نتائج التحليل" page: listing, filtering, CSV/JSON
 * export, and that listing normalized findings never scales query count
 * with the number of findings (no N+1).
 */
class AnalysisResultsUiTest extends TestCase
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

        foreach (AnalysisRun::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/run_'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_the_page_lists_findings_publicly(): void
    {
        $this->seedOneMappedFinding();

        $response = $this->get(route('analysis-results.index', ['view' => 'findings']));

        $response->assertOk();
        $response->assertSee('SWC-107');
    }

    public function test_filtering_by_category_code_works(): void
    {
        $this->seedOneMappedFinding();

        $response = $this->get(route('analysis-results.index', ['view' => 'findings', 'category_code' => 'SWC-107']));
        $response->assertOk();
        $response->assertSee('SWC-107');

        $response = $this->get(route('analysis-results.index', ['view' => 'findings', 'category_code' => 'SWC-999']));
        $response->assertOk();
        $response->assertSee(__('app.analysis_results_no_findings'));
    }

    public function test_csv_export_contains_the_finding(): void
    {
        $this->seedOneMappedFinding();

        $response = $this->get(route('analysis-results.export-csv'));

        $response->assertOk();
        $this->assertStringContainsString('SWC-107', $response->getContent());
    }

    public function test_json_export_contains_the_finding(): void
    {
        $this->seedOneMappedFinding();

        $response = $this->get(route('analysis-results.export-json'));

        $response->assertOk();
        $payload = json_decode($response->getContent(), true);
        $this->assertSame('SWC-107', $payload[0]['category_code']);
    }

    public function test_contract_summary_is_the_default_view_and_links_to_the_unified_report(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $contract->update(['source_hash' => hash('sha256', 'current-source')]);

        foreach (['slither' => 'Slither', 'solhint' => 'Solhint'] as $key => $name) {
            $tool = $this->makeOperationalTool($key, $name);
            $run = AnalysisRun::create([
                'dataset_id' => $dataset->id,
                'analysis_tool_id' => $tool->id,
                'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
                'status' => AnalysisRun::STATUS_COMPLETED,
                'contracts_total' => 1,
                'contracts_processed' => 1,
                'contracts_succeeded' => 1,
                'findings_count' => 0,
                'config_snapshot' => [],
                'completed_at' => now(),
            ]);
            AnalysisContractRun::create([
                'analysis_run_id' => $run->id,
                'contract_id' => $contract->id,
                'source_fingerprint' => $contract->source_hash,
                'status' => AnalysisContractRun::STATUS_SUCCEEDED,
                'findings_count' => 0,
                'completed_at' => now(),
            ]);
        }

        $response = $this->get(route('analysis-results.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_results_tab_contracts'));
        $response->assertSee('2/2', false);
        $response->assertSee(__('app.analysis_results_contract_status_completed_no_findings'));
        $response->assertSee(route('contract-analysis-reports.show', $contract), false);
    }

    public function test_a_result_for_previous_source_is_marked_as_needing_reanalysis(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $contract->update(['source_hash' => hash('sha256', 'current-source')]);
        $tool = $this->makeOperationalTool('slither', 'Slither');
        $run = AnalysisRun::create([
            'dataset_id' => $dataset->id,
            'analysis_tool_id' => $tool->id,
            'run_type' => AnalysisRun::TYPE_FULL_AUDIT,
            'status' => AnalysisRun::STATUS_COMPLETED,
            'contracts_total' => 1,
            'contracts_processed' => 1,
            'contracts_succeeded' => 1,
            'findings_count' => 0,
            'config_snapshot' => [],
            'completed_at' => now(),
        ]);
        AnalysisContractRun::create([
            'analysis_run_id' => $run->id,
            'contract_id' => $contract->id,
            'source_fingerprint' => hash('sha256', 'previous-source'),
            'status' => AnalysisContractRun::STATUS_SUCCEEDED,
            'findings_count' => 0,
            'completed_at' => now(),
        ]);

        $response = $this->get(route('analysis-results.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_results_contract_status_needs_reanalysis'));
        $response->assertSee('0/1', false);
    }

    public function test_listing_findings_does_not_scale_queries_with_finding_count(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        $findings = [];
        for ($i = 0; $i < 20; $i++) {
            $findings[] = ['category' => 'cat-'.$i, 'message' => 'found '.$i];
        }

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode($findings)));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        DB::enableQueryLog();
        $this->get(route('analysis-results.index', ['view' => 'findings']))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // A small, fixed number of queries for the findings, summary cards,
        // filter options, eager loads, and pagination — never one per row.
        $this->assertLessThan(18, $queryCount);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function seedOneMappedFinding(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'reentrancy-eth', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);
    }

    /**
     * @return array{0: Dataset, 1: Contract}
     */
    private function makeDatasetWithContract(): array
    {
        $dataset = Dataset::create([
            'name' => 'Results UI Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDatasetWithContract();
        }

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.str_repeat('d', 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'compiler_version' => '0.8.20',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);

        return [$dataset, $contract];
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'results-ui-test-tool-'.uniqid(),
            'name' => 'Results UI Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/results-ui-test-tool',
            'is_enabled' => true,
        ]);
    }

    private function makeOperationalTool(string $key, string $name): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => $key,
            'name' => $name,
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => $key,
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_version' => '1.0.0',
        ]);
    }
}
