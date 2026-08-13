<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Covers the 4 execution scopes App\Http\Controllers\Admin\
 * AnalysisOperationsController::store() supports for the "عمليات
 * التحليل" master-detail dashboard — missing_only (default), retry_failed,
 * selected (already covered by AnalysisOperationsTest.php), and redo_all.
 * Every scope still funnels through the unmodified App\Services\Analysis\
 * AnalysisRunService::createRun()/dispatch(), so no scope here can ever
 * create a second AnalysisRun for a (contract, tool) pair that already has
 * an active one — see test_missing_only_never_duplicates_an_already_active_pair
 * below.
 */
class AnalysisOperationsScopeTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dirsToCleanUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->dirsToCleanUp as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_missing_only_skips_already_succeeded_pairs_and_creates_the_rest(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $priorRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $priorRun->id)->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $priorRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'missing_only',
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $summary = session('analysis_operations_summary');
        $this->assertSame('missing_only', $summary['scope']);
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(1, $summary['queued']);
        // Contract 0 must still have exactly its one original run.
        $this->assertSame(1, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[0]->id)
        )->count());
        $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contracts[1]->id]);
    }

    public function test_missing_only_ignores_submitted_contract_ids_and_uses_the_real_dataset_contents(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();

        // A tampered/narrow contract_ids[] must never limit missing_only —
        // it always re-queries the dataset's own ready contracts.
        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'missing_only',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $this->assertSame(3, AnalysisRun::query()->where('dataset_id', $dataset->id)->count());
    }

    public function test_missing_only_never_duplicates_an_already_active_pair(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        // A genuinely active (still-queued) run already exists for this
        // exact (contract, tool) pair.
        app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'missing_only',
            'tool_ids' => [$tool->id],
        ]);

        // Still exactly one run for this pair — missing_only's own
        // pending/running pre-filter skips it before ever calling
        // createRun() a second time.
        $this->assertSame(1, AnalysisRun::query()->where('dataset_id', $dataset->id)->count());
        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, $summary['queued']);
    }

    public function test_retry_failed_only_retries_genuinely_failed_pairs(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();

        // Contract 0: failed. Contract 1: succeeded. Contract 2: never
        // attempted. Only contract 0 is eligible for "إعادة محاولة الفاشل
        // فقط".
        $failedRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $failedRun->id)->update(['status' => AnalysisContractRun::STATUS_FAILED]);
        $failedRun->update(['status' => AnalysisRun::STATUS_FAILED, 'completed_at' => now()]);

        $succeededRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[1]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $succeededRun->id)->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $succeededRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'retry_failed',
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['queued']);
        $this->assertSame(2, $summary['skipped']);
        // Contract 0 now has 2 runs (the original failed one + the retry);
        // contracts 1 and 2 still have only their original count (1 and 0).
        $this->assertSame(2, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[0]->id)
        )->count());
        $this->assertSame(1, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[1]->id)
        )->count());
        $this->assertSame(0, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[2]->id)
        )->count());
    }

    public function test_retry_failed_reports_zero_queued_when_no_failures_exist(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        // A contract that was never attempted has nothing to retry — it is
        // skipped (not an error), and nothing is created.
        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'retry_failed',
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $summary = session('analysis_operations_summary');
        $this->assertSame(0, $summary['queued']);
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(0, AnalysisRun::query()->count());
    }

    public function test_retry_failed_reports_the_nothing_to_do_error_when_the_dataset_has_no_ready_contracts(): void
    {
        $admin = $this->makeAdmin();
        $dataset = Dataset::create([
            'name' => 'Empty Scope Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 0, 'completed_at' => now(),
        ]);
        $tool = $this->makeReadySlither();

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'retry_failed',
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['analysis' => __('app.analysis_operations_error_nothing_to_do')]);
        $this->assertSame(0, AnalysisRun::query()->count());
    }

    public function test_redo_all_without_confirmation_is_rejected_and_creates_nothing(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'redo_all',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $response->assertSessionHasErrors(['analysis' => __('app.analysis_operations_error_confirm_redo_all')]);
        $this->assertSame(0, AnalysisRun::query()->count());
    }

    public function test_redo_all_with_confirmation_recreates_a_run_even_for_an_already_succeeded_contract(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $priorRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $priorRun->id)->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $priorRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'redo_all',
            'confirm_redo_all' => '1',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['queued']);
        $this->assertSame(0, $summary['skipped']);
        // A brand-new second run now exists alongside the original.
        $this->assertSame(2, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[0]->id)
        )->count());
    }

    // ---------------------------------------------------------------
    // Helpers (same fixtures as AnalysisOperationsTest.php).
    // ---------------------------------------------------------------

    private function makeAdmin(): \App\Models\User
    {
        return \App\Models\User::factory()->create(['role' => \App\Models\User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeReadySlither(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Slither 0.11.6',
        ]);
    }

    /**
     * @return array{0: Dataset, 1: Collection<int, Contract>}
     */
    private function makeDatasetWithEligibleContracts(int $count): array
    {
        $dataset = Dataset::create([
            'name' => 'Analysis Operations Scope Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => $count, 'completed_at' => now(),
        ]);

        $contracts = collect();
        for ($i = 0; $i < $count; $i++) {
            $contracts->push($this->makeContractInDataset($dataset));
        }

        return [$dataset, $contracts];
    }

    private function makeContractInDataset(Dataset $dataset, array $overrides = []): Contract
    {
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture'.$dataset->id.substr($address, -4),
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Source.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'.$address),
            'collected_at_utc' => now(),
        ], $overrides));
    }
}
