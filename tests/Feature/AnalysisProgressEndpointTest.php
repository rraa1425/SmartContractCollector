<?php

namespace Tests\Feature;

use App\Models\AnalysisBatch;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers the live "تقدم تحليل العقود" progress card's own read-only JSON
 * endpoint — App\Http\Controllers\Admin\AnalysisOperationsController::
 * progress() — and App\Services\Analysis\AnalysisDashboardService::
 * batchProgress(), the service method it's built on. Every fixture here
 * builds real analysis_runs/analysis_contract_runs rows through the same
 * App\Services\Analysis\AnalysisRunService pipeline every other analysis
 * test in this project uses (see AnalysisOperationsScopeTest.php's own
 * helpers), then stamps them onto a real App\Models\AnalysisBatch exactly
 * like AnalysisOperationsController::store() itself does — never a hand-
 * built status row.
 */
class AnalysisProgressEndpointTest extends TestCase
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

    public function test_progress_endpoint_rejects_non_admin_users(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->makeDataset();

        $response = $this->actingAs($member)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertForbidden();
    }

    public function test_progress_endpoint_rejects_a_nonexistent_dataset_id(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => 999999])
        );

        $response->assertStatus(422);
    }

    public function test_progress_endpoint_is_safe_for_a_dataset_with_no_operation_yet(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'active' => false,
            'terminal' => true,
            'status' => 'not_started',
            'total' => 0,
        ]);
    }

    public function test_progress_endpoint_reports_queued_state(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contract = $this->makeContract($dataset);

        // createRun() alone leaves the contract-run at STATUS_PENDING —
        // exactly "queued" for this endpoint's own vocabulary.
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );
        $this->makeBatch($dataset, [$run]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'active' => true,
            'terminal' => false,
            'status' => 'queued',
            'percent' => 0,
            'total' => 1,
            'queued' => 1,
            'running' => 0,
        ]);
    }

    public function test_progress_endpoint_reports_running_state_with_current_tool(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither', 'Slither');
        $contract = $this->makeContract($dataset);

        $run = $this->makeRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING);
        $this->makeBatch($dataset, [$run]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'active' => true,
            'terminal' => false,
            'status' => 'running',
            'running' => 1,
            'current_tool' => 'Slither',
        ]);
    }

    public function test_progress_endpoint_reports_completed_state_at_100_percent(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contractA = $this->makeContract($dataset);
        $contractB = $this->makeContract($dataset);

        $runA = $this->makeRun($tool, $dataset, $contractA, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $runB = $this->makeRun($tool, $dataset, $contractB, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeBatch($dataset, [$runA, $runB]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'active' => false,
            'terminal' => true,
            'status' => 'completed',
            'percent' => 100,
            'total' => 2,
            'completed' => 2,
            'failed' => 0,
            'remaining' => 0,
        ]);
    }

    public function test_progress_endpoint_reports_partially_completed_with_failures(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contractA = $this->makeContract($dataset);
        $contractB = $this->makeContract($dataset);
        $contractC = $this->makeContract($dataset);

        $runA = $this->makeRun($tool, $dataset, $contractA, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $runB = $this->makeRun($tool, $dataset, $contractB, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);
        $runC = $this->makeRun($tool, $dataset, $contractC, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeBatch($dataset, [$runA, $runB, $runC]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'active' => false,
            'terminal' => true,
            'status' => 'partially_completed',
            'total' => 3,
            'completed' => 2,
            'failed' => 1,
            'remaining' => 0,
        ]);
        $this->assertSame(100, $response->json('percent')); // fully processed, just not all successful
    }

    public function test_progress_endpoint_reports_failed_when_every_run_failed(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contract = $this->makeContract($dataset);

        $run = $this->makeRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);
        $this->makeBatch($dataset, [$run]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'status' => 'failed',
            'completed' => 0,
            'failed' => 1,
        ]);
    }

    public function test_progress_is_scoped_to_the_latest_batch_not_combined_with_older_history(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');

        // An older, fully completed operation...
        $oldContract = $this->makeContract($dataset);
        $oldRun = $this->makeRun($tool, $dataset, $oldContract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeBatch($dataset, [$oldRun]);

        // ...then a brand-new one that just started (still queued).
        $newContract = $this->makeContract($dataset);
        $newRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $newContract
        );
        $this->makeBatch($dataset, [$newRun]);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        // Only the newest batch's own 1 run — never 2 (the older batch's
        // already-completed run must not be folded in).
        $response->assertJson([
            'status' => 'queued',
            'total' => 1,
            'completed' => 0,
        ]);
    }

    public function test_progress_excludes_an_unrelated_run_for_the_same_dataset_that_was_never_batched(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');

        $batchedContract = $this->makeContract($dataset);
        $batchedRun = $this->makeRun($tool, $dataset, $batchedContract, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $this->makeBatch($dataset, [$batchedRun]);

        // A second, completely unrelated run for the same dataset that was
        // never grouped into any batch (analysis_batch_id stays null) —
        // must never be counted.
        $strayContract = $this->makeContract($dataset);
        app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $strayContract
        );

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson(['total' => 1, 'completed' => 1]);
    }

    public function test_progress_aggregates_multiple_tools_within_the_same_batch(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $toolA = $this->makeTool('slither', 'Slither');
        $toolB = $this->makeTool('mythril', 'Mythril');

        $contract1 = $this->makeContract($dataset);
        $contract2 = $this->makeContract($dataset);

        $runs = [
            $this->makeRun($toolA, $dataset, $contract1, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED),
            $this->makeRun($toolB, $dataset, $contract1, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED),
            $this->makeRun($toolA, $dataset, $contract2, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED),
            $this->makeRun($toolB, $dataset, $contract2, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING),
        ];
        $this->makeBatch($dataset, $runs);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJson([
            'status' => 'running',
            'total' => 4,
            'completed' => 2,
            'failed' => 1,
            'running' => 1,
        ]);
    }

    public function test_progress_endpoint_performs_no_writes(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contract = $this->makeContract($dataset);
        $run = $this->makeRun($tool, $dataset, $contract, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING);
        $this->makeBatch($dataset, [$run]);

        DB::enableQueryLog();
        $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id])
        )->assertOk();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        foreach ($queries as $query) {
            $sql = strtolower($query['query']);
            $this->assertStringNotContainsString('insert into', $sql);
            $this->assertStringNotContainsString('update ', $sql);
            $this->assertStringNotContainsString('delete from', $sql);
        }
    }

    public function test_analysis_operations_page_includes_the_progress_card_and_endpoint_url(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $tool = $this->makeTool('slither');
        $contract = $this->makeContract($dataset);
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );
        $this->makeBatch($dataset, [$run]);

        $response = $this->actingAs($admin)->get(
            route('admin.analysis-operations.index', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertSee(__('app.analysis_operations_progress_title'));
        $response->assertSee(
            route('admin.analysis-operations.progress', ['dataset_id' => $dataset->id]),
            false
        );
    }

    public function test_analysis_operations_page_shows_the_not_started_notice_before_any_operation(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();

        $response = $this->actingAs($admin)->get(
            route('admin.analysis-operations.index', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertSee(__('app.analysis_operations_progress_not_started_notice'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeTool(string $key, string $name = 'Tool'): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => $key, 'name' => $name, 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/'.$key, 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => $name.' 1.0',
        ]);
    }

    private function makeDataset(): Dataset
    {
        return Dataset::create([
            'name' => 'Progress Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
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
     * and forces both the run and its single contract-run row to the
     * given terminal/non-terminal status — same pattern already used by
     * AnalysisDashboardServiceTest.php.
     */
    private function makeRun(AnalysisTool $tool, Dataset $dataset, Contract $contract, string $contractRunStatus, string $runStatus): AnalysisRun
    {
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );

        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update(['status' => $contractRunStatus]);
        $run->update(['status' => $runStatus]);

        return $run->fresh();
    }

    /**
     * Groups the given already-created AnalysisRun rows into one
     * AnalysisBatch — exactly the same 2-step "create batch, then bulk
     * UPDATE analysis_runs.analysis_batch_id" pattern App\Http\
     * Controllers\Admin\AnalysisOperationsController::store() itself uses.
     *
     * @param  list<AnalysisRun>  $runs
     */
    private function makeBatch(Dataset $dataset, array $runs): AnalysisBatch
    {
        $batch = AnalysisBatch::create([
            'dataset_id' => $dataset->id,
            'runs_total' => count($runs),
            'config_snapshot' => [],
        ]);

        AnalysisRun::query()
            ->whereIn('id', array_map(fn (AnalysisRun $run) => $run->id, $runs))
            ->update(['analysis_batch_id' => $batch->id]);

        return $batch->fresh();
    }
}
