<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerProcessDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeQueueWorkerCommandRunner;
use Tests\TestCase;

/**
 * Covers "الإدارة → إدارة Queue Worker" (App\Http\Controllers\Admin\
 * QueueWorkerController, App\Services\QueueWorkerUiStatusService::
 * adminDiagnostics(), resources/views/admin/queue-worker/index.blade.php).
 *
 * This page is READ-ONLY on its own. "تشغيل Queue Worker" submits to the
 * exact same POST /queue-worker/start route already covered end-to-end by
 * QueueWorkerUiTest, so this file does not re-test start() from scratch.
 *
 * "إعادة إنشاء إعدادات Queue Worker" ("Recovery" below) has its own
 * dedicated route/action (POST /admin/queue-worker/recreate — App\Http\
 * Controllers\Admin\QueueWorkerController::recreate() / App\Services\
 * QueueWorkerUiStatusService::recreateConfiguration()), deliberately
 * separate from POST /queue-worker/install: install() ALSO backs the
 * general-access "تثبيت وتشغيل Queue Worker" button elsewhere (/collect,
 * the shared banner), whose established install-then-start behavior is
 * unchanged and still covered by QueueWorkerUiTest. The "recovery_action_*"
 * tests below call route('queue-worker.install') directly to prove
 * install()'s own STOPPED/MISSING repair branches are unaffected by this
 * split; see QueueWorkerRecreateTest.php for the admin-only recreate()
 * action's own coverage (never starts the worker, verifies the Scheduled
 * Task's action by reading it back from Windows before ever reporting
 * success).
 */
class QueueWorkerAdminTest extends TestCase
{
    use RefreshDatabase;

    private function fakeRunner(): FakeQueueWorkerCommandRunner
    {
        $fake = new FakeQueueWorkerCommandRunner();
        $this->app->instance(QueueWorkerCommandRunnerContract::class, $fake);
        $this->app->instance(QueueWorkerProcessDetector::class, $this->neverMatchingProcessDetector());

        // start() pauses briefly for real between launching run-worker.bat
        // and re-checking the live process — zero here so this suite
        // never pays that wait in real time (see App\Services\
        // QueueWorkerUiStatusService::waitForConfirmation()).
        config(['queue_worker_ui.start_confirmation_wait_seconds' => 0]);

        return $fake;
    }

    private function bindRealProcessDetector(): void
    {
        $this->app->instance(
            QueueWorkerProcessDetector::class,
            new QueueWorkerProcessDetector(
                $this->app->make(QueueWorkerCommandRunnerContract::class),
            ),
        );
    }

    private function neverMatchingProcessDetector(): QueueWorkerProcessDetector
    {
        return new class extends QueueWorkerProcessDetector {
            public function __construct()
            {
            }

            public function isWorkerRunningForProject(string $projectPath): bool
            {
                return false;
            }
        };
    }

    /**
     * Mirrors Tests\Feature\QueueWorkerUiTest::processQueryJson() — the
     * exact JSON shape `Get-CimInstance ... | ConvertTo-Json` produces
     * for the given processes (see App\Services\QueueWorkerProcessDetector).
     *
     * @param  list<array{ProcessId: int, CommandLine: string}>  $processes
     */
    private function processQueryJson(array $processes): string
    {
        if ($processes === []) {
            return '';
        }

        return json_encode(count($processes) === 1 ? $processes[0] : $processes);
    }

    private function setOs(string $os): void
    {
        config(['queue_worker_ui.os' => $os]);
    }

    private function fakePhpBinary(): string
    {
        $path = storage_path('app/qwt-fixture/php.exe');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');
        config(['queue_worker_ui.php_binary' => $path]);

        return $path;
    }

