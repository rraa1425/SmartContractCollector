<?php

namespace Tests\Feature;

use App\Jobs\Analysis\AnalyzeContractWithToolJob;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\StaleAnalysisContractRunRecovery;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Services\Analysis\StaleAnalysisContractRunRecovery — the
 * explicit, admin-triggered backstop for an analysis_contract_runs row
 * genuinely stuck at status=running (see that class's own docblock).
 * Never exercised through a real queue worker or Queue::fake(); every
 * test either builds fixtures directly (bypassing the job, to precisely
 * control staleness/age) or drives the real synchronous job pipeline
 * (QUEUE_CONNECTION=sync in phpunit.xml) so recovery's own re-dispatch is
 * proven to actually reach a terminal state, not just flip a status.
 */
class StaleAnalysisContractRunRecoveryTest extends TestCase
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

    public function test_a_fresh_running_run_cannot_be_recovered(): void
    {
        [$run, $contractRun] = $this->makeRunningContractRun(now());

        $result = app(StaleAnalysisContractRunRecovery::class)->recoverStale();

        $this->assertSame([], $result['recovered']);
        $this->assertSame(AnalysisContractRun::STATUS_RUNNING, $contractRun->fresh()->status);
    }

    public function test_a_stale_running_run_can_be_recovered_exactly_once(): void
    {
        $staleSince = now()->subSeconds((int) config('analysis.stale_running_threshold_seconds') + 120);
        [$run, $contractRun] = $this->makeRunningContractRun($staleSince);

        // Queued before recovery: recoverStale() re-dispatches through the
        // real synchronous pipeline, so by the time it returns the
        // recovered row has already been fully reprocessed to a terminal
        // status, not merely flipped back to pending.
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $result = app(StaleAnalysisContractRunRecovery::class)->recoverStale();

        $this->assertSame([$contractRun->id], $result['recovered']);
        $this->assertSame([$run->id], $result['runs_resumed']);
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->fresh()->status);

        // Recovered exactly once: a second call finds nothing left to
        // recover (the row is terminal, not running, anymore).
        $second = app(StaleAnalysisContractRunRecovery::class)->recoverStale();
        $this->assertSame([], $second['recovered']);
    }

    public function test_concurrent_claim_attempts_on_the_same_stale_row_cannot_both_succeed(): void
    {
        $staleSince = now()->subSeconds((int) config('analysis.stale_running_threshold_seconds') + 120);
        [, $contractRun] = $this->makeRunningContractRun($staleSince);

        // A single PHPUnit process cannot truly run two workers at once,
        // so this isolates and proves the exact atomic primitive
        // StaleAnalysisContractRunRecovery::recoverStale() relies on for
        // "recovered exactly once" under real concurrency: the identical
        // conditional UPDATE ... WHERE status='running' AND started_at<=
        // cutoff that method itself issues. Two callers racing to run this
        // same statement against the same row can never both affect a
        // row — only whichever commits first still matches the WHERE
        // clause. (End-to-end sequential idempotency across two full
        // recoverStale() calls is separately covered by
        // test_a_stale_running_run_can_be_recovered_exactly_once.)
        $cutoff = now()->subSeconds((int) config('analysis.stale_running_threshold_seconds'));

        $firstAffected = AnalysisContractRun::query()
            ->where('id', $contractRun->id)
            ->where('status', AnalysisContractRun::STATUS_RUNNING)
            ->where('started_at', '<=', $cutoff)
            ->update(['status' => AnalysisContractRun::STATUS_PENDING, 'started_at' => null, 'failure_category' => null]);

        $secondAffected = AnalysisContractRun::query()
            ->where('id', $contractRun->id)
            ->where('status', AnalysisContractRun::STATUS_RUNNING)
            ->where('started_at', '<=', $cutoff)
            ->update(['status' => AnalysisContractRun::STATUS_PENDING, 'started_at' => null, 'failure_category' => null]);

        $this->assertSame(1, $firstAffected, 'The first concurrent claim must win.');
        $this->assertSame(0, $secondAffected, 'The second concurrent claim must never also succeed.');
    }

    public function test_a_stale_row_with_an_active_queued_job_is_skipped(): void
    {
        $staleSince = now()->subSeconds((int) config('analysis.stale_running_threshold_seconds') + 120);
        [, $contractRun] = $this->makeRunningContractRun($staleSince);

        // A real (still queued/reserved) job row genuinely exists for this
        // exact contract-run — recovery must never take it over.
        DB::table('jobs')->insert([
            'queue' => 'default',
            'payload' => json_encode(['data' => ['command' => serialize(new AnalyzeContractWithToolJob($contractRun->id))]]),
            'attempts' => 0,
            'reserved_at' => null,
            'available_at' => now()->getTimestamp(),
            'created_at' => now()->getTimestamp(),
        ]);

        $result = app(StaleAnalysisContractRunRecovery::class)->recoverStale();

        $this->assertSame([], $result['recovered']);
        $this->assertSame([$contractRun->id], $result['skipped_active']);
        $this->assertSame(AnalysisContractRun::STATUS_RUNNING, $contractRun->fresh()->status);
    }

    public function test_a_stale_contract_run_whose_parent_run_was_cancelled_is_recovered_to_cancelled_not_pending(): void
    {
        $staleSince = now()->subSeconds((int) config('analysis.stale_running_threshold_seconds') + 120);
        [$run, $contractRun] = $this->makeRunningContractRun($staleSince);

        // AnalysisRunService::cancel() only ever cancels still-pending
        // contract-runs by design (an already-running tool invocation
        // cannot itself be interrupted) — the run itself is cancelled here
        // directly to simulate exactly that state, without touching the
        // running row it deliberately leaves alone.
        $run->update(['status' => AnalysisRun::STATUS_CANCELLED]);

        $result = app(StaleAnalysisContractRunRecovery::class)->recoverStale();

        $this->assertSame([], $result['recovered']);
        $this->assertSame([$contractRun->id], $result['cancelled']);
        $this->assertSame(AnalysisContractRun::STATUS_CANCELLED, $contractRun->fresh()->status);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Builds one real AnalysisRun + AnalysisContractRun pair (via the real
     * AnalysisRunService, so foreign keys/config_snapshot are all
     * genuine), then directly forces the contract-run to status=running
     * with a controllable started_at — bypassing the job itself so each
     * test can precisely control how "stale" the row is, independent of
     * how long a real dispatch happens to take.
     *
     * @return array{0: AnalysisRun, 1: AnalysisContractRun}
     */
    private function makeRunningContractRun(\Illuminate\Support\Carbon $startedAt): array
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'recovery-test-'.uniqid(), 'name' => 'Recovery Test Benchmark', 'source_name' => 'Unit Test',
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

        $tool = AnalysisTool::create([
            'key' => 'recovery-test-tool-'.uniqid(),
            'name' => 'Recovery Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/recovery-test-tool',
            'is_enabled' => true,
        ]);

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();

        $contractRun->update(['status' => AnalysisContractRun::STATUS_RUNNING, 'started_at' => $startedAt]);
        // AnalysisRunService::createRun() leaves the run itself at
        // "queued" (dispatch() is a separate, explicit step never called
        // here) — forced to "running" too, matching what a real dispatch
        // would already have set before a job ever got stuck.
        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => $startedAt]);

        return [$run->fresh(), $contractRun->fresh()];
    }
}
