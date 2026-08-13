<?php

namespace Tests\Feature;

use App\Models\AnalysisBatch;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AnalysisBatchProgressService;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Models\AnalysisBatch, App\Services\Analysis\
 * AnalysisBatchProgressService, and the three tabs on "عمليات التحليل"
 * (Admin\AnalysisOperationsController::store()/batches()/batchShow()/
 * batchStatus()). A batch is only ever a grouping of AnalysisRun rows the
 * existing App\Services\Analysis\AnalysisRunService already created —
 * never a second analysis pipeline, never a stored/cached status (see the
 * migration/model/service docblocks).
 */
class AnalysisBatchTest extends TestCase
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

    // ---------------------------------------------------------------
    // Batch creation from Admin\AnalysisOperationsController::store()
    // ---------------------------------------------------------------

    public function test_submitting_multiple_contracts_creates_exactly_one_batch_linking_every_created_run(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => $contracts->pluck('id')->all(),
            'tool_ids' => [$tool->id],
        ]);

        $this->assertSame(1, AnalysisBatch::query()->count());
        $batch = AnalysisBatch::query()->first();
        $this->assertSame($dataset->id, $batch->dataset_id);
        $this->assertSame(3, $batch->runs_total);
        $this->assertSame(3, AnalysisRun::query()->where('analysis_batch_id', $batch->id)->count());

        foreach ($contracts as $contract) {
            $this->assertDatabaseHas('analysis_runs', [
                'analysis_batch_id' => $batch->id,
            ]);
            $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contract->id]);
        }

        $summary = session('analysis_operations_summary');
        $this->assertSame($batch->id, $summary['batch_id']);
    }

    public function test_a_submission_that_creates_zero_runs_never_creates_a_batch(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        // The contract is not eligible (unverified) — the loop will reject
        // it and create zero runs. This must submit scope=selected
        // explicitly: the request omitted 'scope' before, which defaults to
        // 'missing_only' (see App\Http\Controllers\Admin\
        // AnalysisOperationsController::store()) — that scope ignores
        // contract_ids entirely and re-queries the whole dataset's own
        // ready contracts instead, which silently picked up the OTHER,
        // genuinely-eligible contract from makeDatasetWithEligibleContracts()
        // above and created a real run for it — a fixture bug that made
        // this test exercise the wrong scope, not a batch-creation defect.
        // 'selected' is the scope that actually honors contract_ids.
        $ineligible = $this->makeContractInDataset($dataset, ['verification_status' => 'Needs Review']);

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => [$ineligible->id],
            'tool_ids' => [$tool->id],
        ]);

        $this->assertSame(0, AnalysisRun::query()->count());
        $this->assertSame(0, AnalysisBatch::query()->count());
        $summary = session('analysis_operations_summary');
        $this->assertNull($summary['batch_id']);
    }

    public function test_select_all_eligible_submission_also_creates_one_batch(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(4);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'select_all_eligible' => '1',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $this->assertSame(1, AnalysisBatch::query()->count());
        $this->assertSame(4, AnalysisBatch::query()->first()->runs_total);
    }

    public function test_the_single_contract_entry_point_never_creates_a_batch(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contracts[0]), [
            'tool_key' => 'slither',
        ]);

        $this->assertSame(0, AnalysisBatch::query()->count());
        $run = AnalysisRun::query()->first();
        $this->assertNotNull($run);
        $this->assertNull($run->analysis_batch_id);
    }

    // ---------------------------------------------------------------
    // Root-cause diagnosis — the REAL job pipeline, not Queue::fake().
    // Reported bug: 800 real AnalysisRun rows stuck at status=running
    // forever while the Queue Worker reports every AnalyzeContractWithToolJob
    // as done. This exercises App\Jobs\Analysis\DispatchAnalysisRunJob →
    // Bus::batch(AnalyzeContractWithToolJob) → its finally() callback →
    // App\Jobs\Analysis\FinalizeAnalysisRunJob end-to-end, synchronously
    // (QUEUE_CONNECTION=sync in phpunit.xml), with a real on-disk source
    // file and the project's own FakeAnalysisCommandRunner standing in for
    // the actual `slither` binary — proving whether the status-persisting
    // code path itself is sound.
    // ---------------------------------------------------------------

    public function test_a_successful_run_through_the_real_job_pipeline_reaches_a_terminal_status(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => true, 'results' => ['detectors' => []]]))
        );

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $run = AnalysisRun::query()->first();
        $this->assertNotNull($run);

        // The evidence: is it stuck at "running" (the reported bug), or did
        // App\Jobs\Analysis\FinalizeAnalysisRunJob correctly transition it?
        $this->assertNotSame(
            AnalysisRun::STATUS_RUNNING,
            $run->status,
            'AnalysisRun stayed "running" after its one job finished — FinalizeAnalysisRunJob never ran or never persisted a terminal status.'
        );
        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $run->status);

        $contractRun = AnalysisContractRun::query()->where('analysis_run_id', $run->id)->first();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);

        // The batch built from this exact submission must reflect the same
        // real, non-stuck progress.
        $batch = AnalysisBatch::query()->first();
        $progress = app(AnalysisBatchProgressService::class)->summarizeOne($batch);
        $this->assertSame(1, $progress['finished']);
        $this->assertSame(100, $progress['percent']);
        $this->assertTrue($progress['is_terminal']);
    }

    public function test_a_failed_run_through_the_real_job_pipeline_also_reaches_a_terminal_status(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => false, 'error' => 'compilation failed']))
        );

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $run = AnalysisRun::query()->first();
        $this->assertNotNull($run);
        $this->assertNotSame(AnalysisRun::STATUS_RUNNING, $run->status);
        $this->assertSame(AnalysisRun::STATUS_FAILED, $run->status);
    }

    // ---------------------------------------------------------------
    // "العمليات الجماعية" — batches() list
    // ---------------------------------------------------------------

    public function test_the_batches_tab_renders_for_an_admin_and_lists_a_real_batch(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => $contracts->pluck('id')->all(),
            'tool_ids' => [$tool->id],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.batches.index'));

        $response->assertOk();
        $response->assertSee('#'.AnalysisBatch::query()->first()->id);
        $response->assertSee($dataset->name);
    }

    public function test_a_guest_is_redirected_from_the_batches_tab(): void
    {
        $response = $this->get(route('admin.analysis-operations.batches.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_a_member_cannot_open_the_batches_tab(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->actingAs($member)->get(route('admin.analysis-operations.batches.index'));

        $response->assertForbidden();
    }

    public function test_the_batches_list_query_count_does_not_grow_with_batch_count(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        [$dataset1, $contracts1] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();
        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset1->id,
            'contract_ids' => [$contracts1[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('admin.analysis-operations.batches.index'))->assertOk();
        $queryCountWithOneBatch = count(DB::getQueryLog());
        DB::flushQueryLog();
        DB::disableQueryLog();

        for ($i = 0; $i < 3; $i++) {
            [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
            $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
                'dataset_id' => $dataset->id,
                'contract_ids' => [$contracts[0]->id],
                'tool_ids' => [$tool->id],
            ]);
        }

        DB::enableQueryLog();
        $this->actingAs($admin)->get(route('admin.analysis-operations.batches.index'))->assertOk();
        $queryCountWithFourBatches = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertSame($queryCountWithOneBatch, $queryCountWithFourBatches);
    }

    // ---------------------------------------------------------------
    // "تفاصيل العملية" — batchShow() + batchStatus()
    // ---------------------------------------------------------------

    public function test_the_batch_details_tab_shows_its_own_runs_paginated(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => $contracts->pluck('id')->all(),
            'tool_ids' => [$tool->id],
        ]);

        $batch = AnalysisBatch::query()->first();
        $this->assertSame(2, $batch->runs_total);
        $this->assertSame(2, AnalysisRun::query()->where('analysis_batch_id', $batch->id)->count());

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.batches.show', $batch));

        $response->assertOk();
        // Same convention as every other run-listing page in this project
        // (e.g. analysis-runs/show.blade.php) — the contract link's visible
        // text is its contract_name, never the raw on-chain address.
        $response->assertSee($contracts[0]->contract_name);
        $response->assertSee($contracts[1]->contract_name);
    }

    public function test_a_member_cannot_open_batch_details(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();
        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);
        $batch = AnalysisBatch::query()->first();

        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $response = $this->actingAs($member)->get(route('admin.analysis-operations.batches.show', $batch));

        $response->assertForbidden();
    }

    public function test_batch_status_endpoint_reflects_real_run_statuses_and_never_mutates(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $batch = AnalysisBatch::create([
            'dataset_id' => $dataset->id,
            'requested_by' => $admin->id,
            'runs_total' => 2,
            'config_snapshot' => ['tool_names' => [$tool->name], 'contracts_selected' => 2],
        ]);

        $run1 = $this->createRunFor($tool, $contracts[0]);
        $run1->update(['analysis_batch_id' => $batch->id, 'status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);
        $run2 = $this->createRunFor($tool, $contracts[1]);
        $run2->update(['analysis_batch_id' => $batch->id]); // stays queued

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        $response->assertJsonPath('runs_total', 2);
        $response->assertJsonPath('terminal_count', 1);
        $response->assertJsonPath('is_terminal', false);
        $response->assertJsonPath('percent', 50);
        $response->assertJsonPath('status', AnalysisRun::STATUS_QUEUED);

        // Purely a read.
        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $run1->fresh()->status);
        $this->assertSame(AnalysisRun::STATUS_QUEUED, $run2->fresh()->status);
    }

    public function test_batch_status_reports_terminal_once_every_run_is_terminal(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $batch = AnalysisBatch::create([
            'dataset_id' => $dataset->id,
            'requested_by' => $admin->id,
            'runs_total' => 2,
            'config_snapshot' => [],
        ]);

        $run1 = $this->createRunFor($tool, $contracts[0]);
        $run1->update(['analysis_batch_id' => $batch->id, 'status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);
        $run2 = $this->createRunFor($tool, $contracts[1]);
        $run2->update(['analysis_batch_id' => $batch->id, 'status' => AnalysisRun::STATUS_FAILED, 'failed_at' => now()]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        $response->assertJsonPath('is_terminal', true);
        $response->assertJsonPath('percent', 100);
        $response->assertJsonPath('status', AnalysisRun::STATUS_COMPLETED_WITH_FAILURES);
    }

    // ---------------------------------------------------------------
    // Live-progress bug fix — large, partially/fully processed batches
    // (reproduces the reported "800 runs, stuck at 0%" scenario at scale
    // without needing 800 real Contract/file fixtures — AnalysisRun rows
    // are inserted directly with real status values, since progress is
    // computed purely from analysis_runs.status).
    // ---------------------------------------------------------------

    public function test_a_large_batch_counts_every_real_terminal_status_correctly(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();

        // The exact scale from the reported bug (800 runs), with a
        // realistic mix of every status the queue pipeline actually
        // writes (see App\Jobs\Analysis\DispatchAnalysisRunJob /
        // FinalizeAnalysisRunJob) — never a status this project doesn't
        // really use.
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [
            AnalysisRun::STATUS_QUEUED => 200,
            AnalysisRun::STATUS_RUNNING => 50,
            AnalysisRun::STATUS_COMPLETED => 400,
            AnalysisRun::STATUS_COMPLETED_WITH_FAILURES => 20,
            AnalysisRun::STATUS_FAILED => 100,
            AnalysisRun::STATUS_CANCELLED => 30,
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        $response->assertJsonPath('runs_total', 800);
        // finished = completed + completed_with_failures + failed + cancelled
        $response->assertJsonPath('finished', 550);
        $response->assertJsonPath('terminal_count', 550);
        $response->assertJsonPath('succeeded', 400);
        // failed = failed + completed_with_failures (any run that did not
        // fully succeed) — see AnalysisBatchProgressService's own docblock.
        $response->assertJsonPath('failed', 120);
        $response->assertJsonPath('running', 50);
        $response->assertJsonPath('queued', 200);
        $response->assertJsonPath('percent', 68); // floor(550/800*100)
        $response->assertJsonPath('is_terminal', false);
    }

    public function test_a_partially_processed_large_batch_reports_non_zero_progress(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();

        // Only a small fraction of an 800-run batch has finished — this is
        // the exact shape of the reported bug (worker running, most runs
        // still queued). The endpoint must report real, non-zero progress,
        // not a value stuck at 0.
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [
            AnalysisRun::STATUS_QUEUED => 750,
            AnalysisRun::STATUS_RUNNING => 20,
            AnalysisRun::STATUS_COMPLETED => 25,
            AnalysisRun::STATUS_FAILED => 5,
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        $response->assertJsonPath('finished', 30);
        $response->assertJsonPath('percent', 3);
        $this->assertNotSame(0, $response->json('finished'));
        $this->assertNotSame(0, $response->json('percent'));
    }

    public function test_the_batch_status_json_contains_every_key_the_polling_script_reads(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [
            AnalysisRun::STATUS_QUEUED => 3,
            AnalysisRun::STATUS_COMPLETED => 1,
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        // Every key resources/views/admin/analysis-operations/batch-
        // details.blade.php's poll()/render() functions read from the
        // response — an exact-name mismatch here is precisely the kind of
        // silent bug that would leave the page looking permanently frozen.
        $response->assertJsonStructure([
            'status', 'status_label', 'percent', 'is_terminal', 'terminal_count',
            'finished', 'succeeded', 'failed', 'running', 'queued', 'runs_total', 'counts',
        ]);
        $response->assertHeader('content-type', 'application/json');
    }

    public function test_failed_runs_count_as_finished_but_not_succeeded(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [
            AnalysisRun::STATUS_COMPLETED => 1,
            AnalysisRun::STATUS_FAILED => 1,
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertOk();
        $response->assertJsonPath('finished', 2);
        $response->assertJsonPath('failed', 1);
        $response->assertJsonPath('succeeded', 1);
        // The failed run must never be double-counted as succeeded.
        $this->assertNotSame(2, $response->json('succeeded'));
    }

    public function test_a_guest_cannot_poll_batch_status(): void
    {
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [AnalysisRun::STATUS_QUEUED => 1]);

        $response = $this->getJson(route('admin.analysis-operations.batches.status', $batch));

        // App\Http\Middleware\EnsureUserIsAdmin always redirects a guest to
        // /login (redirect()->guest()), regardless of the Accept header —
        // never a JSON 401 — same behavior every other admin-only route in
        // this project already relies on.
        $response->assertRedirect(route('login'));
    }

    public function test_a_member_cannot_poll_batch_status(): void
    {
        $dataset = $this->makeBareDataset();
        $tool = $this->makeReadySlither();
        $batch = $this->makeBatchWithRunStatuses($dataset, $tool, [AnalysisRun::STATUS_QUEUED => 1]);
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->actingAs($member)->getJson(route('admin.analysis-operations.batches.status', $batch));

        $response->assertForbidden();
    }

    // ---------------------------------------------------------------
    // App\Services\Analysis\AnalysisBatchProgressService — direct
    // ---------------------------------------------------------------

    public function test_progress_service_reports_completed_when_every_run_succeeded(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        $batch = AnalysisBatch::create(['dataset_id' => $dataset->id, 'runs_total' => 2, 'config_snapshot' => []]);

        foreach ($contracts as $contract) {
            $run = $this->createRunFor($tool, $contract);
            $run->update(['analysis_batch_id' => $batch->id, 'status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);
        }

        $summary = app(AnalysisBatchProgressService::class)->summarizeOne($batch);

        $this->assertSame(AnalysisRun::STATUS_COMPLETED, $summary['status']);
        $this->assertSame(100, $summary['percent']);
        $this->assertTrue($summary['is_terminal']);
    }

    public function test_progress_service_summarize_many_matches_summarize_one_without_n_plus_one(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeReadySlither();
        $batches = collect();

        for ($i = 0; $i < 3; $i++) {
            [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
            $batch = AnalysisBatch::create(['dataset_id' => $dataset->id, 'runs_total' => 1, 'config_snapshot' => []]);
            $run = $this->createRunFor($tool, $contracts[0]);
            $run->update(['analysis_batch_id' => $batch->id]);
            $batches->push($batch);
        }

        DB::enableQueryLog();
        $summaries = app(AnalysisBatchProgressService::class)->summarizeMany($batches);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        $this->assertLessThan(3, $queryCount);

        foreach ($batches as $batch) {
            $this->assertSame(AnalysisRun::STATUS_QUEUED, $summaries[$batch->id]['status']);
        }
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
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

    private function createRunFor(AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        return app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $contract->dataset, null, null, null, $contract
        );
    }

    /**
     * A Dataset row with no real Contract/file fixtures — used only by the
     * large-batch progress tests below, which insert AnalysisRun rows
     * directly (progress is computed purely from analysis_runs.status; it
     * never needs a real contract, source file, or AnalysisContractRun row
     * to be correct).
     */
    private function makeBareDataset(): Dataset
    {
        return Dataset::create([
            'name' => 'Analysis Batch Progress Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 0,
            'completed_at' => now(),
        ]);
    }

    /**
     * Builds one AnalysisBatch plus exactly the AnalysisRun rows described
     * by $statusCounts (e.g. ['queued' => 200, 'completed' => 400, ...]) —
     * a single bulk insert, never one create() per run, so a simulated
     * 800-run batch (the scale of the reported bug) stays fast. Every run
     * is TYPE_SINGLE_CONTRACT with contracts_total = 1, matching exactly
     * what App\Http\Controllers\Admin\AnalysisOperationsController::store()
     * itself creates — no AnalysisContractRun rows are needed since the
     * progress service never reads that table.
     *
     * @param  array<string,int>  $statusCounts
     */
    private function makeBatchWithRunStatuses(Dataset $dataset, AnalysisTool $tool, array $statusCounts): AnalysisBatch
    {
        $total = array_sum($statusCounts);

        $batch = AnalysisBatch::create([
            'dataset_id' => $dataset->id,
            'runs_total' => $total,
            'config_snapshot' => ['tool_names' => [$tool->name], 'contracts_selected' => $total],
        ]);

        $now = now();
        $rows = [];

        foreach ($statusCounts as $status => $count) {
            for ($i = 0; $i < $count; $i++) {
                $rows[] = [
                    'dataset_id' => $dataset->id,
                    'analysis_batch_id' => $batch->id,
                    'analysis_tool_id' => $tool->id,
                    'run_type' => AnalysisRun::TYPE_SINGLE_CONTRACT,
                    'status' => $status,
                    'contracts_total' => 1,
                    'config_snapshot' => json_encode(['timeout_seconds' => 120]),
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
            }
        }

        foreach (array_chunk($rows, 500) as $chunk) {
            AnalysisRun::insert($chunk);
        }

        return $batch;
    }

    /**
     * @return array{0: Dataset, 1: Collection<int, Contract>}
     */
    private function makeDatasetWithEligibleContracts(int $count): array
    {
        $dataset = Dataset::create([
            'name' => 'Analysis Batch Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => $count, 'contracts_count' => $count, 'completed_at' => now(),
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
