<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisRunService;
use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerProcessDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\FakeQueueWorkerCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Http\Controllers\AnalysisRunController::status() — the
 * read-only JSON snapshot the "حالة التحليل" page (analysis-runs/
 * show.blade.php) polls every 3 seconds while a run is queued/running — plus
 * a couple of render-only checks (below) proving that same page's new
 * queued/running live-status card (added alongside status()) itself renders
 * without a Blade error, since AnalysisRunShowTest.php only ever exercises
 * a terminal (completed/failed) run.
 *
 * Every run here is created via AnalysisRunService::createRun() only —
 * never ->dispatch() — so it stays exactly at status=queued without a real
 * (or faked) job ever running; running/terminal states are reached by
 * updating the model directly, the same "drive the state by hand" approach
 * already used to isolate this controller from the job pipeline's own
 * behavior (covered separately by SlitherAdapterTest.php /
 * AnalysisRunServiceTest.php).
 */
class AnalysisRunStatusTest extends TestCase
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

    public function test_a_queued_response_returns_the_current_status_and_queued_timestamp(): void
    {
        $run = $this->createQueuedRun();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJson([
            'status' => 'queued',
            'status_label' => __('app.dataset_analysis_status_queued'),
            'started_at' => null,
            'completed_at' => null,
        ]);
        $response->assertJsonPath('queued_at', $run->fresh()->created_at->toIso8601String());
    }

    public function test_a_running_response_returns_the_started_timestamp(): void
    {
        $run = $this->createQueuedRun();
        $startedAt = now();
        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => $startedAt]);

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJson([
            'status' => 'running',
            'status_label' => __('app.dataset_analysis_status_running'),
        ]);
        $response->assertJsonPath('started_at', $startedAt->toIso8601String());
    }

    /**
     * @return array<string, array{0: string}>
     */
    public static function terminalStatusProvider(): array
    {
        return [
            'completed' => [AnalysisRun::STATUS_COMPLETED],
            'completed_with_failures' => [AnalysisRun::STATUS_COMPLETED_WITH_FAILURES],
            'failed' => [AnalysisRun::STATUS_FAILED],
            'cancelled' => [AnalysisRun::STATUS_CANCELLED],
        ];
    }

    #[DataProvider('terminalStatusProvider')]
    public function test_a_terminal_status_is_recognized_correctly(string $status): void
    {
        $run = $this->createQueuedRun();
        $completedAt = now();
        $run->update([
            'status' => $status,
            'started_at' => now()->subSeconds(5),
            'completed_at' => $completedAt,
        ]);

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJson([
            'status' => $status,
            'status_label' => __('app.dataset_analysis_status_'.$status),
        ]);
        $response->assertJsonPath('completed_at', $completedAt->toIso8601String());
        // A terminal run is never "waiting longer than usual" — that
        // warning only ever applies to status=queued.
        $response->assertJsonPath('long_wait_warning', false);
    }

    public function test_the_show_page_renders_the_live_status_card_while_queued(): void
    {
        $run = $this->createQueuedRun();

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_run_status_queued_message'));
        $response->assertSee(__('app.analysis_run_auto_refresh_notice'));
        $response->assertSee(route('analysis-runs.status', $run), false);
        // No fabricated numeric percentage inside the live-status card:
        // no percent label element, no percent-formatted progress fill.
        $response->assertDontSee('progress-percent-label', false);
        $response->assertDontSee('id="analysisRunPercentLabel"', false);
    }

    public function test_the_show_page_renders_the_live_status_card_while_running(): void
    {
        $run = $this->createQueuedRun();
        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => now()]);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_run_status_running_message', ['tool' => 'Slither']));
        $response->assertDontSee('progress-percent-label', false);
        $response->assertDontSee('id="analysisRunPercentLabel"', false);
    }

    public function test_a_guest_can_read_the_status_endpoint_same_as_the_public_show_page(): void
    {
        $run = $this->createQueuedRun();

        // No ->actingAs() anywhere in this test — viewing an AnalysisRun's
        // status is public in this project (same as GET /analysis-runs/
        // {run} and GET /analysis-results), so this endpoint enforces the
        // exact same (public-read) authorization as the page it feeds,
        // never anything looser (it exposes no field the show() page
        // doesn't already render) or stricter (starting a run stays
        // admin-gated — see ContractAnalysisTest.php).
        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
    }

    public function test_the_status_endpoint_returns_404_for_a_nonexistent_run(): void
    {
        $response = $this->getJson('/analysis-runs/999999/status');

        $response->assertNotFound();
    }

    public function test_polling_never_modifies_the_analysis_run(): void
    {
        $run = $this->createQueuedRun();
        $before = $run->fresh();

        $this->getJson(route('analysis-runs.status', $run))->assertOk();
        $this->getJson(route('analysis-runs.status', $run))->assertOk();

        $after = $run->fresh();

        $this->assertSame($before->status, $after->status);
        $this->assertEquals($before->updated_at, $after->updated_at);
        $this->assertEquals($before->started_at, $after->started_at);
        $this->assertEquals($before->completed_at, $after->completed_at);
    }

    public function test_the_response_never_claims_a_percentage_without_genuine_progress_data(): void
    {
        $run = $this->createQueuedRun();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonMissingPath('progress_percent');
        $response->assertJsonMissingPath('percent');
        $response->assertJsonMissingPath('percentage');
    }

    public function test_long_wait_warning_is_false_before_the_configured_threshold(): void
    {
        config(['analysis.queue_wait_warning_seconds' => 60]);

        $run = $this->createQueuedRun();
        $run->forceFill(['created_at' => now()->subSeconds(10)])->save();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonPath('long_wait_warning', false);
    }

    public function test_long_wait_warning_is_true_after_the_configured_threshold(): void
    {
        config(['analysis.queue_wait_warning_seconds' => 60]);

        $run = $this->createQueuedRun();
        $run->forceFill(['created_at' => now()->subSeconds(120)])->save();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonPath('long_wait_warning', true);
    }

    public function test_long_wait_warning_reports_a_running_queue_worker_when_one_is_detected(): void
    {
        config(['analysis.queue_wait_warning_seconds' => 60]);
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::ok('smartcontractcollector-worker RUNNING pid 123, uptime 0:05:00'));

        $run = $this->createQueuedRun();
        $run->forceFill(['created_at' => now()->subSeconds(120)])->save();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonPath('long_wait_warning', true);
        $response->assertJsonPath('worker_status', 'healthy');
    }

    public function test_long_wait_warning_reports_a_stopped_queue_worker_when_one_is_detected(): void
    {
        config(['analysis.queue_wait_warning_seconds' => 60]);
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::ok('smartcontractcollector-worker STOPPED Aug 11 09:00 AM'));

        $run = $this->createQueuedRun();
        $run->forceFill(['created_at' => now()->subSeconds(120)])->save();

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonPath('long_wait_warning', true);
        $response->assertJsonPath('worker_status', 'stopped');
    }

    public function test_worker_status_is_not_reported_once_the_run_is_running(): void
    {
        $this->fakeQueueWorkerStatus('linux', FakeQueueWorkerCommandRunner::ok('smartcontractcollector-worker RUNNING pid 123, uptime 0:05:00'));

        $run = $this->createQueuedRun();
        $run->update(['status' => AnalysisRun::STATUS_RUNNING, 'started_at' => now()]);

        $response = $this->getJson(route('analysis-runs.status', $run));

        $response->assertOk();
        $response->assertJsonPath('worker_status', null);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createQueuedRun(): AnalysisRun
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        return app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $contract->dataset, null, null, null, $contract
        );
    }

    /**
     * Same helper/technique as DashboardTest::fakeQueueWorkerStatus() —
     * binds a fake command runner so QueueWorkerUiStatusService::snapshot()
     * never spawns a real supervisorctl/schtasks process in this suite.
     */
    private function fakeQueueWorkerStatus(string $os, \App\Services\QueueWorkerCommandResult $result): void
    {
        config(['queue_worker_ui.os' => $os]);

        $fake = new FakeQueueWorkerCommandRunner();
        $fake->queueResult($result);
        $this->app->instance(QueueWorkerCommandRunnerContract::class, $fake);

        $this->app->instance(QueueWorkerProcessDetector::class, new class extends QueueWorkerProcessDetector
        {
            public function __construct()
            {
            }

            public function isWorkerRunningForProject(string $projectPath): bool
            {
                return false;
            }
        });
    }

    private function makeSlither(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Slither 0.11.6',
        ]);
    }

    private function makeEligibleContract(): Contract
    {
        $dataset = Dataset::create([
            'name' => 'Run Status Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Fixture.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Fixture.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'),
            'collected_at_utc' => now(),
        ]);
    }
}
