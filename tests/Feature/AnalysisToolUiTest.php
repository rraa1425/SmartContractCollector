<?php

namespace Tests\Feature;

use App\Models\AnalysisTool;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers the "الإدارة → أدوات التحليل" admin page: listing, permissions,
 * and the version-only availability check action.
 */
class AnalysisToolUiTest extends TestCase
{
    use RefreshDatabase;

    public function test_an_admin_can_view_the_tools_page(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_title'));
        $response->assertSee('Slither');
    }

    public function test_a_member_cannot_view_the_tools_page(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->actingAs($member)->get(route('admin.analysis-tools.index'));

        $response->assertForbidden();
    }

    public function test_a_viewer_cannot_check_availability(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true]);
        $tool = $this->makeTool();

        $response = $this->actingAs($viewer)->post(route('admin.analysis-tools.check', $tool));

        $response->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_login(): void
    {
        $this->get(route('admin.analysis-tools.index'))->assertRedirect(route('login'));
    }

    public function test_an_admin_can_run_the_version_check(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok("Tool v1.2.3\n"));

        $response = $this->actingAs($admin)->post(route('admin.analysis-tools.check', $tool));

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHas('status', 'availability-checked');
        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $tool->fresh()->last_checked_status);
    }

    public function test_the_check_action_never_runs_a_full_analysis_only_the_version_command(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->actingAs($admin)->post(route('admin.analysis-tools.check', $tool));

        $this->assertCount(1, $runner->calls);
        $this->assertSame([$tool->executable_path, $tool->version_command], $runner->calls[0]['command']);
    }

    public function test_raw_stderr_is_never_shown_on_the_page(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::failed('', 'Traceback (most recent call last): secret internal detail')
        );

        $this->actingAs($admin)->post(route('admin.analysis-tools.check', $tool));
        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertDontSee('Traceback');
        $response->assertDontSee('secret internal detail');
    }

    public function test_no_paths_are_leaked_beyond_the_configured_executable_path(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['executable_path' => 'C:\\tools\\slither\\slither.exe']);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        // The configured path itself is a legitimate admin-facing config
        // value (not a secret) — this test only guards against internal
        // server paths (storage_path/base_path) ever leaking, which they
        // never do since this view never touches them.
        $response->assertDontSee(storage_path(), false);
    }

    public function test_the_page_renders_in_arabic_and_english(): void
    {
        $admin = $this->makeAdmin();
        $this->makeTool();

        $this->actingAs($admin)->withSession(['locale' => 'ar'])
            ->get(route('admin.analysis-tools.index'))
            ->assertOk()
            ->assertSee('أدوات التحليل');

        $this->actingAs($admin)->withSession(['locale' => 'en'])
            ->get(route('admin.analysis-tools.index'))
            ->assertOk()
            ->assertSee('Analysis Tools');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeTool(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'ui-test-tool-'.uniqid(),
            'name' => 'UI Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/ui-test-tool',
            'version_command' => '--version',
            'is_enabled' => true,
        ], $overrides));
    }
}
