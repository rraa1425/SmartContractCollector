<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 3: every failure_category
 * App\Jobs\Analysis\AnalyzeContractWithToolJob can produce — timeout,
 * invalid tool output, compiler incompatibility (never a fabricated
 * Finding), and a generic tool error. All exercised through the real job
 * pipeline via the fake command runner.
 */
class AnalysisRunFailureTest extends TestCase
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

    public function test_a_timed_out_tool_is_recorded_as_a_timeout_failure(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::timedOut());

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_TIMEOUT, $contractRun->failure_category);
    }

    public function test_invalid_non_json_output_produces_zero_findings_not_a_crash(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('not valid json at all {{{'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);
        $this->assertSame(0, $contractRun->findings_count);
    }

    public function test_a_command_not_found_tool_is_recorded_as_a_tool_error(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::commandNotFound());

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_TOOL_ERROR, $contractRun->failure_category);
    }

    public function test_a_compiler_incompatible_contract_is_skipped_never_a_finding(): void
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'compiler-test-'.uniqid(), 'name' => 'Compiler Test', 'source_name' => 'Unit Test',
            'taxonomy' => 'swc', 'status' => BenchmarkDataset::STATUS_READY,
        ]);
        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/old');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract Old {}');

        $contract = BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id,
            'external_id' => 'old',
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/old',
            'compiler_version' => '0.4.11',
        ]);

        $tool = $this->makeTool(['config' => ['supported_solc_min' => '0.6.0']]);

        // No result queued at all — the job must never even invoke the
        // runner for a compiler-incompatible contract.
        $runner = app(AnalysisCommandRunnerContract::class);

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SKIPPED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_COMPILER_INCOMPATIBLE, $contractRun->failure_category);
        $this->assertSame(0, $contractRun->findings_count);
        $this->assertEmpty($runner->calls);
        $this->assertDatabaseCount('tool_findings_raw', 0);
    }

    public function test_a_compatible_compiler_version_is_never_blocked(): void
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'compiler-ok-test-'.uniqid(), 'name' => 'Compiler OK Test', 'source_name' => 'Unit Test',
            'taxonomy' => 'swc', 'status' => BenchmarkDataset::STATUS_READY,
        ]);
        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/new');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract New {}');

        BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id,
            'external_id' => 'new',
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/new',
            'compiler_version' => '0.8.20',
        ]);

        $tool = $this->makeTool(['config' => ['supported_solc_min' => '0.6.0', 'supported_solc_max' => '0.8.30']]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeBenchmarkWithContract(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'failure-test-'.uniqid(), 'name' => 'Failure Test Benchmark', 'source_name' => 'Unit Test',
            'taxonomy' => 'swc', 'status' => BenchmarkDataset::STATUS_READY,
        ]);
        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/c1');
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract C1 {}');

        BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id,
            'external_id' => 'c1',
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/c1',
        ]);

        return $benchmark;
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'failure-test-tool-'.uniqid(),
            'name' => 'Failure Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/failure-test-tool',
            'is_enabled' => true,
        ], $overrides));
    }
}
