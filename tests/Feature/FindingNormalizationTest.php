<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\TaxonomyMapping;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\FindingNormalizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 4: App\Services\Analysis\FindingNormalizationService
 * — mapped vs. unmapped findings, severity normalization, location
 * extraction, deterministic fingerprinting (dedup), and that a benchmark
 * validation run is never normalized (a documented batch 2 decision).
 */
class FindingNormalizationTest extends TestCase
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

    public function test_a_mapped_raw_category_produces_a_mapped_finding(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'default_severity' => 'high', 'is_active' => true,
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'reentrancy-eth', 'severity' => 'High', 'message' => 'found', 'location' => ['file' => 'C.sol', 'line' => 12]],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $finding = NormalizedFinding::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(NormalizedFinding::STATUS_MAPPED, $finding->status);
        $this->assertSame('swc', $finding->taxonomy);
        $this->assertSame('SWC-107', $finding->category_code);
        $this->assertSame(NormalizedFinding::SEVERITY_HIGH, $finding->severity);
        $this->assertSame('C.sol', $finding->file_path);
        $this->assertSame(12, $finding->line_start);
    }

    public function test_an_unmapped_raw_category_is_recorded_never_dropped(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();
        // Deliberately no TaxonomyMapping row created.

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'some-unrecognized-check', 'severity' => 'Medium', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $finding = NormalizedFinding::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(NormalizedFinding::STATUS_UNMAPPED, $finding->status);
        // The tool's own raw category is preserved verbatim, never fabricated.
        $this->assertSame('some-unrecognized-check', $finding->category_code);
    }

    public function test_severity_is_never_fabricated_for_an_unrecognized_string(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'x', 'severity' => 'SuperExtremeDanger', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $finding = NormalizedFinding::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(NormalizedFinding::SEVERITY_UNKNOWN, $finding->severity);
    }

    public function test_a_missing_severity_falls_back_to_the_mapping_default(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'cat-x', 'taxonomy' => 'swc',
            'category_code' => 'SWC-999', 'category_name' => 'X', 'default_severity' => 'low', 'is_active' => true,
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'cat-x', 'message' => 'found'], // no severity key at all
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $finding = NormalizedFinding::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(NormalizedFinding::SEVERITY_LOW, $finding->severity);
    }

    public function test_a_raw_category_mapped_to_both_taxonomies_produces_two_rows(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);
        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'reentrancy-eth', 'taxonomy' => 'dasp',
            'category_code' => 'DASP-1', 'category_name' => 'Reentrancy', 'is_active' => true,
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'reentrancy-eth', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->assertSame(2, NormalizedFinding::where('contract_id', $contract->id)->count());
        $this->assertDatabaseHas('normalized_findings', ['contract_id' => $contract->id, 'taxonomy' => 'swc', 'category_code' => 'SWC-107']);
        $this->assertDatabaseHas('normalized_findings', ['contract_id' => $contract->id, 'taxonomy' => 'dasp', 'category_code' => 'DASP-1']);
    }

    public function test_an_inactive_mapping_is_never_used(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        TaxonomyMapping::create([
            'analysis_tool_id' => $tool->id, 'raw_category' => 'cat-y', 'taxonomy' => 'swc',
            'category_code' => 'SWC-1', 'category_name' => 'Y', 'is_active' => false,
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'cat-y', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $finding = NormalizedFinding::where('contract_id', $contract->id)->firstOrFail();
        $this->assertSame(NormalizedFinding::STATUS_UNMAPPED, $finding->status);
    }

    public function test_duplicate_findings_are_never_normalized_twice(): void
    {
        [$dataset, $contract] = $this->makeDatasetWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'cat-z', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_FULL_AUDIT, $dataset, null, null);
        app(AnalysisRunService::class)->dispatch($run);

        $before = NormalizedFinding::count();

        // Re-running normalization for the same, already-finalized run must
        // never duplicate rows (insertOrIgnore + the unique constraint).
        app(FindingNormalizationService::class)->normalizeForRun($run->fresh());

        $this->assertSame($before, NormalizedFinding::count());
    }

    public function test_a_benchmark_run_is_never_normalized(): void
    {
        $benchmark = \App\Models\BenchmarkDataset::create([
            'key' => 'norm-test-'.uniqid(), 'name' => 'Norm Test', 'source_name' => 'Unit Test',
            'taxonomy' => 'swc', 'status' => \App\Models\BenchmarkDataset::STATUS_READY,
        ]);
        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/c1');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract C1 {}');

        \App\Models\BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id, 'external_id' => 'c1',
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/c1',
        ]);

        $tool = $this->makeTool();
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok(json_encode([
            ['category' => 'cat-a', 'message' => 'found'],
        ])));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->assertDatabaseCount('normalized_findings', 0);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return array{0: Dataset, 1: Contract}
     */
    private function makeDatasetWithContract(): array
    {
        $dataset = Dataset::create([
            'name' => 'Normalization Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->makeDatasetWithContract();
        }

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.str_repeat('c', 40);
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
            'key' => 'normalization-test-tool-'.uniqid(),
            'name' => 'Normalization Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/normalization-test-tool',
            'is_enabled' => true,
        ]);
    }
}
