<?php

namespace Tests\Feature;

use App\Jobs\Analysis\InstallAnalysisToolJob;
use App\Models\AnalysisTool;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use ReflectionClass;
use Tests\TestCase;

/**
 * Covers D2's one-click install at the HTTP layer: the "الإدارة → أدوات
 * التحليل" install button/routes/permissions/state rendering. The install
 * itself never runs here — every test that would otherwise trigger a real
 * install uses Queue::fake() so App\Jobs\Analysis\InstallAnalysisToolJob
 * is only ever asserted as queued, never executed (see
 * InstallAnalysisToolJobTest for job-level behavior).
 */
class AnalysisToolInstallTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_queue_a_slither_install(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        $response = $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool));

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHas('status', 'install-queued');

        Queue::assertPushed(InstallAnalysisToolJob::class, fn ($job) => $job->analysisToolId === $tool->id);

        $this->assertSame(AnalysisTool::INSTALL_STATUS_PENDING, $tool->fresh()->installState()['status']);
    }

    public function test_a_non_admin_cannot_queue_an_install(): void
    {
        Queue::fake();

        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $tool = $this->makeSlither();

        $response = $this->actingAs($member)->post(route('admin.analysis-tools.install', $tool));

        $response->assertForbidden();
        Queue::assertNotPushed(InstallAnalysisToolJob::class);
    }

    public function test_a_guest_is_redirected_to_login_for_install(): void
    {
        Queue::fake();

        $tool = $this->makeSlither();

        $this->post(route('admin.analysis-tools.install', $tool))->assertRedirect(route('login'));
        Queue::assertNotPushed(InstallAnalysisToolJob::class);
    }

    public function test_the_install_form_includes_a_csrf_token(): void
    {
        // Laravel disables CSRF *enforcement* while running the test suite
        // (VerifyCsrfToken::runningUnitTests()), so — same approach as the
        // existing login/settings form tests — this checks structurally
        // that @csrf actually renders a token field inside the install
        // form, rather than simulating a real 419 rejection.
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
        $response->assertOk();

        $installUrl = route('admin.analysis-tools.install', $tool);
        $pattern = '/<form[^>]*action="'.preg_quote($installUrl, '/').'"[^>]*>.*?name="_token".*?<\/form>/s';

        $this->assertMatchesRegularExpression($pattern, $response->getContent());
    }

    public function test_an_unsupported_tool_is_rejected(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        // A real known tool, but not one AnalysisToolInstaller has a
        // fixed install spec for (D2 is Slither-only).
        $tool = $this->makeTool(['key' => 'mythril', 'name' => 'Mythril']);

        $response = $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool));

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHas('status', 'install-unsupported');
        Queue::assertNotPushed(InstallAnalysisToolJob::class);
        $this->assertNull($tool->fresh()->installState());
    }

    public function test_the_install_request_accepts_no_package_command_or_executable_from_the_client(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        $response = $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool), [
            'package' => 'evil-package',
            'command' => ['rm', '-rf', '/'],
            'executable_path' => '/tmp/evil-executable',
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        Queue::assertPushed(InstallAnalysisToolJob::class);

        // Structural guarantee: the job itself only ever carries an int
        // id — there is no property it could have accepted any of the
        // above request fields into.
        $constructor = (new ReflectionClass(InstallAnalysisToolJob::class))->getConstructor();
        $parameters = $constructor->getParameters();

        $this->assertCount(1, $parameters);
        $this->assertSame('analysisToolId', $parameters[0]->getName());
        $this->assertSame('int', (string) $parameters[0]->getType());
    }

    public function test_install_dispatches_the_job_and_never_runs_inside_the_controller(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $runner = app(AnalysisCommandRunnerContract::class);

        $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool));

        // No process was spawned during the HTTP request itself — the
        // install only ever happens once a queue worker picks the job up.
        $this->assertCount(0, $runner->calls);
        Queue::assertPushed(InstallAnalysisToolJob::class);
    }

    public function test_a_duplicate_install_request_is_rejected_while_one_is_already_active(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING]);

        $response = $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool));

        $response->assertSessionHas('status', 'install-already-active');
        Queue::assertNotPushed(InstallAnalysisToolJob::class);
    }

    public function test_a_pending_or_verifying_install_also_rejects_a_duplicate_request(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        foreach ([AnalysisTool::INSTALL_STATUS_PENDING, AnalysisTool::INSTALL_STATUS_VERIFYING] as $status) {
            $tool->recordInstallState(['status' => $status]);

            $response = $this->actingAs($admin)->post(route('admin.analysis-tools.install', $tool));
            $response->assertSessionHas('status', 'install-already-active');
        }

        Queue::assertNotPushed(InstallAnalysisToolJob::class);
    }

    public function test_the_install_button_shows_when_no_install_has_been_attempted(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_install_button'));
    }

    public function test_each_active_install_status_shows_its_own_label(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();

        foreach ([
            AnalysisTool::INSTALL_STATUS_PENDING => 'app.analysis_tools_install_status_pending',
            AnalysisTool::INSTALL_STATUS_INSTALLING => 'app.analysis_tools_install_status_installing',
            AnalysisTool::INSTALL_STATUS_VERIFYING => 'app.analysis_tools_install_status_verifying',
        ] as $status => $langKey) {
            $tool->recordInstallState(['status' => $status]);

            $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
            $response->assertOk();
            $response->assertSee(__($langKey));
        }
    }

    public function test_the_failed_state_shows_the_reason_the_fix_button_and_the_manual_command(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'failure_reason' => 'python_not_found',
            'manual_command' => 'py -3 -m pip install --user slither-analyzer',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_install_failure_python_not_found'));
        $response->assertSee(__('app.analysis_tools_install_fix_button'));
        $response->assertSee('py -3 -m pip install --user slither-analyzer');
    }

    public function test_the_installed_state_shows_the_ready_label_and_version(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_INSTALLED,
            'version' => 'Slither 0.10.0',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_install_status_installed'));
        $response->assertSee('Slither 0.10.0');
    }

    public function test_the_progress_polling_marker_is_present_only_while_an_install_is_active(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLING]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
        $response->assertOk();
        $response->assertSee('data-install-progress', false);

        // A fresh page load where nothing is active anymore (installed)
        // must not carry the polling marker for that row.
        $tool->recordInstallState(['status' => AnalysisTool::INSTALL_STATUS_INSTALLED, 'version' => '0.10.0']);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
        $response->assertOk();
        $response->assertDontSee('data-install-progress', false);
    }

    public function test_install_status_endpoint_never_exposes_raw_output_or_internal_paths(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeSlither();
        $tool->recordInstallState([
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'failure_reason' => 'pip_install_failed',
        ]);

        $response = $this->actingAs($admin)->getJson(route('admin.analysis-tools.install-status', $tool));

        $response->assertOk();
        $response->assertJson([
            'status' => AnalysisTool::INSTALL_STATUS_FAILED,
            'failure_reason' => 'pip_install_failed',
        ]);
        $response->assertDontSee(storage_path(), false);
        $response->assertDontSeeText('Traceback');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeSlither(array $overrides = []): AnalysisTool
    {
        return $this->makeTool(array_merge(['key' => 'slither', 'name' => 'Slither'], $overrides));
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'install-test-tool-'.uniqid(),
            'name' => 'Install Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'version_command' => '--version',
            'is_enabled' => false,
        ], $overrides));
    }
}