    protected function tearDown(): void
    {
        foreach ([storage_path('app/queue-worker'), storage_path('app/qwt-fixture')] as $directory) {
            if (is_dir($directory)) {
                foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($directory);
            }
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Admin-only access
    // -----------------------------------------------------------------

    public function test_guest_is_redirected_from_admin_queue_worker_page_to_login(): void
    {
        $response = $this->get(route('admin.queue-worker.index'));

        $response->assertRedirect(route('login'));
    }

    public function test_regular_authenticated_user_gets_403_on_admin_queue_worker_page(): void
    {
        $user = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($user)->get(route('admin.queue-worker.index'));

        $response->assertStatus(403);
    }

    public function test_admin_can_open_the_queue_worker_admin_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(__('app.admin_queue_worker_title'));
    }

    // -----------------------------------------------------------------
    // Diagnostics content (Windows)
    // -----------------------------------------------------------------

    /**
     * Every discovery value shown on this page comes straight from
     * base_path()/storage_path()/QueueWorkerInstaller — never a
     * hardcoded string — so the page keeps working verbatim if the
     * project is ever moved to a different folder/name.
     */
    public function test_admin_page_shows_discovery_details_derived_from_base_path_and_storage_path(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(realpath(base_path()) ?: base_path());
        $response->assertSee($fakePhpBinary, false);
        $response->assertSee($batPath, false);
    }

    /**
     * The admin page shows whether "healthy" actually came from a real
     * php.exe process for this project (App\Services\
     * QueueWorkerProcessDetector) as its own distinct field, so an
     * admin can tell a genuinely-running worker apart from one that
     * only looks healthy because schtasks itself reports "Running".
     */
    public function test_admin_page_shows_live_process_detected_yes_when_a_real_process_matches(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 42, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(__('app.admin_queue_worker_field_live_process_detected'));
        $response->assertSee(__('app.admin_queue_worker_value_yes'));
    }

    /**
     * No live process found (only schtasks itself, or nothing at all,
     * confirms the status) => the field reads "no", never silently
     * omitted or conflated with the overall status badge.
     */
    public function test_admin_page_shows_live_process_detected_no_when_only_schtasks_confirms_status(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([])));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(__('app.admin_queue_worker_field_live_process_detected'));
        $response->assertSee(__('app.admin_queue_worker_value_no'));
    }

    /**
     * No hardcoded project path: the page's own output is built purely
     * from runtime-resolved base_path()/storage_path() values, so it
     * never contains a stale/previous project folder name (the exact
     * class of bug this whole feature exists to prevent — e.g. a leftover
     * "legacy-project" folder name surviving a project rename/move).
     */
    public function test_admin_page_never_contains_a_hardcoded_previous_project_folder_name(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertDontSee('legacy-project');
    }

    public function test_admin_diagnostics_reports_bat_missing_and_tr_unknown_when_nothing_is_installed_yet(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(
            FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)
        );

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(__('app.admin_queue_worker_value_no'));
    }

    // -----------------------------------------------------------------
    // Linux: hide Windows-only tools, show Supervisor status instead
    // -----------------------------------------------------------------

    public function test_admin_page_on_linux_hides_windows_only_fields_and_buttons(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok('queue-worker RUNNING pid 123, uptime 0:01:00'));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(__('app.admin_queue_worker_linux_title'));
        $response->assertDontSee(__('app.admin_queue_worker_field_bat_path'));
        $response->assertDontSee(__('app.admin_queue_worker_field_task_to_run'));
        $response->assertDontSee(__('app.queue_worker_start_button'));
        $response->assertDontSee(__('app.admin_queue_worker_recover_button'));
    }

    // -----------------------------------------------------------------
    // install()'s own STOPPED/MISSING repair branches, exercised directly
    // via route('queue-worker.install') — still self-healing, still never
    // touches a genuinely running worker. No longer what this admin page's
    // own "إعادة إنشاء إعدادات Queue Worker" button triggers (see
    // QueueWorkerRecreateTest.php for that), but install() itself, and the
    // general-access "تثبيت وتشغيل Queue Worker" button elsewhere that
    // still relies on this exact behavior, are both unchanged.
    // -----------------------------------------------------------------

    /**
     * Missing run-worker.bat => install()'s repair path creates it — kept
     * here to prove install() itself (still used by the general-access
     * "تثبيت وتشغيل Queue Worker" button elsewhere) is unaffected by the
     * admin recreate() split.
     */
    public function test_recovery_action_creates_a_missing_run_worker_bat_file(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $this->assertFileDoesNotExist($batPath);

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>".$batPath."</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'success']);
        $this->assertFileExists($batPath);
        $this->assertStringContainsString($fakePhpBinary, file_get_contents($batPath));
    }

    /**
     * Stale /TR (points at an old/nonexistent .bat, e.g. after the
     * project moved) => Recovery corrects it via `schtasks /Change`
     * before /Run, never just /Run against the stale path.
     */
    public function test_recovery_action_fixes_a_stale_scheduled_task_tr(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        $staleBatPath = storage_path('app/qwt-fixture/stale-oldpath-run-worker.bat');
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>".$staleBatPath."</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Change
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'success']);
        $this->assertCount(4, $fake->calls);
        $this->assertContains('/Change', $fake->calls[2]['command']);
        $this->assertContains('/Run', $fake->calls[3]['command']);
    }

    /**
     * Missing Scheduled Task entirely => Recovery creates it (writes the
     * bat, `schtasks /Create`, verifies via a fresh /Query, then /Run).
     */
    public function test_recovery_action_creates_a_missing_scheduled_task_then_runs_it(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // missing
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // post-create /Query
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'success']);
        $this->assertCount(4, $fake->calls);
        $this->assertContains('/Create', $fake->calls[1]['command']);
        $this->assertContains('/Run', $fake->calls[3]['command']);
    }

    /**
     * A genuinely running worker => Recovery does nothing (no /Create,
     * /Change, /Run, or taskkill) and never starts a second process —
     * matches this page's own "لا يفعل شيئًا إن كان Worker يعمل بالفعل"
     * hint text.
     */
    public function test_recovery_action_never_touches_an_already_running_worker(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 42, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'already_running']);
        $this->assertCount(1, $fake->calls);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
        $this->assertNotContains('/Change', $fake->calls[0]['command']);
        $this->assertNotContains('taskkill', $fake->calls[0]['command']);
    }

    /**
     * "تشغيل Queue Worker" pressed from this page's context, as an AJAX
     * request, must not redirect — start() launches directly and
     * confirms synchronously now (no Scheduled Task, no modal/polling
     * involved for this button at all — see resources/views/partials/
     * queue-worker-start-inline.blade.php), but the response must still
     * be JSON, never a page navigation.
     */
    public function test_start_action_from_the_admin_page_as_json_request_does_not_redirect(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 42, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->postJson(route('queue-worker.start'));

        $response->assertOk();
        $response->assertJson(['ok' => false, 'reason' => 'already_running']);
    }

    // -----------------------------------------------------------------
    // The shared modal partial is included by this page too
    // -----------------------------------------------------------------

    /**
     * The shared modal partial is still @include-d on this page (it is a
     * @once partial reused elsewhere, e.g. /collect's own install() form),
     * even though nothing on THIS page triggers it any more — see the next
     * test. The Recovery button now posts to its own dedicated route
     * (App\Http\Controllers\Admin\QueueWorkerController::recreate()) as a
     * plain, non-AJAX form, precisely because that action never makes the
     * worker "healthy" and so does not fit the modal's poll-until-healthy
     * assumption.
     */
    public function test_admin_page_includes_the_shared_queue_worker_modal(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee('id="queueWorkerModal"', false);
    }

    /**
     * The Recovery ("إعادة إنشاء إعدادات Queue Worker") button posts to
     * its own dedicated admin-only route — a plain form submit, not the
     * shared AJAX-modal action class, and never the same route as the
     * general-access "تثبيت وتشغيل Queue Worker" button (POST
     * /queue-worker/install), which is expected to keep starting the
     * worker afterward and must not be affected by this change.
     */
    public function test_admin_page_recovery_button_posts_to_its_own_dedicated_route(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee(route('admin.queue-worker.recreate'), false);
        $response->assertDontSee('queue-worker-action-form', false);
    }

    /**
     * The admin page's own "تشغيل Queue Worker" button is wired exactly
     * like every other one — plain AJAX, never the confirmation modal —
     * even though the Recovery button right next to it still is. There
     * is nowhere further to navigate to from here either way.
     */
    public function test_admin_page_start_button_is_not_wired_to_the_confirmation_modal(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $admin = User::factory()->create(['is_admin' => true]);
        $response = $this->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee('queue-worker-start-inline-form', false);
    }
}
