<?php

namespace Tests\Feature;

use App\Exceptions\Analysis\AnalysisRunException;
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
 * Covers App\Services\Analysis\AnalysisRunService — the shared run
 * orchestration engine used by both benchmark validation (Phase 2 batch 2)
 * and, later, Phase 1 dataset audits (Phase 2 batch 3).
 */
class AnalysisRunServiceTest extends TestCase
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

    public function test_creating_a_run_for_a_disabled_tool_is_rejected(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool(['is_enabled' => false]);

        $this->expectException(AnalysisRunException::class);
        app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
    }

    public function test_a_second_active_run_for_the_same_tool_and_target_is_rejected(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]', 0, 999999));
        // First run stays "queued" (never dispatched), so it is still active.
        app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);

        $this->expectException(AnalysisRunException::class);
        app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
    }

    public function test_a_run_can_be_created_again_once_the_previous_one_is_terminal(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $first = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($first);

        $this->assertNotSame(AnalysisRun::STATUS_QUEUED, $first->fresh()->status);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $second = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);

        $this->assertNotSame($first->id, $second->id);
    }

    public function test_cancelling_a_queued_run_marks_pending_contract_runs_cancelled(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->cancel($run);

        $this->assertSame(AnalysisRun::STATUS_CANCELLED, $run->fresh()->status);
        $this->assertDatabaseHas('analysis_contract_runs', [
            'analysis_run_id' => $run->id,
            'status' => AnalysisContractRun::STATUS_CANCELLED,
        ]);
    }

    public function test_a_terminal_run_cannot_be_cancelled(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->expectException(AnalysisRunException::class);
        app(AnalysisRunService::class)->cancel($run->fresh());
    }

    public function test_retry_failed_resets_only_failed_contract_runs_and_redispatches(): void
    {
        $benchmark = $this->makeBenchmark();
        $this->makeBenchmarkContract($benchmark, 'ok');
        $this->makeBenchmarkContract($benchmark, 'bad');
        $tool = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $runner->queueResult(FakeAnalysisCommandRunner::failed('', 'boom'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->assertSame(AnalysisRun::STATUS_COMPLETED_WITH_FAILURES, $run->fresh()->status);

        $runner->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        app(AnalysisRunService::class)->retryFailed($run->fresh());

        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $run->fresh()->status);
        $this->assertSame(0, AnalysisContractRun::where('analysis_run_id', $run->id)->where('status', AnalysisContractRun::STATUS_FAILED)->count());
    }

    public function test_retry_failed_throws_when_there_is_nothing_to_retry(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $this->expectException(AnalysisRunException::class);
        app(AnalysisRunService::class)->retryFailed($run->fresh());
    }

    public function test_a_run_requires_exactly_one_target(): void
    {
        $tool = $this->makeTool();

        $this->expectException(AnalysisRunException::class);
        app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, null, null);
    }

    public function test_findings_never_duplicate_across_a_retry(): void
    {
        $benchmark = $this->makeBenchmarkWithOneContract();
        $tool = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::failed('', 'boom'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $runner->queueResult(FakeAnalysisCommandRunner::ok(json_encode([['category' => 'SWC-107']])));
        app(AnalysisRunService::class)->retryFailed($run->fresh());

        $this->assertSame(1, \App\Models\ToolFindingRaw::where('analysis_tool_id', $tool->id)->count());
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeBenchmark(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'run-service-test-'.uniqid(),
            'name' => 'Run Service Test Benchmark',
            'source_name' => 'Unit Test',
            'taxonomy' => 'swc',
            'status' => BenchmarkDataset::STATUS_READY,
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

    private function makeBenchmarkWithOneContract(): BenchmarkDataset
    {
        $benchmark = $this->makeBenchmark();
        $this->makeBenchmarkContract($benchmark, 'c1');

        return $benchmark;
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'run-service-tool-'.uniqid(),
            'name' => 'Run Service Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/run-service-tool',
            'is_enabled' => true,
        ], $overrides));
    }
}
