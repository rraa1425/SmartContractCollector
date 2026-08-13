<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QueueWorkerCommandRunnerContract;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeQueueWorkerCommandRunner;
use Tests\TestCase;

/**
 * Covers the admin-only "إعادة إنشاء إعدادات Queue Worker" action (POST
 * /admin/queue-worker/recreate — App\Http\Controllers\Admin\
 * QueueWorkerController::recreate() / App\Services\
 * QueueWorkerUiStatusService::recreateConfiguration()).
 *
 * This is the exact confirmed defect this action was fixed for: the
 * Windows Scheduled Task could still point at a stale, previous-project
 * .bat (e.g. `C:\laragon\www\rj14\...\run-worker.bat`) after `schtasks
 * /Change` (or, before this fix, even a superficially "successful"
 * `/Create`) reported success without the Action genuinely updating —
 * every test below proves success is reported ONLY when a fresh read-back
 * from Windows (`schtasks /Query /TN ... /XML`) confirms the task's
 * action really does point at the freshly generated run-worker.bat for
 * THIS project (never a hardcoded path).
 *
 * Controller-behavior tests assert directly on the POST response's
 * flashed session value (assertSessionHas — the same convention already
 * used by AnalysisToolUiTest.php for this project's other redirect+flash
 * actions), and a separate small set of tests proves the admin view
 * actually renders that flashed value correctly (seeded directly via
 * withSession(), independent of the controller).
 *
 * Deliberately does not touch, re-test, or depend on install() (POST
 * /queue-worker/install) or start() (POST /queue-worker/start) — see
 * QueueWorkerUiTest.php/QueueWorkerAdminTest.php for those, both left
 * unmodified by this fix.
 */
class QueueWorkerRecreateTest extends TestCase
{
    use RefreshDatabase;

    private function fakeRunner(): FakeQueueWorkerCommandRunner
    {
        $fake = new FakeQueueWorkerCommandRunner();
        $this->app->instance(QueueWorkerCommandRunnerContract::class, $fake);

        return $fake;
    }

    private function setOs(string $os): void
    {
        config(['queue_worker_ui.os' => $os]);
    }

    private function fakePhpBinary(): string
    {
        $path = storage_path('app/qwr-fixture/php.exe');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');
        config(['queue_worker_ui.php_binary' => $path]);

        return $path;
    }

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    protected function tearDown(): void
    {
        foreach ([storage_path('app/queue-worker'), storage_path('app/qwr-fixture')] as $directory) {
            if (is_dir($directory)) {
                foreach (glob($directory.DIRECTORY_SEPARATOR.'*') ?: [] as $file) {
                    @unlink($file);
                }
                @rmdir($directory);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Authorization — same conventions as the rest of the admin area.
    // ---------------------------------------------------------------

    public function test_guest_is_redirected_to_login(): void
    {
        $response = $this->post(route('admin.queue-worker.recreate'));

        $response->assertRedirect(route('login'));
    }

    public function test_a_regular_member_gets_403(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $response = $this->actingAs($member)->post(route('admin.queue-worker.recreate'));

        $response->assertForbidden();
    }

    // ---------------------------------------------------------------
    // The confirmed defect: a "successful" schtasks command whose actual
    // registered action still does not match the current project.
    // ---------------------------------------------------------------

    /**
     * The exact reported defect, reproduced: `schtasks /Create /F` returns
     * exit code 0, but the immediate read-back still shows the task's
     * action pointing at the old rj14 project. This must be reported as a
     * FAILURE (ok: false) — never a bare trust of the command's own exit
     * code — and must carry both the expected and actual paths.
     */
    public function test_recreation_is_reported_as_failed_when_the_read_back_action_still_points_at_the_old_project(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $batPath = storage_path('app/queue-worker/run-worker.bat');

        $staleRj14Path = 'C:\\laragon\\www\\rj14\\storage\\app\\queue-worker\\run-worker.bat';

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok(
            '<Task><Actions><Exec><Command>'.$staleRj14Path.'</Command></Exec></Actions></Task>'
        )); // read-back /Query /XML — still the OLD path

        $admin = $this->makeAdmin();
        $response = $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $response->assertRedirect(route('admin.queue-worker.index'));
        $response->assertSessionHas('queue_worker_recreate_result', function (array $result) use ($batPath, $staleRj14Path) {
            return $result['ok'] === false
                && $result['reason'] === 'task_tr_mismatch'
                && $result['matches'] === false
                && $result['started'] === false
                && $result['expected_action'] === $batPath
                && $result['actual_action'] === $staleRj14Path;
        });

        // Exactly /Create then the read-back /Query — never /Run, never a
        // second attempt against any other task.
        $this->assertCount(2, $fake->calls);
        $this->assertContains('/Create', $fake->calls[0]['command']);
        $this->assertContains('/Query', $fake->calls[1]['command']);
        foreach ($fake->calls as $call) {
            $this->assertNotContains('/Run', $call['command']);
        }
    }

    /**
     * The success path: /Create succeeds and the read-back genuinely
     * confirms the task now points at the freshly generated .bat for the
     * CURRENT project.
     */
    public function test_recreation_succeeds_when_the_read_back_action_matches_the_freshly_generated_bat(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $batPath = storage_path('app/queue-worker/run-worker.bat');

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok(
            '<Task><Actions><Exec><Command>'.$batPath.'</Command></Exec></Actions></Task>'
        )); // read-back — matches

        $admin = $this->makeAdmin();
        $response = $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $response->assertRedirect(route('admin.queue-worker.index'));
        $response->assertSessionHas('queue_worker_recreate_result', function (array $result) use ($batPath) {
            return $result['ok'] === true
                && $result['reason'] === null
                && $result['matches'] === true
                && $result['started'] === false
                && $result['expected_action'] === $batPath
                && $result['actual_action'] === $batPath;
        });

        $this->assertCount(2, $fake->calls);
        foreach ($fake->calls as $call) {
            $this->assertNotContains('/Run', $call['command']);
        }
    }

    /**
     * `schtasks /Create` itself returning a non-zero exit is a failure
     * regardless of what the read-back would show — never trusted as a
     * partial success.
     */
    public function test_recreation_fails_when_the_create_command_itself_fails(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();

        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: Something went wrong.', 1)); // /Create fails
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: The system cannot find the file specified.', 1)); // read-back

        $admin = $this->makeAdmin();
        $response = $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $response->assertSessionHas('queue_worker_recreate_result', function (array $result) {
            return $result['ok'] === false && $result['reason'] === 'command_failed';
        });
    }

    public function test_recreation_reports_permission_denied_distinctly(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();

        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: Access is denied.', 1)); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', '', 1)); // read-back

