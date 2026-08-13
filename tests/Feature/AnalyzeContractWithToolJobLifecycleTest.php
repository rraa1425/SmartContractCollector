<?php

namespace Tests\Feature;

use App\Jobs\Analysis\AnalyzeContractWithToolJob;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisCommandResult;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;
use Throwable;

/**
 * Covers the job-lifecycle fix for the known verified failure: several
 * analysis_contract_runs records stuck at status=running, and a freshly
 * dispatched AnalyzeContractWithToolJob for one of them appearing as DONE
 * while changing nothing (handle() silently returned for a non-pending
 * row). Every test here exercises the real job class directly (never
 * Queue::fake()) — QUEUE_CONNECTION=sync in phpunit.xml means a plain
 * ::dispatch() call runs handle() synchronously in-process and, per
 * Illuminate\Queue\SyncQueue::handleException(), rethrows any exception
 * after first calling the job's own failed() — exactly what lets these
 * tests assert both "Laravel can observe the failure" and the resulting
 * database state in one place.
 */
class AnalyzeContractWithToolJobLifecycleTest extends TestCase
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

    public function test_a_pending_run_starts_and_completes_normally(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_PENDING, $contractRun->status);

        app(AnalysisRunService::class)->dispatch($run);

        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->fresh()->status);
    }

    public function test_a_missing_analysis_contract_run_does_not_produce_silent_false_success(): void
    {
        $missingId = 999_999_999;
        $this->assertNull(AnalysisContractRun::find($missingId));

        $caught = null;

        try {
            AnalyzeContractWithToolJob::dispatch($missingId);
        } catch (Throwable $e) {
            $caught = $e;
        }

        // Never a silent, reported "success" — Laravel must be able to see
        // this attempt actually failed.
        $this->assertNotNull($caught);
        $this->assertStringContainsString((string) $missingId, $caught->getMessage());
    }

    public function test_an_already_running_contract_run_refuses_to_restart_and_does_not_produce_silent_false_success(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();

        // Simulate another (still-running, or previously stuck) execution
        // that already transitioned this exact row — never something this
        // fresh dispatch performed itself.
        $startedAt = now()->subMinutes(2);
        $contractRun->update(['status' => AnalysisContractRun::STATUS_RUNNING, 'started_at' => $startedAt]);

        $caught = null;

        try {
            AnalyzeContractWithToolJob::dispatch($contractRun->id);
        } catch (Throwable $e) {
            $caught = $e;
        }

        $this->assertNotNull($caught, 'A job hitting an already-running row must not silently report success.');

        $fresh = $contractRun->fresh();
        // Never falsely overwritten in either direction by this rejected
        // attempt — the row is left exactly as some other execution left
        // it, for App\Services\Analysis\StaleAnalysisContractRunRecovery
        // to deal with once it is genuinely stale.
        $this->assertSame(AnalysisContractRun::STATUS_RUNNING, $fresh->status);
        $this->assertSame($startedAt->toDateTimeString(), $fresh->started_at->toDateTimeString());
    }

    public function test_lock_contention_releases_the_job_without_exhausting_attempts_or_processing_it(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();

        $job = new AnalyzeContractWithToolJob($contractRun->id);
        $this->assertSame(3, $job->tries, 'tries must be raised above 1 so a lost lock race gets room to resolve.');

        $middleware = $job->middleware()[0];
        // Finite (never 0/forever) and a real, non-zero release delay —
        // exactly the two settings whose absence previously turned lock
        // contention into an immediate MaxAttemptsExceededException.
        $this->assertSame((int) config('analysis.contract_run_lock_expiry_seconds'), $middleware->expiresAfter);
        $this->assertGreaterThan(0, $middleware->expiresAfter);
        $this->assertSame((int) config('analysis.contract_run_lock_release_delay_seconds'), $middleware->releaseAfter);
        $this->assertGreaterThan(0, $middleware->releaseAfter);

        $lockKey = $middleware->getLockKey($job);
        $heldLock = Cache::lock($lockKey, 60);
        $this->assertTrue($heldLock->get(), 'Test setup must itself be able to acquire the lock first.');

        try {
            // Another execution already holds the lock — this attempt must
            // be gracefully released, never throw, and never touch the row.
            AnalyzeContractWithToolJob::dispatch($contractRun->id);

            $this->assertSame(AnalysisContractRun::STATUS_PENDING, $contractRun->fresh()->status);
        } finally {
            $heldLock->release();
        }

        // Once the lock is free again, a normal attempt processes the row
        // exactly as usual.
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));
        AnalyzeContractWithToolJob::dispatch($contractRun->id);
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->fresh()->status);
    }

    public function test_an_unexpected_exception_records_failure_and_remains_visible_to_laravel(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();

        // A genuinely unexpected failure — not a soft timeout/tool-error
        // result, but the runner itself throwing (e.g. a real PHP-level
        // process/environment error).
        $this->app->instance(AnalysisCommandRunnerContract::class, new class implements AnalysisCommandRunnerContract
        {
            public function run(array $command, string $workingDirectory, array $env, float $timeoutSeconds): AnalysisCommandResult
            {
                throw new \RuntimeException('boom: simulated unexpected runner failure');
            }
        });

        $caught = null;

        try {
            AnalyzeContractWithToolJob::dispatch($contractRun->id);
        } catch (Throwable $e) {
            $caught = $e;
        }

        // The original exception must survive unmodified, all the way out
        // to Laravel — never masked by a secondary database error.
        $this->assertNotNull($caught);
        $this->assertSame('boom: simulated unexpected runner failure', $caught->getMessage());

        $fresh = $contractRun->fresh();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $fresh->status);
        $this->assertSame(AnalysisContractRun::FAILURE_UNEXPECTED_ERROR, $fresh->failure_category);
        $this->assertStringContainsString('boom', (string) $fresh->stderr_excerpt);
        $this->assertNotNull($fresh->completed_at);
    }

    public function test_failed_does_not_overwrite_a_run_another_worker_already_completed(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        app(AnalysisRunService::class)->dispatch($run);

        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->fresh()->status);

        // A late/duplicate failed() call for a job whose attempts were
        // exhausted well after another execution already finished this
        // exact row successfully — must never clobber that real result.
        (new AnalyzeContractWithToolJob($contractRun->id))->failed(new \RuntimeException('late failure signal'));

        $fresh = $contractRun->fresh();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $fresh->status);
        $this->assertNull($fresh->failure_category);
    }

    public function test_a_successful_batched_execution_reduces_pending_jobs_to_zero(): void
    {
        $benchmark = $this->makeBenchmarkWithContract();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $batch = DB::table('job_batches')->where('name', 'analysis-run-'.$run->id)->first();

        $this->assertNotNull($batch);
        $this->assertSame(1, (int) $batch->total_jobs);
        $this->assertSame(0, (int) $batch->pending_jobs);
        $this->assertSame(0, (int) $batch->failed_jobs);
        $this->assertNotNull($batch->finished_at);
    }

    // NOTE: a batched job that throws (as opposed to a normal, soft
    // tool-level failure recorded via finishAsFailed()) was deliberately
    // NOT added as a Bus::batch()-driven test here. Under phpunit.xml's
    // QUEUE_CONNECTION=sync, a batched job's exception unwinds back
    // through Illuminate\Bus\DatabaseBatchRepository's own bookkeeping
    // transaction and rolls it back before it can be asserted on — a
    // sync-queue-only interaction between allowFailures() and the sync
    // driver, not something a real queue worker (database/redis) exhibits
    // and not a defect in this job. The exact same scenario is instead
    // covered unambiguously via a plain (non-batched) dispatch in
    // test_an_unexpected_exception_records_failure_and_remains_visible_to_laravel
    // above, and the specific behavior the original bug report described
    // (a batch stuck at pending_jobs=1) is directly verified by the
    // success-path test above reaching pending_jobs=0.

    // ---------------------------------------------------------------
    // Helpers (same convention as tests/Feature/AnalysisRunFailureTest.php)
    // ---------------------------------------------------------------

    private function makeBenchmarkWithContract(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'lifecycle-test-'.uniqid(), 'name' => 'Lifecycle Test Benchmark', 'source_name' => 'Unit Test',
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
            'key' => 'lifecycle-test-tool-'.uniqid(),
            'name' => 'Lifecycle Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/lifecycle-test-tool',
            'is_enabled' => true,
        ], $overrides));
    }
}
