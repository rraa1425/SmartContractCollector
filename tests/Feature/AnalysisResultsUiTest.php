<?php

namespace Tests\Feature;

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

        $response = $this->get(route('analysis-results.index'));

        $response->assertOk();
        $response->assertSee('SWC-107');
    }

    public function test_filtering_by_category_code_works(): void
    {
        $this->seedOneMappedFinding();

        $response = $this->get(route('analysis-results.index', ['category_code' => 'SWC-107']));
        $response->assertOk();
        $response->assertSee('SWC-107');

        $response = $this->get(route('analysis-results.index', ['category_code' => 'SWC-999']));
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
        $this->get(route('analysis-results.index'))->assertOk();
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // A small, fixed number of queries (findings + eager loads +
        // pagination count) — never one per finding row.
        $this->assertLessThan(10, $queryCount);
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
}