        $admin = $this->makeAdmin();
        $response = $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $response->assertSessionHas('queue_worker_recreate_result', function (array $result) {
            return $result['ok'] === false && $result['reason'] === 'permission_denied';
        });
    }

    public function test_unsupported_on_non_windows(): void
    {
        $this->setOs('linux');
        $this->fakeRunner();

        $admin = $this->makeAdmin();
        $response = $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $response->assertSessionHas('queue_worker_recreate_result', function (array $result) {
            return $result['ok'] === false && $result['reason'] === 'unsupported';
        });
    }

    // ---------------------------------------------------------------
    // Never touches any Scheduled Task other than the one configured name,
    // and never starts the worker.
    // ---------------------------------------------------------------

    public function test_only_the_exact_configured_task_name_is_ever_referenced(): void
    {
        config(['queue_worker_ui.windows_task_name' => 'Custom Queue Worker Task']);
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $batPath = storage_path('app/queue-worker/run-worker.bat');

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS'));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok(
            '<Task><Actions><Exec><Command>'.$batPath.'</Command></Exec></Actions></Task>'
        ));

        $admin = $this->makeAdmin();
        $this->actingAs($admin)->post(route('admin.queue-worker.recreate'));

        $this->assertNotEmpty($fake->calls);
        foreach ($fake->calls as $call) {
            $this->assertContains('Custom Queue Worker Task', $call['command']);
        }
    }

    // ---------------------------------------------------------------
    // The admin view genuinely renders the flashed result — seeded
    // directly via withSession() so this is independent of the
    // controller/service tests above (a template bug would fail here even
    // if the service logic above is entirely correct).
    // ---------------------------------------------------------------

    public function test_the_admin_view_renders_a_failed_recreation_without_a_success_message(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $staleRj14Path = 'C:\\laragon\\www\\rj14\\storage\\app\\queue-worker\\run-worker.bat';
        $batPath = storage_path('app/queue-worker/run-worker.bat');

        $admin = $this->makeAdmin();
        $response = $this->withSession([
            'queue_worker_recreate_result' => [
                'ok' => false,
                'reason' => 'task_tr_mismatch',
                'task_name' => 'Smart Contract Collector Queue Worker',
                'bat_path' => $batPath,
                'expected_action' => $batPath,
                'actual_action' => $staleRj14Path,
                'matches' => false,
                'started' => false,
            ],
        ])->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-recreate-result="failure"', false);
        $response->assertSee(__('app.admin_queue_worker_recreate_failed_task_tr_mismatch'));
        $response->assertSee($staleRj14Path);
        $response->assertSee($batPath);
        $response->assertDontSee(__('app.admin_queue_worker_recreate_success'));
    }

    public function test_the_admin_view_renders_a_successful_recreation_with_started_no(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $batPath = storage_path('app/queue-worker/run-worker.bat');

        $admin = $this->makeAdmin();
        $response = $this->withSession([
            'queue_worker_recreate_result' => [
                'ok' => true,
                'reason' => null,
                'task_name' => 'Smart Contract Collector Queue Worker',
                'bat_path' => $batPath,
                'expected_action' => $batPath,
                'actual_action' => $batPath,
                'matches' => true,
                'started' => false,
            ],
        ])->actingAs($admin)->get(route('admin.queue-worker.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-recreate-result="success"', false);
        $response->assertSee(__('app.admin_queue_worker_recreate_success'));
        $response->assertSee(__('app.admin_queue_worker_recreate_value_no'));
    }
}
