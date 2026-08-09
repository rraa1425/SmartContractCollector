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
 * Covers Phase 2 batch 3: resuming a run that has contract-runs still
 * `pending` (e.g. the queue worker died mid-batch, or DispatchAnalysisRunJob
 * never actually ran) — App\Services\Analysis\AnalysisRunService::
 * resumePending() must pick up exactly those pending rows, never restart
 * already-terminal ones.
 */
class AnalysisRunResumeTest extends TestCase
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

    public function test_resuming_a_stuck_run_processes_its_pending_contracts(): void
    {
        $benchmark = $this->makeBenchmark();
        $this->makeBenchmarkContract($benchmark, 'c1');
        $this->makeBenchmarkContract($benchmark, 'c2');
        $tool = $this->makeTool();

        // Simulate a run whose DispatchAnalysisRunJob never actually ran
        // (e.g. the worker died before picking it up): both contract-runs
        // are still "pending" and the run itself never left "queued".
        $run = AnalysisRun::create([
            'benchmark_dataset_id' => $benchmark->id, 'analysis_tool_id' => $tool->id,
            'run_type' => AnalysisRun::TYPE_BENCHMARK, 'status' => AnalysisRun::STATUS_QUEUED,
            'contracts_total' => 2, 'config_snapshot' => ['timeout_seconds' => 30],
        ]);

        foreach (BenchmarkContract::where('benchmark_dataset_id', $benchmark->id)->pluck('id') as $contractId) {
            AnalysisContractRun::create([
                'analysis_run_id' => $run->id, 'benchmark_contract_id' => $contractId,
                'status' => AnalysisContractRun::STATUS_PENDING, 'findings_count' => 0,
            ]);
        }

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        app(AnalysisRunService::class)->resumePending($run);

        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertSame(2, AnalysisContractRun::where('analysis_run_id', $run->id)->where('status', AnalysisContractRun::STATUS_SUCCEEDED)->count());
    }

    public function test_resuming_never_reruns_an_already_terminal_contract(): void
    {
        $benchmark = $this->makeBenchmark();
        $this->makeBenchmarkContract($benchmark, 'done');
        $this->makeBenchmarkContract($benchmark, 'still-pending');
        $tool = $this->makeTool();

        $run = AnalysisRun::create([
            'benchmark_dataset_id' => $benchmark->id, 'analysis_tool_id' => $tool->id,
            'run_type' => AnalysisRun::TYPE_BENCHMARK, 'status' => AnalysisRun::STATUS_RUNNING,
            'contracts_total' => 2, 'contracts_processed' => 1, 'contracts_succeeded' => 1,
            'config_snapshot' => ['timeout_seconds' => 30],
        ]);

        $doneContract = BenchmarkContract::where('external_id', 'done')->firstOrFail();
        $pendingContract = BenchmarkContract::where('external_id', 'still-pending')->firstOrFail();

        AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'benchmark_contract_id' => $doneContract->id,
            'status' => AnalysisContractRun::STATUS_SUCCEEDED, 'findings_count' => 0, 'completed_at' => now(),
        ]);
        AnalysisContractRun::create([
            'analysis_run_id' => $run->id, 'benchmark_contract_id' => $pendingContract->id,
            'status' => AnalysisContractRun::STATUS_PENDING, 'findings_count' => 0,
        ]);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        app(AnalysisRunService::class)->resumePending($run);

        // Only one call — the already-succeeded contract was never re-run.
        $this->assertCount(1, $runner->calls);
        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $run->fresh()->status);
    }

    public function test_resuming_a_run_with_nothing_pending_throws(): void
    {
        $benchmark = $this->makeBenchmark();
        $tool = $this->makeTool();

        $run = AnalysisRun::create([
            'benchmark_dataset_id' => $benchmark->id, 'analysis_tool_id' => $tool->id,
            'run_type' => AnalysisRun::TYPE_BENCHMARK, 'status' => AnalysisRun::STATUS_COMPLETED,
            'contracts_total' => 0, 'config_snapshot' => [],
        ]);

        $this->expectException(\App\Exceptions\Analysis\AnalysisRunException::class);
        app(AnalysisRunService::class)->resumePending($run);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeBenchmark(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'resume-test-'.uniqid(), 'name' => 'Resume Test Benchmark', 'source_name' => 'Unit Test',
            'taxonomy' => 'swc', 'status' => BenchmarkDataset::STATUS_READY,
        ]);

        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        return $benchmark;
    }

    private function makeBenchmarkContract(BenchmarkDataset $benchmark, string $externalId): BenchmarkContract
    {
        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/'.$externalId);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract '.$externalId.' {}');

        return BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id,
            'external_id' => $externalId,
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/'.$externalId,
        ]);
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'resume-test-tool-'.uniqid(),
            'name' => 'Resume Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/resume-test-tool',
            'is_enabled' => true,
        ]);
    }
}
