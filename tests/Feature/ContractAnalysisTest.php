<?php

namespace Tests\Feature;

use App\Jobs\Analysis\DispatchAnalysisRunJob;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

/**
 * Covers "تحليل العقد" — the single-contract analysis entry point from
 * /verify/{dataset} and /contracts/{contract} (App\Http\Controllers\Admin\
 * ContractAnalysisController). Reuses the exact same AnalysisRun pipeline
 * App\Http\Controllers\Admin\DatasetAnalysisController already drives for a
 * whole dataset (see AnalysisRunTest.php) — this file only proves the
 * single-contract entry point's own eligibility/authorization/duplicate
 * rules and that the client can never inject anything beyond a trusted
 * tool key. Queue::fake() throughout: the job itself is never executed
 * here (see SlitherAdapterTest.php for job-level behavior).
 */
class ContractAnalysisTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dirsToCleanUp = [];

    /**
     * Every POST here submits a plain array payload with no `_token` field
     * (see AnalysisRunTest.php's identical raw-`post()` convention — CSRF
     * is never asserted by this file, only authorization/eligibility/
     * duplicate-run rules are).
     *
     * The `web` middleware group in this Laravel 12 app is built by the
     * framework's own default `Illuminate\Foundation\Configuration\
     * Middleware` (bootstrap/app.php only appends SetLocale — it never
     * touches the 'web' group's own CSRF entry), which registers
     * `Illuminate\Foundation\Http\Middleware\ValidateCsrfToken::class`, not
     * the older `VerifyCsrfToken` class name (`ValidateCsrfToken` is an
     * empty subclass alias of `VerifyCsrfToken` — same inherited bypass
     * logic, but a *distinct* container binding key). `withoutMiddleware()`
     * rebinds the container by the exact class string passed in, so it must
     * name this exact class or it silently rebinds an abstract Laravel
     * never resolves. Scoped to this one class only — every other
     * `web`/`admin` middleware (auth, EnsureUserIsAdmin, throttling) stays
     * fully active, so the guest/member authorization assertions below
     * still exercise the real production checks.
     */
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

    public function test_an_admin_can_open_the_start_analysis_page_for_an_eligible_contract(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.contract-analysis.create', $contract));

        $response->assertOk();
        $response->assertSee(__('app.contract_analysis_start_button'));
    }

    public function test_an_eligible_verified_contract_can_be_queued_for_analysis(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);

        $response->assertRedirect();
        Queue::assertPushed(DispatchAnalysisRunJob::class);

        $this->assertDatabaseHas('analysis_runs', [
            'dataset_id' => $contract->dataset_id,
            'run_type' => AnalysisRun::TYPE_SINGLE_CONTRACT,
            'contracts_total' => 1,
        ]);
        $this->assertDatabaseHas('analysis_contract_runs', ['contract_id' => $contract->id]);
    }

    public function test_an_unverified_contract_is_rejected(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract(['verification_status' => 'Needs Review']);
        $this->makeReadySlither();

        $page = $this->actingAs($admin)->get(route('admin.contract-analysis.create', $contract));
        $page->assertOk();
        $page->assertSee(__('app.contract_analysis_ineligible_not_verified'));

        $response = $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);

        // The controller only ever creates a run through
        // App\Services\Analysis\AnalysisRunService — this asserts no run
        // was created for a genuinely ineligible contract, independent of
        // which exact guard rejected it.
        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
        $this->assertDatabaseMissing('analysis_runs', ['dataset_id' => $contract->dataset_id]);
        $response->assertRedirect();
    }

    public function test_a_contract_without_usable_source_is_rejected(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();

        $dataset = Dataset::create(['name' => 'No Source '.uniqid(), 'status' => Dataset::STATUS_COMPLETED, 'target_count' => 1, 'completed_at' => now()]);
        $contract = Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0x'.str_repeat('b', 40),
            'contract_name' => 'NoSource',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ]);
        $this->makeReadySlither();

        $page = $this->actingAs($admin)->get(route('admin.contract-analysis.create', $contract));
        $page->assertSee(__('app.contract_analysis_ineligible_no_source'));

        $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_an_unavailable_slither_installation_is_rejected_safely(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();

        // Slither exists but was never checked available (last_checked_status
        // stays null/missing) — never assumed ready.
        AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
        ]);

        $page = $this->actingAs($admin)->get(route('admin.contract-analysis.create', $contract));
        $page->assertSee(__('app.contract_analysis_ineligible_tool_not_ready'));

        $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_a_member_cannot_open_the_start_page_or_start_an_analysis(): void
    {
        Queue::fake();
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $this->actingAs($member)->get(route('admin.contract-analysis.create', $contract))->assertForbidden();

        $response = $this->actingAs($member)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);
        $response->assertForbidden();
        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        Queue::fake();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $this->get(route('admin.contract-analysis.create', $contract))->assertRedirect(route('login'));
        $this->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither'])->assertRedirect(route('login'));
        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_the_client_cannot_inject_an_untrusted_tool_key(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        // Neither a made-up key nor a real-but-unsupported one (mythril has
        // no operational adapter — see App\Services\Analysis\
        // ToolRawOutputParser) is ever accepted.
        foreach (['../../etc/passwd', 'mythril', '', 'slither; rm -rf /'] as $maliciousKey) {
            $response = $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => $maliciousKey]);
            $response->assertSessionHasErrors('tool_key');
        }

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
        $this->assertDatabaseMissing('analysis_runs', ['dataset_id' => $contract->dataset_id]);
    }

    public function test_the_start_form_includes_a_csrf_token(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $response = $this->actingAs($admin)->get(route('admin.contract-analysis.create', $contract));
        $response->assertOk();

        $startUrl = route('admin.contract-analysis.store', $contract);
        $pattern = '/<form[^>]*action="'.preg_quote($startUrl, '/').'"[^>]*>.*?name="_token".*?<\/form>/s';

        $this->assertMatchesRegularExpression($pattern, $response->getContent());
    }

    public function test_a_duplicate_active_analysis_for_the_same_contract_is_prevented(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);
        $this->assertSame(1, AnalysisRun::query()->where('dataset_id', $contract->dataset_id)->count());

        // A second request while the first run is still queued must not
        // create a second run — enforced server-side in
        // App\Services\Analysis\AnalysisRunService::assertNoActiveRun(),
        // never only by disabling the button client-side.
        $response = $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contract), ['tool_key' => 'slither']);

        $this->assertSame(1, AnalysisRun::query()->where('dataset_id', $contract->dataset_id)->count());
        $response->assertRedirect(route('admin.contract-analysis.create', $contract));
    }

    public function test_a_different_contracts_analysis_is_not_blocked_by_an_active_run_on_another_contract(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $contractA = $this->makeEligibleContract();
        $contractB = $this->makeEligibleContract();
        $this->makeReadySlither();

        $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contractA), ['tool_key' => 'slither']);
        $response = $this->actingAs($admin)->post(route('admin.contract-analysis.store', $contractB), ['tool_key' => 'slither']);

        $response->assertRedirect(route('analysis-runs.show', AnalysisRun::query()->where('dataset_id', $contractB->dataset_id)->firstOrFail()));
        $this->assertSame(2, AnalysisRun::query()->count());
    }

    public function test_the_verification_report_shows_the_analyze_action_only_to_admins(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $contract = $this->makeEligibleContract();
        $this->makeReadySlither();

        $asAdmin = $this->actingAs($admin)->get(route('verify.show', $contract->dataset));
        $asAdmin->assertOk();
        $asAdmin->assertSee(__('app.verify_analyze_button'));

        $asMember = $this->actingAs($member)->get(route('verify.show', $contract->dataset));
        $asMember->assertOk();
        $asMember->assertDontSee(__('app.verify_analyze_button'));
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

    private function makeEligibleContract(array $overrides = []): Contract
    {
        $dataset = Dataset::create([
            'name' => 'Contract Analysis Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Source.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Source.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'),
            'collected_at_utc' => now(),
        ], $overrides));
    }
}
