<?php

namespace Tests\Feature;

use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Covers App\Http\Controllers\Admin\AnalysisOperationsController — the
 * central "عمليات التحليل" page: source/contract/tool selection, starting
 * analysis for one or many contracts, and that it only ever creates
 * ordinary AnalysisRun rows through the existing
 * App\Services\Analysis\AnalysisRunService pipeline (no second engine, no
 * batch table). Same raw-`post()`/`withoutMiddleware(ValidateCsrfToken)`
 * convention as ContractAnalysisTest.php — CSRF is not what this file
 * tests.
 */
class AnalysisOperationsTest extends TestCase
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

    public function test_the_central_page_renders_successfully_for_an_admin(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        $response->assertSee(__('app.analysis_operations_title'));
        $response->assertSee($contracts[0]->address);
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $response = $this->get(route('admin.analysis-operations.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_a_member_cannot_open_the_central_page(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->actingAs($member)->get(route('admin.analysis-operations.index'));

        $response->assertForbidden();
    }

    public function test_a_member_cannot_start_an_analysis_operation(): void
    {
        Queue::fake();
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $response = $this->actingAs($member)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $response->assertForbidden();
        $this->assertSame(0, AnalysisRun::query()->count());
    }

    public function test_opening_the_index_page_never_creates_or_modifies_a_run(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();
        $existingRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        $before = $existingRun->fresh()->updated_at;

        $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]))->assertOk();
        $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id, 'select' => 'eligible']))->assertOk();

        $this->assertSame(1, AnalysisRun::query()->count());
        $this->assertEquals($before, $existingRun->fresh()->updated_at);
    }

    public function test_only_eligible_verified_contracts_with_source_are_listed(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $unverified = $this->makeContractInDataset($dataset, ['verification_status' => 'Needs Review']);
        $noSource = $this->makeContractInDataset($dataset, ['source_files' => null]);
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        $response->assertSee($contracts[0]->address);
        $response->assertDontSee($unverified->address);
        $response->assertDontSee($noSource->address);
    }

    public function test_an_unrelated_contract_id_cannot_bypass_eligibility(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        [$otherDataset, $otherContracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => [$contracts[0]->id, $otherContracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        // Only the contract that genuinely belongs to $dataset gets a run —
        // the other dataset's id is silently dropped, never trusted.
        $this->assertSame(1, AnalysisRun::query()->count());
        $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contracts[0]->id]);
        $this->assertDatabaseMissing('analysis_contract_runs', ['contract_id' => $otherContracts[0]->id]);
    }

    public function test_submitting_one_eligible_contract_reuses_the_canonical_single_contract_run(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $response->assertRedirect();
        $this->assertDatabaseHas('analysis_runs', [
            'dataset_id' => $dataset->id,
            'run_type' => AnalysisRun::TYPE_SINGLE_CONTRACT,
            'analysis_tool_id' => $tool->id,
            'contracts_total' => 1,
            'status' => AnalysisRun::STATUS_QUEUED,
        ]);
        $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contracts[0]->id]);

        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['queued']);
        $this->assertSame(0, $summary['rejected']);
    }

    public function test_multiple_selected_contracts_create_only_one_run_per_contract_no_batch_table(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => $contracts->pluck('id')->all(),
            'tool_ids' => [$tool->id],
        ]);

        // Exactly one AnalysisRun per contract — never a shared/batch row,
        // and never a second database table.
        $this->assertSame(3, AnalysisRun::query()->where('dataset_id', $dataset->id)->count());
        foreach ($contracts as $contract) {
            $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contract->id]);
        }
    }

    public function test_skip_completed_skips_only_the_contract_tool_pair_with_a_real_completed_result(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $tool = $this->makeReadySlither();

        // Contract 0 already has a genuinely completed, successful run for
        // this exact tool — contract 1 has never been analyzed.
        $priorRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $priorRun->id)
            ->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $priorRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => $contracts->pluck('id')->all(),
            'tool_ids' => [$tool->id],
            'skip_completed' => '1',
        ]);

        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['skipped']);
        $this->assertSame(1, $summary['queued']);
        // Contract 0 must still have exactly its one original (prior) run
        // — skip_completed never creates a redundant second one.
        $this->assertSame(1, AnalysisRun::query()->whereHas(
            'contractRuns', fn ($q) => $q->where('contract_id', $contracts[0]->id)
        )->count());
    }

    public function test_skip_completed_does_not_skip_when_disabled(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();

        $priorRun = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $priorRun->id)
            ->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $priorRun->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
            'skip_completed' => '0',
        ]);

        $summary = session('analysis_operations_summary');
        $this->assertSame(1, $summary['queued']);
        $this->assertSame(0, $summary['skipped']);
    }

    public function test_select_all_eligible_ignores_submitted_contract_ids_and_uses_a_real_query(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();

        // A tampered/incomplete contract_ids[] must never limit the result
        // when select_all_eligible=1 — the controller re-queries instead.
        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'selected',
            'select_all_eligible' => '1',
            'contract_ids' => [$contracts[0]->id],
            'tool_ids' => [$tool->id],
        ]);

        $this->assertSame(3, AnalysisRun::query()->where('dataset_id', $dataset->id)->count());
    }

    public function test_eligible_contract_ids_endpoint_is_read_only_and_scoped_to_the_dataset(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        [$otherDataset, $otherContracts] = $this->makeDatasetWithEligibleContracts(1);

        $response = $this->actingAs($admin)->getJson(
            route('admin.analysis-operations.eligible-contract-ids', ['dataset_id' => $dataset->id])
        );

        $response->assertOk();
        $response->assertJsonPath('count', 2);
        $response->assertJsonPath('truncated', false);
        $ids = $response->json('contract_ids');
        $this->assertEqualsCanonicalizing($contracts->pluck('id')->all(), $ids);
        $this->assertNotContains($otherContracts[0]->id, $ids);

        // Purely a read: no run/contract row was touched.
        $this->assertSame(0, AnalysisRun::query()->count());
    }

    public function test_the_page_never_shows_a_fabricated_percentage(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(1);
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        $response->assertDontSee('progress_percent');
        $response->assertDontSee('progress-percent-label', false);
    }

    // ---------------------------------------------------------------
    // Master-detail Dataset dashboard: the always-visible Dataset table
    // (never a large <select>) + the same-page Dataset detail section
    // opened via ?dataset_id=. Statuses shown here are always computed by
    // App\Services\Analysis\AnalysisDashboardService — see
    // AnalysisDashboardServiceTest.php for that service's own thorough
    // coverage; these tests only cover the controller/view wiring.
    // ---------------------------------------------------------------

    public function test_the_dataset_table_never_uses_a_select_element_and_shows_real_counts(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(3);
        $tool = $this->makeReadySlither();
        // Contract 0 genuinely completed; the other 2 have never been
        // attempted — real completed progress with real remaining work is
        // exactly the "partially_completed" dataset-level state.
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $run->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index'));

        $response->assertOk();
        $response->assertDontSee('<select', false);
        $response->assertSee($dataset->name);
        $response->assertSee(__('app.analysis_operations_open_dataset_button'));
        $response->assertSee(__('app.analysis_operations_dataset_status_partially_completed'));
    }

    public function test_a_dataset_with_no_ready_contracts_still_appears_in_the_table(): void
    {
        $admin = $this->makeAdmin();
        $dataset = Dataset::create([
            'name' => 'Empty Dataset '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 0, 'completed_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index'));

        $response->assertOk();
        $response->assertSee($dataset->name);
        $response->assertSee(__('app.analysis_operations_dataset_status_not_started'));
    }

    public function test_the_dataset_table_search_filters_by_name(): void
    {
        $admin = $this->makeAdmin();
        $match = Dataset::create([
            'name' => 'Unique Search Target Alpha', 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 0, 'completed_at' => now(),
        ]);
        [$other] = $this->makeDatasetWithEligibleContracts(1);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', [
            'dataset_search' => 'Search Target Alpha',
        ]));

        $response->assertOk();
        $response->assertSee($match->name);
        $response->assertDontSee($other->name);
    }

    public function test_the_dataset_table_search_matches_by_exact_dataset_number(): void
    {
        $admin = $this->makeAdmin();
        [$match] = $this->makeDatasetWithEligibleContracts(1);
        [$other] = $this->makeDatasetWithEligibleContracts(1);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', [
            'dataset_search' => (string) $match->id,
        ]));

        $response->assertOk();
        $response->assertSee($match->name);
    }

    public function test_the_dataset_table_status_filter_only_shows_matching_datasets(): void
    {
        $admin = $this->makeAdmin();
        [$notStarted] = $this->makeDatasetWithEligibleContracts(1);
        [$completedDataset, $completedContracts] = $this->makeDatasetWithEligibleContracts(1);
        $tool = $this->makeReadySlither();
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $completedDataset, null, null, null, $completedContracts[0]
        );
        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update(['status' => AnalysisContractRun::STATUS_SUCCEEDED]);
        $run->update(['status' => AnalysisRun::STATUS_COMPLETED, 'completed_at' => now()]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', [
            'dataset_status' => 'completed',
        ]));

        $response->assertOk();
        $response->assertSee($completedDataset->name);
        $response->assertDontSee($notStarted->name);
    }

    public function test_opening_a_dataset_shows_the_detail_section_on_the_same_page(): void
    {
        $admin = $this->makeAdmin();
        [$dataset, $contracts] = $this->makeDatasetWithEligibleContracts(2);
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        // Still the exact same route/URL family — no separate detail page.
        $response->assertSee('id="analysisOperationsDetail"', false);
        $response->assertSee(__('app.analysis_operations_close_detail_button'));
        $response->assertSee($contracts[0]->address); // via the shortened-address cell's title="" attribute
    }

    public function test_no_detail_section_is_shown_before_a_dataset_is_opened(): void
    {
        $admin = $this->makeAdmin();
        $this->makeDatasetWithEligibleContracts(1);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index'));

        $response->assertOk();
        $response->assertDontSee('id="analysisOperationsDetail"', false);
    }

    public function test_the_empty_state_is_shown_when_there_are_no_datasets_at_all(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_operations_empty_no_datasets_title'));
    }

    public function test_an_unavailable_tool_is_listed_disabled_with_its_real_reason(): void
    {
        $admin = $this->makeAdmin();
        [$dataset] = $this->makeDatasetWithEligibleContracts(1);
        AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_MISSING, 'last_checked_version' => null,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        $response->assertSee('disabled', false);
        $response->assertSee(__('app.analysis_operations_tool_unavailable_missing'));
    }

    public function test_the_select_all_eligible_and_select_page_labels_are_distinct_in_arabic(): void
    {
        $admin = $this->makeAdmin();
        [$dataset] = $this->makeDatasetWithEligibleContracts(1);
        $this->makeReadySlither();

        $response = $this->actingAs($admin)
            ->withSession(['locale' => 'ar'])
            ->get(route('admin.analysis-operations.index', ['dataset_id' => $dataset->id]));

        $response->assertOk();
        $response->assertSee('تحديد عقود الصفحة الحالية');
        $response->assertSee('تحديد جميع العقود المؤهلة في المجموعة');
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

    /**
     * @return array{0: Dataset, 1: Collection<int, Contract>}
     */
    private function makeDatasetWithEligibleContracts(int $count): array
    {
        $dataset = Dataset::create([
            'name' => 'Analysis Operations Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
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
