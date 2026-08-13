<?php

namespace Tests\Feature;

use App\Jobs\Analysis\DispatchAnalysisRunJob;
use App\Models\AnalysisTool;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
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

        $response = $this->postWithValidCsrf($viewer, route('admin.analysis-tools.check', $tool));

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

        $response = $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));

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

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));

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

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));
        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertDontSee('Traceback');
        $response->assertDontSee('secret internal detail');
    }

    public function test_check_flash_message_reports_the_real_success_result_with_tool_name_and_version(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['name' => 'Slither', 'is_enabled' => true]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok("0.11.6\n"));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        // The success notification is no longer the generic, always-identical
        // "اكتمل فحص التوفر." — it names the tool and the confirmed version.
        $response->assertSee(__('app.analysis_tools_checked_flash_ready', ['tool' => 'Slither', 'version' => '0.11.6']));
        $response->assertDontSee(__('app.analysis_tools_checked_flash'));
    }

    public function test_check_flash_message_reports_a_safe_actionable_reason_on_failure(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['name' => 'Slither']);

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::failed('', "ModuleNotFoundError: No module named 'slither'\nat C:\\Users\\someone\\secret\\path")
        );

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_checked_flash_not_ready', [
            'tool' => 'Slither',
            'reason' => __('app.analysis_tools_details_reason_misconfigured'),
        ]));
        $response->assertDontSee('ModuleNotFoundError');
        $response->assertDontSee('C:\\Users\\someone\\secret\\path', false);
    }

    public function test_check_flash_message_distinguishes_available_but_not_enabled_from_a_real_failure(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['name' => 'Slither', 'is_enabled' => false]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok("0.11.6\n"));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.check', $tool));

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_checked_flash_available_but_disabled', ['tool' => 'Slither']));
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
    // Generic tool details/diagnostics page
    // ---------------------------------------------------------------

    public function test_an_admin_can_view_tool_details(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_details_title'));
        $response->assertSee($tool->name);
    }

    public function test_a_member_cannot_view_tool_details(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $tool = $this->makeTool();

        $response = $this->actingAs($member)->get(route('admin.analysis-tools.details', $tool));

        $response->assertForbidden();
    }

    public function test_a_guest_is_redirected_to_login_from_tool_details(): void
    {
        $tool = $this->makeTool();

        $this->get(route('admin.analysis-tools.details', $tool))->assertRedirect(route('login'));
    }

    public function test_an_unknown_tool_key_returns_not_found_on_details(): void
    {
        $admin = $this->makeAdmin();

        $response = $this->actingAs($admin)->get('/admin/analysis-tools/does-not-exist/details');

        $response->assertNotFound();
    }

    public function test_details_page_safely_renders_identity_driver_activation_configuration_detection_availability_and_readiness(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool([
            'name' => 'Diagnostics Demo Tool',
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_version' => '1.2.3',
            'last_checked_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool));

        $response->assertOk();
        $response->assertSee('Diagnostics Demo Tool');
        $response->assertSee($tool->key);
        $response->assertSee(__('app.analysis_tools_driver_'.$tool->execution_driver));
        $response->assertSee(__('app.analysis_tools_enabled_yes'));
        $response->assertSee(__('app.analysis_tools_details_config_valid'));
        $response->assertSee(__('app.analysis_tools_details_detected_yes'));
        $response->assertSee('1.2.3');
        $response->assertSee(__('app.analysis_tools_details_ready_yes'));
    }

    public function test_details_page_distinguishes_arabic_state_labels(): void
    {
        $admin = $this->makeAdmin();

        $readyTool = $this->makeTool([
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_at' => now(),
        ]);

        $this->actingAs($admin)
            ->withSession(['locale' => 'ar'])
            ->get(route('admin.analysis-tools.details', $readyTool))
            ->assertOk()
            ->assertSee('مفعّلة')
            ->assertSee('الإعداد صحيح')
            ->assertSee('مكتشفة')
            ->assertSee('جاهزة');

        $notReadyTool = $this->makeTool([
            'is_enabled' => false,
            'last_checked_status' => AnalysisTool::STATUS_UNKNOWN,
            'last_checked_at' => null,
            'executable_path' => null,
        ]);

        $this->actingAs($admin)
            ->withSession(['locale' => 'ar'])
            ->get(route('admin.analysis-tools.details', $notReadyTool))
            ->assertOk()
            ->assertSee('معطَّلة')
            ->assertSee('إعداد غير صحيح')
            ->assertSee('لم يتم الفحص')
            ->assertSee('غير جاهزة');
    }

    public function test_viewing_details_never_runs_a_command(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);

        $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool));

        $this->assertCount(0, $runner->calls);
    }

    public function test_viewing_details_never_dispatches_a_contract_analysis_job(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool));

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_recheck_calls_the_existing_availability_check_service(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok("Tool v9.9.9\n"));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.recheck', $tool));

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $tool->fresh()->last_checked_status);
        $this->assertSame('Tool v9.9.9', $tool->fresh()->last_checked_version);
    }

    public function test_recheck_redirects_back_to_details_with_a_useful_message(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $response = $this->postWithValidCsrf($admin, route('admin.analysis-tools.recheck', $tool));

        $response->assertRedirect(route('admin.analysis-tools.details', $tool));
        $response->assertSessionHas('status', 'availability-checked');

        // The flash message reflects this check's actual result (tool name,
        // ready, confirmed version) — not the old always-identical generic
        // "تم إعادة فحص التوفر لهذه الأداة." text.
        $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool))
            ->assertOk()
            ->assertSee(__('app.analysis_tools_checked_flash_ready', ['tool' => $tool->name, 'version' => 'v1.0']));
    }

    public function test_a_member_cannot_trigger_recheck(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $tool = $this->makeTool();

        $response = $this->postWithValidCsrf($member, route('admin.analysis-tools.recheck', $tool));

        $response->assertForbidden();
    }

    public function test_a_guest_cannot_trigger_recheck(): void
    {
        $tool = $this->makeTool();

        $this->postWithValidCsrf(null, route('admin.analysis-tools.recheck', $tool))
            ->assertRedirect(route('login'));
    }

    public function test_recheck_never_dispatches_a_contract_analysis_job(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.recheck', $tool));

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_recheck_ignores_any_command_or_path_supplied_in_the_request(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.recheck', $tool), [
            'command' => 'rm -rf /',
            'executable_path' => '/tmp/evil',
            'version_command' => '&& curl attacker.example',
        ]);

        // Only the trusted, already-configured executable_path/version_command
        // are ever used — request input is never read by recheck().
        $this->assertSame([$tool->executable_path, $tool->version_command], $runner->calls[0]['command']);
    }

    public function test_details_page_never_shows_raw_stderr_or_sensitive_values(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::failed('', 'Traceback (most recent call last): secret internal detail')
        );

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.recheck', $tool));
        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.details', $tool));

        $response->assertOk();
        $response->assertDontSee('Traceback');
        $response->assertDontSee('secret internal detail');
        $response->assertDontSee(storage_path(), false);
    }

    public function test_the_tools_index_still_shows_a_details_link_for_every_tool(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool();

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_details_action'));
        $response->assertSee(route('admin.analysis-tools.details', $tool), false);
    }

    // ---------------------------------------------------------------
    // Activation / deactivation + readiness authority
    // ---------------------------------------------------------------

    public function test_an_admin_can_enable_an_available_tool(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['is_enabled' => false]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok("Tool v1.0.0\n"));

        $response = $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), [
            'enabled' => '1',
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHas('status', 'tool-enabled');
        $this->assertTrue($tool->fresh()->is_enabled);
        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $tool->fresh()->last_checked_status);
    }

    public function test_enabling_runs_only_the_trusted_version_availability_check(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['is_enabled' => false]);

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), ['enabled' => '1']);

        $this->assertCount(1, $runner->calls);
        $this->assertSame([$tool->executable_path, $tool->version_command], $runner->calls[0]['command']);
    }

    public function test_an_unavailable_tool_remains_disabled_after_a_failed_enable_attempt(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['is_enabled' => false]);

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::failed('', 'not found')
        );

        $response = $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), [
            'enabled' => '1',
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHasErrors('activation');
        $this->assertFalse($tool->fresh()->is_enabled);
    }

    public function test_an_admin_can_disable_an_enabled_tool(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool([
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_at' => now(),
        ]);

        $runner = app(AnalysisCommandRunnerContract::class);

        $response = $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), [
            'enabled' => '0',
        ]);

        $response->assertRedirect(route('admin.analysis-tools.index'));
        $response->assertSessionHas('status', 'tool-disabled');
        $this->assertFalse($tool->fresh()->is_enabled);
        // Disabling never re-probes the tool — no command is ever run.
        $this->assertCount(0, $runner->calls);
    }

    public function test_a_member_cannot_enable_or_disable_a_tool(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $tool = $this->makeTool(['is_enabled' => false]);

        $this->postWithValidCsrf($member, route('admin.analysis-tools.activation', $tool), ['enabled' => '1'])
            ->assertForbidden();
        $this->assertFalse($tool->fresh()->is_enabled);
    }

    public function test_a_viewer_cannot_enable_or_disable_a_tool(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true]);
        $tool = $this->makeTool(['is_enabled' => true]);

        $this->postWithValidCsrf($viewer, route('admin.analysis-tools.activation', $tool), ['enabled' => '0'])
            ->assertForbidden();
        $this->assertTrue($tool->fresh()->is_enabled);
    }

    public function test_a_guest_is_redirected_to_login_for_activation(): void
    {
        $tool = $this->makeTool(['is_enabled' => false]);

        $this->postWithValidCsrf(null, route('admin.analysis-tools.activation', $tool), ['enabled' => '1'])
            ->assertRedirect(route('login'));
        $this->assertFalse($tool->fresh()->is_enabled);
    }

    public function test_poisoned_command_path_and_driver_fields_are_ignored_on_activation(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['is_enabled' => false]);
        $originalPath = $tool->executable_path;
        $originalCommand = $tool->version_command;

        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), [
            'enabled' => '1',
            'key' => 'evil-key',
            'driver' => AnalysisTool::DRIVER_DOCKER,
            'executable_path' => '/tmp/evil',
            'docker_image' => 'evil/image',
            'version_command' => '&& curl attacker.example',
            'default_timeout_seconds' => 999999,
        ]);

        $fresh = $tool->fresh();
        $this->assertSame($tool->key, $fresh->key);
        $this->assertSame(AnalysisTool::DRIVER_LOCAL_PROCESS, $fresh->execution_driver);
        $this->assertSame($originalPath, $fresh->executable_path);
        $this->assertNull($fresh->docker_image);
        $this->assertSame($originalCommand, $fresh->version_command);
        $this->assertSame(120, $fresh->default_timeout_seconds);
        $this->assertSame([$originalPath, $originalCommand], $runner->calls[0]['command']);
    }

    public function test_activation_never_dispatches_a_contract_analysis_job(): void
    {
        Queue::fake();

        $admin = $this->makeAdmin();
        $tool = $this->makeTool(['is_enabled' => false]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('v1.0'));

        $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), ['enabled' => '1']);
        $this->postWithValidCsrf($admin, route('admin.analysis-tools.activation', $tool), ['enabled' => '0']);

        Queue::assertNotPushed(DispatchAnalysisRunJob::class);
    }

    public function test_viewing_the_tools_index_never_executes_a_command(): void
    {
        $admin = $this->makeAdmin();
        $this->makeTool();

        $runner = app(AnalysisCommandRunnerContract::class);

        $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $this->assertCount(0, $runner->calls);
    }

    public function test_readiness_is_false_when_available_but_disabled(): void
    {
        $tool = $this->makeTool([
            'is_enabled' => false,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_at' => now(),
        ]);

        $this->assertFalse(app(AnalysisToolRegistry::class)->isReady($tool));
    }

    public function test_readiness_is_false_when_enabled_but_unavailable(): void
    {
        $tool = $this->makeTool([
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_MISCONFIGURED,
            'last_checked_at' => now(),
        ]);

        $this->assertFalse(app(AnalysisToolRegistry::class)->isReady($tool));
    }

    public function test_readiness_is_true_only_when_enabled_and_available(): void
    {
        $tool = $this->makeTool([
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_at' => now(),
        ]);

        $this->assertTrue(app(AnalysisToolRegistry::class)->isReady($tool));
    }

    public function test_index_headers_and_row_status_meanings_are_consistent(): void
    {
        $admin = $this->makeAdmin();

        // Reproduces the exact reported contradiction: an admin-configured
        // but never-successfully-checked tool must show as unavailable,
        // disabled, and not ready — all three, consistently, never a
        // stray "ready"/green state anywhere on the row.
        $tool = $this->makeTool([
            'is_enabled' => false,
            'last_checked_status' => AnalysisTool::STATUS_MISCONFIGURED,
            'last_checked_at' => now(),
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));

        $response->assertOk();
        $response->assertSee(__('app.analysis_tools_col_availability'));
        $response->assertSee(__('app.analysis_tools_col_activation'));
        $response->assertSee(__('app.analysis_tools_col_readiness'));
        $response->assertSee(__('app.analysis_tools_status_misconfigured'));
        $response->assertSee(__('app.analysis_tools_enabled_no'));
        $response->assertSee(__('app.analysis_tools_details_ready_no'));

        $this->assertFalse(app(AnalysisToolRegistry::class)->isReady($tool));
    }

    public function test_index_row_has_exactly_ten_cells_with_version_and_readiness_each_shown_once(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool([
            'name' => 'Slither',
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_version' => '0.11.6',
            'last_checked_at' => now(),
        ]);

        $expectedReady = app(AnalysisToolRegistry::class)->isReady($tool->fresh());

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
        $response->assertOk();

        $html = $response->getContent();

        preg_match('/<thead>.*?<\/thead>/s', $html, $theadMatch);
        $this->assertNotEmpty($theadMatch, 'Could not find the table <thead>.');
        $this->assertSame(10, preg_match_all('/<th(?:>|\s)/', $theadMatch[0]), 'Header must define exactly 10 columns.');

        preg_match(
            '/<tr data-analysis-tool-row data-tool-key="'.preg_quote($tool->key, '/').'">(.*?)<\/tr>/s',
            $html,
            $rowMatch
        );
        $this->assertNotEmpty($rowMatch, 'Could not find the Slither row in the rendered page.');
        $rowHtml = $rowMatch[1];

        $this->assertSame(10, substr_count($rowHtml, '<td'), 'Tool row must render exactly 10 direct <td> cells.');

        $cells = preg_split('/<td[^>]*>/', $rowHtml);
        array_shift($cells);
        $this->assertCount(10, $cells);

        // Version (column 5, index 4) — and nowhere else in the row.
        $this->assertStringContainsString('0.11.6', $cells[4]);
        foreach ([0, 1, 2, 3, 5, 6, 7, 8, 9] as $i) {
            $this->assertStringNotContainsString('0.11.6', $cells[$i], "Version leaked into cell index {$i}.");
        }

        // Actions (column 10, index 9) is the last cell — nothing follows it in the row.
        $lastTdEnd = strripos($rowHtml, '</td>');
        $this->assertSame('', trim(substr($rowHtml, $lastTdEnd + strlen('</td>'))), 'No markup may exist after the Actions cell.');

        // Readiness is shown exactly once and reflects only AnalysisToolRegistry::isReady().
        $readyLabel = $expectedReady
            ? __('app.analysis_tools_details_ready_yes')
            : __('app.analysis_tools_details_ready_no');
        $this->assertSame(1, substr_count($rowHtml, $readyLabel), 'Readiness badge must appear exactly once per row.');
        $this->assertStringContainsString($readyLabel, $cells[7]);
    }

    public function test_a_stale_d2_install_snapshot_never_leaks_into_the_live_version_or_availability_columns(): void
    {
        // Reproduces the exact reported scenario: a tool was successfully
        // installed by the D2 one-click flow yesterday (config['install']
        // frozen at status=installed, version=0.11.6 — a historical audit
        // fact that legitimately never changes on its own), but the most
        // recent live "فحص التوفر" afterwards genuinely failed (e.g. a
        // ModuleNotFoundError under the web server's environment). The
        // Version/Availability/Readiness columns must reflect only the
        // fresh, current last_checked_status/last_checked_version/
        // isReady() result — never the frozen install-time snapshot,
        // which is fully independent of it.
        $admin = $this->makeAdmin();
        $tool = $this->makeTool([
            'name' => 'Slither',
            'is_enabled' => false,
            'last_checked_status' => AnalysisTool::STATUS_MISCONFIGURED,
            'last_checked_version' => null,
            'last_checked_at' => now(),
            'config' => [
                'install' => [
                    'status' => 'installed',
                    'started_at' => now()->subDay()->toIso8601String(),
                    'ended_at' => now()->subDay()->toIso8601String(),
                    'version' => '0.11.6',
                    'executable_path' => '/usr/local/bin/slither',
                    'failure_reason' => null,
                    'manual_command' => null,
                ],
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.analysis-tools.index'));
        $response->assertOk();

        $html = $response->getContent();
        preg_match(
            '/<tr data-analysis-tool-row data-tool-key="'.preg_quote($tool->key, '/').'">(.*?)<\/tr>/s',
            $html,
            $rowMatch
        );
        $this->assertNotEmpty($rowMatch);
        $rowHtml = $rowMatch[1];
        $cells = preg_split('/<td[^>]*>/', $rowHtml);
        array_shift($cells);

        // Version column (index 4): "—", never the frozen install-time 0.11.6.
        $this->assertStringNotContainsString('0.11.6', $cells[4]);

        // Availability column (index 5): the real, current status.
        $this->assertStringContainsString(__('app.analysis_tools_status_misconfigured'), $cells[5]);

        // Readiness column (index 7): not ready — never derived from the
        // installation snapshot alone.
        $this->assertStringContainsString(__('app.analysis_tools_details_ready_no'), $cells[7]);
        $this->assertFalse(app(AnalysisToolRegistry::class)->isReady($tool->fresh()));
    }

    public function test_details_page_shows_the_activation_control_and_correct_states(): void
    {
        $admin = $this->makeAdmin();
        $tool = $this->makeTool([
            'is_enabled' => false,
            'last_checked_status' => AnalysisTool::STATUS_MISCONFIGURED,
            'last_checked_at' => now(),
        ]);

        $this->actingAs($admin)
            ->withSession(['locale' => 'ar'])
            ->get(route('admin.analysis-tools.details', $tool))
            ->assertOk()
            ->assertSee(__('app.analysis_tools_activation_enable_button'))
            ->assertSee(__('app.analysis_tools_details_config_valid_but_unavailable'))
            ->assertSee(__('app.analysis_tools_details_ready_no'))
            ->assertSee(__('app.analysis_tools_details_explain_title'));

        $enabledAvailable = $this->makeTool([
            'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE,
            'last_checked_at' => now(),
        ]);

        $this->actingAs($admin)
            ->withSession(['locale' => 'en'])
            ->get(route('admin.analysis-tools.details', $enabledAvailable))
            ->assertOk()
            ->assertSee(__('app.analysis_tools_activation_disable_button'))
            ->assertSee(__('app.analysis_tools_details_ready_yes'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Submits a POST with a valid CSRF token, exercising the project's
     * real ValidateCsrfToken middleware exactly as a browser would — the
     * same session token is written into the test session and paired
     * with an identical '_token' field on the request body, so CSRF
     * validation genuinely passes rather than being bypassed, excluded,
     * or disabled. $user is optional so guest requests (no actingAs())
     * still carry a valid token and reach the auth middleware afterward,
     * exactly as ContractAnalysisTest's own POST tests require of
     * VerifyCsrfToken elsewhere in this project. Any extra $data (e.g. a
     * poisoned "command"/"executable_path" field in an adversarial test)
     * is preserved as-is; only the '_token' field is added alongside it.
     */
    private function postWithValidCsrf(?User $user, string $url, array $data = [])
    {
        $token = 'test-csrf-token';

        $request = $this->withSession(['_token' => $token]);

        if ($user !== null) {
            $request = $request->actingAs($user);
        }

        return $request->post($url, array_merge($data, ['_token' => $token]));
    }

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
