<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\QueueWorkerCommandRunnerContract;
use App\Services\QueueWorkerPhpCliDetector;
use App\Services\QueueWorkerProcessDetector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Mockery;
use Symfony\Component\Process\ExecutableFinder;
use Tests\Support\FakeQueueWorkerCommandRunner;
use Tests\TestCase;

/**
 * Covers the real Queue Worker status detection + banner (shared layout) +
 * card (/collect page) — see App\Services\QueueWorkerUiStatusService /
 * App\Services\QueueWorkerCommandRunnerContract / App\Http\Controllers\
 * QueueWorkerController.
 *
 * Every test binds Tests\Support\FakeQueueWorkerCommandRunner instead of
 * the real Symfony-Process-backed implementation — no test in this file
 * depends on a real Windows Scheduled Task or a real Supervisor program
 * existing on the machine running the suite, per the task's own
 * instruction. Each fake result is queued in the exact order the service
 * is expected to call the runner.
 */
class QueueWorkerUiTest extends TestCase
{
    use RefreshDatabase;

    private function fakeRunner(): FakeQueueWorkerCommandRunner
    {
        $fake = new FakeQueueWorkerCommandRunner();
        $this->app->instance(QueueWorkerCommandRunnerContract::class, $fake);

        // start() pauses for real between launching run-worker.bat and
        // re-checking the live process (see QueueWorkerUiStatusService::
        // waitForConfirmation()) — zero here so the suite never actually
        // pays that wait in real time; production keeps its own default
        // (config/queue_worker_ui.php start_confirmation_wait_seconds).
        config(['queue_worker_ui.start_confirmation_wait_seconds' => 0]);

        // Neutralise the live-process detector by default so legacy
        // tests (which expect schtasks to be the FIRST command run)
        // keep working unchanged: the stub unconditionally reports
        // "no live worker", so detectWindowsStatus() falls straight
        // through to the scheduled-task query. The tests explicitly
        // covering live-process detection replace this stub with the
        // real QueueWorkerProcessDetector wired to the same fake
        // runner after queueing their PowerShell/CIM result(s) (see
        // processQueryJson() below).
        $this->app->instance(QueueWorkerProcessDetector::class, $this->neverMatchingProcessDetector());

        return $fake;
    }

    /**
     * Binds (or rebinds) the REAL QueueWorkerProcessDetector against
     * the currently-bound fake runner, so a test can queue a
     * PowerShell/CIM result and have detectWindowsStatus() actually
     * consume it.
     */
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
        // extends, not implements: QueueWorkerProcessDetector is a
        // concrete class (see its own docblock), not an interface. The
        // anonymous subclass below overrides the constructor to skip
        // the parent's required QueueWorkerCommandRunnerContract
        // dependency entirely — this stub never calls the runner, so
        // it needs none.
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
     * Builds the exact JSON shape `Get-CimInstance ... | ConvertTo-Json`
     * would produce for the given processes, mirroring
     * App\Services\QueueWorkerProcessDetector's own parsing rules: zero
     * processes is empty output (not "[]"), exactly one is a bare JSON
     * object (not wrapped in an array), and two or more is a JSON array.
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

    /**
     * install() is the one part of this feature that performs a real,
     * unmocked filesystem write (App\Services\QueueWorkerInstaller writes
     * storage/app/queue-worker/run-worker.bat) — only the external
     * schtasks/supervisorctl *commands* go through the fake runner. Clean
     * up after every test so the suite never leaves stray files behind.
     */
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

    /**
     * php_binary deliberately no longer defaults to PHP_BINARY (which
     * resolves to httpd.exe under Apache/Laragon — see App\Services\
     * QueueWorkerPhpCliDetector) — so any test that reaches the
     * bat-writing code path needs a real, config-pointed-at file whose
     * name is exactly php.exe. This never depends on a real Laragon
     * install actually existing on the machine running the suite.
     */
    private function fakePhpBinary(): string
    {
        $path = storage_path('app/qwt-fixture/php.exe');
        File::ensureDirectoryExists(dirname($path));
        File::put($path, '');
        config(['queue_worker_ui.php_binary' => $path]);

        return $path;
    }

    /**
     * Guarantees QueueWorkerPhpCliDetector finds nothing anywhere
     * (config, Laragon convention, or PATH) — used only by the "no PHP
     * CLI found" test, since on a real machine a PATH search or the
     * Laragon convention might otherwise genuinely succeed.
     */
    private function bindPhpCliNotFoundDetector(): void
    {
        config(['queue_worker_ui.php_binary' => null]);

        $finder = Mockery::mock(ExecutableFinder::class);
        $finder->shouldReceive('find')->with('php')->andReturn(null);

        $this->app->instance(
            QueueWorkerPhpCliDetector::class,
            new QueueWorkerPhpCliDetector($finder, 'Windows', storage_path('app/qwt-does-not-exist/php-*/php.exe'))
        );
    }

    // -----------------------------------------------------------------
    // 1-4: Windows detection
    // -----------------------------------------------------------------

    /**
     * Detection is verified via the Dashboard's healthy badge rather than
     * the /collect data-attribute here, since the /collect details card
     * (the only place that attribute is rendered) is now hidden entirely
     * when healthy (§12 item 1) — the underlying detection logic itself
     * is unchanged, only where it is displayed.
     */
    public function test_windows_running_task_state_is_healthy(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("TaskName: \\Test\r\nStatus:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_status_healthy'));
    }

    public function test_windows_ready_task_state_is_stopped(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("TaskName: \\Test\r\nStatus:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="stopped"', false);
    }

    public function test_windows_task_that_does_not_exist_is_missing(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::failed(
            '',
            'ERROR: The system cannot find the file specified.',
            1
        ));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="missing"', false);
    }

    public function test_windows_command_failure_is_unknown(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::failed('', 'Access is denied.', 5));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="unknown"', false);
    }

    // -----------------------------------------------------------------
    // 5-7: Linux detection
    // -----------------------------------------------------------------

    /**
     * Same rationale as test_windows_running_task_state_is_healthy() above
     * — the /collect data-attribute is no longer available when healthy,
     * so detection is verified via the Dashboard's healthy badge instead.
     */
    public function test_linux_running_program_state_is_healthy(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok(
            'smart-contract-collector-worker   RUNNING   pid 123, uptime 0:01:00'
        ));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_status_healthy'));
    }

    public function test_linux_stopped_program_state_is_stopped(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok(
            'smart-contract-collector-worker   STOPPED   Not started'
        ));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="stopped"', false);
    }

    public function test_linux_without_supervisor_installed_is_unsupported(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::commandNotFound());

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="unsupported"', false);
    }

    // -----------------------------------------------------------------
    // 8: shared hosting
    // -----------------------------------------------------------------

    public function test_an_unrecognized_os_is_always_unsupported_and_runs_no_command(): void
    {
        $this->setOs('other');
        $fake = $this->fakeRunner();

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="unsupported"', false);
        $this->assertSame([], $fake->calls);
    }

    // -----------------------------------------------------------------
    // 9-10: banner
    // -----------------------------------------------------------------

    public function test_healthy_status_does_not_show_the_banner(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-banner', false);
    }

    public function test_stopped_status_shows_the_banner(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="stopped"', false);
        $response->assertSee(__('app.queue_worker_banner_stopped'));
    }

    public function test_missing_status_shows_the_installation_message(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_banner_missing'));
    }

    public function test_unsupported_status_shows_the_contact_hosting_admin_message(): void
    {
        $this->setOs('other');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_banner_unsupported'));
    }

    public function test_unknown_status_shows_the_verification_failed_message(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::timedOut());
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_banner_unknown'));
    }

    // -----------------------------------------------------------------
    // 11-14: start button visibility rules
    // -----------------------------------------------------------------

    public function test_windows_stopped_shows_the_start_button(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('id="queueWorkerStartButton"', false);
        $response->assertSee(__('app.queue_worker_start_button'));
    }

    public function test_windows_running_does_not_show_the_start_button(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('id="queueWorkerStartButton"', false);
    }

    // -----------------------------------------------------------------
    // Install-and-start on Windows ("تثبيت وتشغيل Queue Worker") — the
    // user should never need to open PowerShell by hand.
    // -----------------------------------------------------------------

    /**
     * 1) Windows missing يعرض زر تثبيت وتشغيل.
     */
    public function test_windows_missing_shows_the_install_button(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('id="queueWorkerInstallButton"', false);
        $response->assertSee(__('app.queue_worker_install_button'));
        // The regular "start" button (for an already-installed, merely
        // stopped task) must never appear at the same time.
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        // The old generic "contact your admin" hint is replaced by the
        // real button on Windows specifically.
        $response->assertDontSee(__('app.queue_worker_missing_contact_admin'));
    }

    /**
     * 2) Windows stopped يعرض زر تشغيل فقط (never the install button too).
     */
    public function test_windows_stopped_shows_only_the_start_button_not_the_install_button(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('id="queueWorkerStartButton"', false);
        $response->assertDontSee('id="queueWorkerInstallButton"', false);
    }

    /**
     * 3) Windows healthy لا يعرض أي زر (neither start nor install).
     */
    public function test_windows_healthy_shows_neither_button(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        $response->assertDontSee('id="queueWorkerInstallButton"', false);
    }

    /**
     * 19+20) non-Windows لا يعرض زر التثبيت، وسلوك Linux لم يتغيّر: missing
     * على Linux ما زال يعرض رسالة التواصل العامة فقط، بلا أي زر.
     */
    public function test_linux_missing_shows_the_generic_contact_admin_message_not_an_install_button(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok(
            'smart-contract-collector-worker: ERROR (no such process)'
        ));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="missing"', false);
        $response->assertDontSee('id="queueWorkerInstallButton"', false);
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        $response->assertSee(__('app.queue_worker_missing_contact_admin'));
    }

    public function test_linux_stopped_does_not_show_the_windows_start_button(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   STOPPED   Not started'));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        $response->assertSee(__('app.queue_worker_linux_contact_admin'));
    }

    public function test_unsupported_does_not_show_a_start_button(): void
    {
        $this->setOs('other');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        $response->assertSee(__('app.queue_worker_unsupported_contact_hosting'));
        $response->assertSee(__('app.queue_worker_unsupported_cron_instructions'));
    }

    // -----------------------------------------------------------------
    // 15-17: POST /queue-worker/start access control
    // -----------------------------------------------------------------

    public function test_starting_the_worker_requires_authentication(): void
    {
        $response = $this->post(route('queue-worker.start'));

        $response->assertRedirect(route('login'));
    }

    public function test_starting_the_worker_requires_an_active_user(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $response = $this->actingAs($user)->post(route('queue-worker.start'));

        $response->assertForbidden();
    }

    public function test_starting_the_worker_rejects_a_get_request(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('queue-worker.start'));

        $response->assertStatus(405);
    }

    // -----------------------------------------------------------------
    // 4-6) POST /queue-worker/install access control — mirrors
    // /queue-worker/start exactly.
    // -----------------------------------------------------------------

    public function test_installing_the_worker_requires_authentication(): void
    {
        $response = $this->post(route('queue-worker.install'));

        $response->assertRedirect(route('login'));
    }

    public function test_installing_the_worker_requires_an_active_user(): void
    {
        $user = User::factory()->create(['is_active' => false]);

        $response = $this->actingAs($user)->post(route('queue-worker.install'));

        $response->assertForbidden();
    }

    public function test_installing_the_worker_rejects_a_get_request(): void
    {
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('queue-worker.install'));

        $response->assertStatus(405);
    }

    // -----------------------------------------------------------------
    // 7-8) install() uses the configured task name only, never one
    // supplied on the request — mirrors test_start_uses_the_configured_
    // task_name_only.
    // -----------------------------------------------------------------

    public function test_install_uses_the_configured_task_name_only(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        config(['queue_worker_ui.windows_task_name' => 'Configured Install Test Task']);
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check: missing
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // post-create /Query verification
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'), [
            'task_name' => 'evil-injected-task',
            'windows_task_name' => 'also-evil',
            'php_binary' => 'C:\\evil\\php.exe',
            'project_path' => 'C:\\evil\\path',
        ])->assertRedirect();

        $this->assertCount(4, $fake->calls);
        foreach ($fake->calls as $call) {
            $this->assertContains('Configured Install Test Task', $call['command']);
            $this->assertNotContains('evil-injected-task', $call['command']);
            $this->assertNotContains('also-evil', $call['command']);
        }

        // The /Create call's /TR argument is this class's own internally
        // computed .bat path — never anything from the request either.
        $createCall = $fake->calls[1]['command'];
        $trIndex = array_search('/TR', $createCall, true);
        $this->assertNotFalse($trIndex);
        $this->assertStringNotContainsString('evil', (string) $createCall[$trIndex + 1]);
        $this->assertStringContainsString('run-worker.bat', (string) $createCall[$trIndex + 1]);
    }

    // -----------------------------------------------------------------
    // 9-11) install() writes a real, safe run-worker.bat.
    // -----------------------------------------------------------------

    public function test_install_creates_a_safe_run_worker_bat_file(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();

        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS'));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // post-create verify
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS'));

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))->assertRedirect();

        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $this->assertFileExists($batPath);

        $content = file_get_contents($batPath);

        // 9) contains the real, configured PHP CLI, the artisan path, and
        // every queue:work argument as its own safely-quoted token.
        // batchCommandLine() (App\Services\QueueWorkerInstaller) quotes
        // each array element individually — "<php>" "<artisan>" "queue:work"
        // "database" "--sleep=3" ... — so the old single substring
        // 'artisan queue:work' no longer appears verbatim (a closing/
        // opening quote pair sits between the two tokens); each token is
        // asserted on its own instead.
        $this->assertStringContainsString($fakePhpBinary, $content);
        $this->assertStringContainsString(base_path(), $content);
        $this->assertStringContainsString('artisan"', $content);
        $this->assertStringContainsString('"queue:work"', $content);
        $this->assertStringContainsString('"database"', $content);
        $this->assertStringContainsString('"--sleep=3"', $content);
        $this->assertStringContainsString('"--tries=3"', $content);
        $this->assertStringContainsString('"--timeout=3600"', $content);
        $this->assertStringStartsWith('@echo off', $content);

        // 8) never contains httpd.exe or any other web-server executable.
        $this->assertStringNotContainsString('httpd.exe', $content);
        $this->assertStringNotContainsString('nginx.exe', $content);
        $this->assertStringNotContainsString('apache.exe', $content);

        // never contains anything secret-shaped.
        $this->assertStringNotContainsString('APP_KEY', $content);
        $this->assertStringNotContainsString('DB_PASSWORD', $content);
    }

    // -----------------------------------------------------------------
    // 12-13) install() creates the Scheduled Task, then runs it.
    // -----------------------------------------------------------------

    public function test_install_creates_the_scheduled_task_then_runs_it(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // post-create /Query verification
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'success');

        $this->assertCount(4, $fake->calls);
        $this->assertContains('/Create', $fake->calls[1]['command']);
        $this->assertContains('/Query', $fake->calls[2]['command']);
        $this->assertContains('/Run', $fake->calls[3]['command']);

        foreach ($fake->calls as $call) {
            $this->assertIsArray($call['command']);
            foreach ($call['command'] as $argument) {
                $this->assertIsString($argument);
            }
        }
    }

    /**
     * 11) A zero exit code from /Create is not, by itself, trusted — if
     * the immediately-following /Query still reports the task missing,
     * install() never reports success.
     */
    public function test_install_never_reports_success_if_the_task_does_not_actually_appear_after_create(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create reports success
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // but /Query still says missing

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('queue-worker.install'));

        $response->assertSessionHas('queue_worker_start_status', 'command_failed');
        // Never reaches /Run since the verification step rejected it.
        $this->assertCount(3, $fake->calls);
        foreach ($fake->calls as $call) {
            $this->assertNotContains('/Run', $call['command']);
        }
    }

    // -----------------------------------------------------------------
    // 14) install() clears the cache so the very next read is fresh.
    // -----------------------------------------------------------------

    public function test_a_successful_install_clears_the_cached_status(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();

        // 1) prime the cache as "missing".
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $user = User::factory()->create();
        $this->actingAs($user)->get(route('collect.index'))->assertSee('data-queue-worker-status="missing"', false);
        $this->assertCount(1, $fake->calls);

        // 2) install(): fresh re-check (still missing), then create +
        // post-create verify + run.
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS'));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS'));
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'success');
        $this->assertCount(5, $fake->calls);

        // 3) the very next status read must not come from a stale cache —
        // the runner is called again (proving a fresh, non-cached read),
        // and since the fresh read is "healthy", the details card (the
        // only place that data-attribute renders) and both action buttons
        // are correctly absent from /collect by design (§12 of the
        // display-only /collect phase).
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $response = $this->actingAs($user)->get(route('collect.index'));
        $response->assertOk();
        $response->assertDontSee('data-queue-worker-status=', false);
        $response->assertDontSee(__('app.queue_worker_start_button'));
        $response->assertDontSee(__('app.queue_worker_install_button'));
        $this->assertCount(6, $fake->calls);
    }

    // -----------------------------------------------------------------
    // 15) install() while already healthy creates/starts nothing.
    // -----------------------------------------------------------------

    public function test_installing_while_already_healthy_does_not_create_anything(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('queue-worker.install'));

        $response->assertSessionHas('queue_worker_start_status', 'already_running');
        // Only the fresh status re-check happened — never /Create or /Run.
        $this->assertCount(1, $fake->calls);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
        $this->assertFileDoesNotExist(storage_path('app/queue-worker/run-worker.bat'));
    }

    // -----------------------------------------------------------------
    // 16) install() while stopped reuses the existing task instead of
    // recreating it.
    // -----------------------------------------------------------------

    public function test_installing_while_stopped_runs_the_existing_task_instead_of_recreating_it(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check

        // STOPPED + /TR already correct — install() reads /TR via
        // `schtasks /Query /XML`, sees <Command> matches the bat this
        // install() just wrote, skips /Change, and only then /Run:
        //   /Query (re-check) → /Query /XML (read /TR) → /Run
        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>".$batPath."</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run only — no /Create, no /Change

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('queue-worker.install'));

        $response->assertSessionHas('queue_worker_start_status', 'success');
        // Three schtasks calls now — fresh re-check, /XML /TR read, /Run.
        $this->assertCount(3, $fake->calls);
        foreach ($fake->calls as $call) {
            $this->assertNotContains('/Create', $call['command']);
            $this->assertNotContains('/Change', $call['command']);
        }
        $this->assertContains('/Run', $fake->calls[2]['command']);

        // The bat file itself IS still (re-)verified/written on every
        // install() press, even for a "stopped" task — this is what makes
        // an earlier broken install (pointing at httpd.exe) self-heal the
        // next time "تثبيت وتشغيل" is pressed.
        $this->assertFileExists($batPath);
        $this->assertStringContainsString($fakePhpBinary, file_get_contents($batPath));
    }

    /**
     * 6) The exact real-world bug this fix addresses: a Scheduled Task
     * already exists ("stopped") but its run-worker.bat was written by an
     * earlier broken install pointing at httpd.exe — pressing "تثبيت
     * وتشغيل Queue Worker" must correct it, not just re-run the same
     * broken script.
     */
    public function test_pressing_install_regenerates_an_existing_bat_file_that_points_at_httpd(): void
    {
        $this->setOs('windows');
        $badBatPath = storage_path('app/queue-worker/run-worker.bat');
        File::ensureDirectoryExists(dirname($badBatPath));
        File::put(
            $badBatPath,
            "@echo off\r\n"
            .'cd /d "'.base_path()."\"\r\n"
            .'"C:\laragon\bin\apache\httpd-2.4.66-260223-Win64-VS18\bin\httpd.exe" artisan queue:work database --sleep=3 --tries=3 --timeout=3600'."\r\n"
        );

        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        // STOPPED + /TR already correct (run-worker.bat pre-exists at
        // the canonical path, even though its content was wrong): only
        // install()'s filesystem-level bat regeneration + /Run happen —
        // /Change is skipped because /TR already points at this path.
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>".$badBatPath."</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'success');

        $content = file_get_contents($badBatPath);
        $this->assertStringNotContainsString('httpd.exe', $content);
        $this->assertStringContainsString($fakePhpBinary, $content);
    }

    /**
     * The "stale /TR" branch — task exists ("stopped") but its /TR still
     * points at the project's old layout (e.g. after the project moved
     * from `C:\old\path\to\project` to `C:\new\path\to\project`).
     * install() must update /TR to the freshly-written bat (via
     * `schtasks /Change /TN ... /TR <newBat>`) and only then /Run, never
     * just /Run against the still-stale path.
     */
    public function test_installing_while_stopped_with_stale_tr_runs_change_then_run(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        // The task's existing /TR still points at the OLD project path —
        // a stale-but-existing file that no longer belongs to this app.
        $staleBatPath = storage_path('app/qwt-fixture/stale-oldpath-run-worker.bat');
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>".$staleBatPath."</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Change /TR succeeds
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'success');

        // schtasks call order:
        //   0) /Query (fresh status re-check: Ready = stopped)
        //   1) /Query /XML (read current /TR — found stale)
        //   2) /Change /TN ... /TR <freshly-written bat>
        //   3) /Run
        $this->assertCount(4, $fake->calls);
        $this->assertContains('/Query', $fake->calls[0]['command']);
        $this->assertContains('/XML', $fake->calls[1]['command']);
        $this->assertContains('/Change', $fake->calls[2]['command']);
        // /Change's /TR argument must be the freshly-written bat —
        // compare by realpath so backslash vs forward-slash differences
        // between Laravel's storage_path() and PHP's DIRECTORY_SEPARATOR
        // on this OS do not spuriously fail the assertion.
        $changeArgs = $fake->calls[2]['command'];
        $trIndex = array_search('/TR', $changeArgs, true);
        $this->assertNotFalse($trIndex);
        $this->assertSame(
            realpath(storage_path('app/queue-worker/run-worker.bat')),
            realpath($changeArgs[$trIndex + 1])
        );
        $this->assertNotContains('/Run', $fake->calls[2]['command']);
        $this->assertContains('/Run', $fake->calls[3]['command']);

        $newBat = storage_path('app/queue-worker/run-worker.bat');
        $this->assertFileExists($newBat);
        $this->assertStringContainsString($fakePhpBinary, file_get_contents($newBat));
    }

    /**
     * If `schtasks /Change` itself fails, install() recreates the task
     * from scratch (`/Create /F`, the same repair the MISSING branch
     * already performs) rather than giving up — the real failure mode
     * observed on a live Windows machine: `schtasks /Change /TR` alone
     * can demand the task's run-as password interactively and fail
     * with "Access is denied" purely because the Action changed, even
     * though `/Create /F` against the very same task name succeeds
     * outright and leaves the task working exactly as before.
     */
    public function test_installing_while_stopped_with_stale_tr_change_failure_recreates_the_task(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>C:\\old\\path\\SmartContractCollector\\storage\\app\\queue-worker\\run-worker.bat</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: Access is denied.', 5)); // /Change fails
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS: The scheduled task was created.')); // /Create /F recovers it
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // post-create /Query verification
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('SUCCESS')); // /Run

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'success');

        $this->assertCount(6, $fake->calls);
        $this->assertContains('/Change', $fake->calls[2]['command']);
        $this->assertContains('/Create', $fake->calls[3]['command']);
        $this->assertContains('/Query', $fake->calls[4]['command']);
        $this->assertContains('/Run', $fake->calls[5]['command']);
    }

    /**
     * If the recreate-on-/Change-failure repair itself also fails to
     * create the task, install() still never silently /Runs against
     * the stale, no-longer-trusted /TR — the same safe-failure
     * guarantee createAndRunTask() already provides for a genuinely
     * MISSING task.
     */
    public function test_installing_while_stopped_with_stale_tr_change_and_recreate_both_fail(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n")); // fresh re-check: stopped
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("<Task><Actions><Exec><Command>C:\\old\\path\\SmartContractCollector\\storage\\app\\queue-worker\\run-worker.bat</Command></Exec></Actions></Task>"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: Access is denied.', 5)); // /Change fails
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'ERROR: Access is denied.', 5)); // /Create /F also fails

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'permission_denied');

        $last = end($fake->calls);
        $this->assertContains('/Create', $last['command']);
        $this->assertNotContains('/Run', $last['command']);
        $this->assertCount(4, $fake->calls);
    }

    // -----------------------------------------------------------------
    // "unknown" never triggers an automatic install.
    // -----------------------------------------------------------------

    public function test_installing_while_status_is_unknown_never_installs_automatically(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::timedOut());

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('queue-worker.install'));

        $response->assertSessionHas('queue_worker_start_status', 'unknown');
        $this->assertCount(1, $fake->calls);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
        $this->assertFileDoesNotExist(storage_path('app/queue-worker/run-worker.bat'));
    }

    // -----------------------------------------------------------------
    // 17-18) a permission failure during /Create shows a safe, specific
    // message — never raw stderr.
    // -----------------------------------------------------------------

    public function test_a_permission_failure_during_install_shows_a_safe_specific_message(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed(
            '',
            'C:\Users\FAKE_SECRET_ADMIN\schtasks internal detail — ERROR: Access is denied.',
            5
        ));

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'permission_denied');

        $follow = $this->actingAs($user)->get(route('collect.index'));
        $follow->assertOk();
        $follow->assertSee(__('app.queue_worker_install_permission_denied'));
        $follow->assertDontSee('FAKE_SECRET_ADMIN');
        $follow->assertDontSee('Access is denied');
    }

    /**
     * 10) No real PHP CLI found anywhere -> install() rejects safely and
     * the Scheduled Task is never created; 12) the same safe-message and
     * no-raw-output guarantees apply to this failure mode too.
     */
    public function test_installing_shows_a_safe_message_and_creates_nothing_when_no_php_cli_can_be_found(): void
    {
        $this->setOs('windows');
        $this->bindPhpCliNotFoundDetector();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check: missing

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.install'))
            ->assertSessionHas('queue_worker_start_status', 'php_cli_not_found');

        // Only the fresh status re-check happened — never /Create or /Run.
        $this->assertCount(1, $fake->calls);
        $this->assertFileDoesNotExist(storage_path('app/queue-worker/run-worker.bat'));

        $follow = $this->actingAs($user)->get(route('collect.index'));
        $follow->assertOk();
        $follow->assertSee(__('app.queue_worker_install_php_cli_not_found'));
    }

    // -----------------------------------------------------------------
    // start() — direct launch (no Scheduled Task at all). See
    // App\Services\QueueWorkerUiStatusService::start()/launchDetached()/
    // waitForConfirmation(). Scheduled-Task self-healing (stale /TR,
    // missing task creation) is now install()-only territory — already
    // covered exhaustively by the "installing_while_stopped_with_stale_tr_*"
    // and "test_install_creates_the_scheduled_task_then_runs_it" tests
    // above, so it is not duplicated here.
    // -----------------------------------------------------------------

    /**
     * The core new behaviour: no live process yet => run-worker.bat is
     * launched directly and detached via `cmd.exe /c start "" <bat>` —
     * never `schtasks /Run`, never `/Create`, never `taskkill`, never
     * `start /B`. Extra request body fields can never influence the
     * command either, since start() never reads the request at all.
     */
    public function test_start_launches_run_worker_bat_directly_via_cmd_start(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        // Must match App\Services\QueueWorkerInstaller::ensureValidRunWorkerBat()'s
        // own construction exactly (storage_path('app/queue-worker') then
        // DIRECTORY_SEPARATOR.'run-worker.bat') rather than a single
        // storage_path('app/queue-worker/run-worker.bat') call — Laravel's
        // path helpers only normalize the join point, not slashes already
        // inside the given path segment, so the two forms can otherwise
        // differ by one separator on Windows.
        $batPath = storage_path('app/queue-worker').DIRECTORY_SEPARATOR.'run-worker.bat';

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // not running yet
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('')); // the cmd.exe /c start launcher
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([ // confirmed running
            ['ProcessId' => 4242, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.start'), [
            'task_name' => 'evil-injected-task',
        ]);

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'success']);

        $this->assertCount(3, $fake->calls);
        $launchCommand = $fake->calls[1]['command'];
        $this->assertSame(['cmd.exe', '/c', 'start', '', $batPath], $launchCommand);
        $this->assertNotContains('evil-injected-task', $launchCommand);

        foreach ($fake->calls as $call) {
            $this->assertNotContains('schtasks', $call['command']);
            $this->assertNotContains('/Run', $call['command']);
            $this->assertNotContains('/Create', $call['command']);
            $this->assertNotContains('/Change', $call['command']);
            $this->assertNotContains('taskkill', $call['command']);
            $this->assertNotContains('/B', $call['command']);
        }
    }

    /**
     * Missing run-worker.bat => start() (re)creates it via the existing
     * App\Services\QueueWorkerInstaller — base_path()/storage_path()/
     * QueueWorkerPhpCliDetector only, never a hardcoded project path —
     * then launches it the same way.
     */
    public function test_starting_creates_a_missing_run_worker_bat_file_then_launches_it(): void
    {
        $this->setOs('windows');
        $fakePhpBinary = $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $this->assertFileDoesNotExist($batPath);

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // not running yet
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('')); // launcher
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([ // confirmed running
            ['ProcessId' => 55, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $this->actingAs($user)->postJson(route('queue-worker.start'))
            ->assertJson(['ok' => true, 'reason' => 'success']);

        $this->assertFileExists($batPath);
        $content = file_get_contents($batPath);
        $this->assertStringContainsString($fakePhpBinary, $content);
        $this->assertStringContainsString(base_path(), $content);
        $this->assertStringContainsString('"queue:work"', $content);
        $this->assertStringContainsString('"database"', $content);
        $this->assertStringContainsString('"--sleep=3"', $content);
        $this->assertStringContainsString('"--tries=3"', $content);
        $this->assertStringContainsString('"--timeout=3600"', $content);
    }

    /**
     * The launcher command "succeeding" (a zero exit code) is never
     * trusted as proof by itself — if the live process still cannot be
     * found after the confirmation wait, the outcome is reported as not
     * healthy, never as success.
     */
    public function test_start_reports_not_healthy_when_no_process_is_found_after_launching(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // not running (pre-check)
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('')); // launcher "succeeds"
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // still not running (post-check)

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.start'));

        $response->assertOk();
        $response->assertJson(['ok' => false, 'reason' => 'command_failed']);
        $this->assertCount(3, $fake->calls);
    }

    /**
     * A failed/missing launcher command (e.g. cmd.exe not found) never
     * leaks raw command output, and never falls through to reporting
     * success.
     */
    public function test_a_failed_launch_shows_a_safe_generic_message(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // not running
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed(
            '',
            'C:\Users\FAKE_SECRET_ADMIN\cmd internal detail — access is denied',
            5
        ));

        $user = User::factory()->create();
        $this->actingAs($user)->post(route('queue-worker.start'))
            ->assertSessionHas('queue_worker_start_status', 'command_failed');

        $follow = $this->actingAs($user)->get(route('collect.index'));
        $follow->assertOk();
        $follow->assertSee(__('app.queue_worker_start_failed'));
        $follow->assertDontSee('FAKE_SECRET_ADMIN');
        $follow->assertDontSee('access is denied');
    }

    /**
     * Existing live worker => start() never launches a second one. The
     * live-process check (App\Services\QueueWorkerProcessDetector) is
     * the ONLY thing start() consults to decide this — a single
     * read-only PowerShell/CIM query, never schtasks, never /Run,
     * /Create, or taskkill.
     */
    public function test_starting_does_not_start_a_second_worker_when_one_is_already_running(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 42, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->post(route('queue-worker.start'));

        $response->assertSessionHas('queue_worker_start_status', 'already_running');
        $this->assertCount(1, $fake->calls);
        $this->assertContains('powershell.exe', $fake->calls[0]['command']);
        $this->assertNotContains('schtasks', $fake->calls[0]['command']);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
        $this->assertNotContains('taskkill', $fake->calls[0]['command']);
    }

    /**
     * Linux is completely untouched by any of the above — start()
     * short-circuits to "unsupported" before issuing a single command.
     */
    public function test_start_on_linux_is_unsupported_and_issues_no_commands(): void
    {
        $this->setOs('linux');
        $fake = $this->fakeRunner();

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.start'));

        $response->assertOk();
        $response->assertJson(['ok' => false, 'reason' => 'unsupported']);
        $this->assertCount(0, $fake->calls);
    }

    /**
     * The start button's own markup is a completely different class
     * from the modal-driven install button — the modal's delegated
     * submit listener only ever matches "queue-worker-action-form", so
     * pressing "تشغيل Queue Worker" can never open it. See
     * resources/views/partials/queue-worker-start-inline.blade.php
     * (AJAX-only, no modal) vs queue-worker-modal.blade.php
     * (install()/Recovery only, now).
     */
    public function test_start_button_markup_is_never_wired_to_the_confirmation_modal(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('queue-worker-start-inline-form', false);
        $response->assertSee('id="queueWorkerStartButton"', false);
        // Only the start button renders while stopped (install renders
        // only when missing) — so no queue-worker-action-form should be
        // present on this page at all right now.
        $response->assertDontSee('class="queue-worker-action-form"', false);

        $modalJs = File::get(resource_path('views/partials/queue-worker-modal.blade.php'));
        $inlineJs = File::get(resource_path('views/partials/queue-worker-start-inline.blade.php'));
        $this->assertStringNotContainsString('queue-worker-start-inline-form', $modalJs);
        $this->assertStringContainsString('queue-worker-start-inline-form', $inlineJs);
        $this->assertStringNotContainsString('queueWorkerModal', $inlineJs);
    }

    /**
     * A live worker process (however it was started) makes the
     * Dashboard report healthy and hides the warning banner — the exact
     * signal a successful direct launch produces.
     */
    public function test_dashboard_shows_healthy_and_hides_banner_when_a_live_worker_process_exists(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 4242, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_status_healthy'));
        $response->assertDontSee('queue-worker-banner', false);
    }

    // -----------------------------------------------------------------
    // 24: no inline styles anywhere in the new/changed partials
    // -----------------------------------------------------------------

    public function test_no_inline_styles_in_the_partials(): void
    {
        $banner = File::get(resource_path('views/partials/queue-worker-banner.blade.php'));
        $card = File::get(resource_path('views/partials/queue-worker-status-card.blade.php'));
        $actions = File::get(resource_path('views/partials/queue-worker-start-actions.blade.php'));
        $inline = File::get(resource_path('views/partials/queue-worker-start-inline.blade.php'));
        $domSync = File::get(resource_path('views/partials/queue-worker-dom-sync.blade.php'));

        $this->assertStringNotContainsString('style="', $banner);
        $this->assertStringNotContainsString('style="', $card);
        $this->assertStringNotContainsString('style="', $actions);
        $this->assertStringNotContainsString('style="', $inline);
        $this->assertStringNotContainsString('style="', $domSync);
    }

    // -----------------------------------------------------------------
    // 25: the Dashboard reflects a healthy Queue Worker
    // -----------------------------------------------------------------

    public function test_the_dashboard_shows_running_when_the_worker_is_healthy(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_status_healthy'));
    }

    // -----------------------------------------------------------------
    // 26: a timeout never causes a 500
    // -----------------------------------------------------------------

    public function test_a_command_timeout_never_causes_a_500(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::timedOut());

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee(__('app.dashboard_health_unknown'));
    }

    public function test_the_status_service_itself_never_throws_on_a_runner_exception(): void
    {
        $this->setOs('windows');
        $this->app->instance(QueueWorkerCommandRunnerContract::class, new class implements QueueWorkerCommandRunnerContract {
            public function run(array $command, float $timeoutSeconds): \App\Services\QueueWorkerCommandResult
            {
                throw new \RuntimeException('simulated process failure');
            }
        });

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
    }

    // -----------------------------------------------------------------
    // 27: everything else that was already correct stays correct
    // -----------------------------------------------------------------

    public function test_a_guest_does_not_see_the_banner(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-banner', false);
    }

    public function test_the_status_card_does_not_appear_for_a_guest(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $response = $this->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-card', false);
    }

    /**
     * Uses a "stopped" (Ready) fixture, not "Running" — since §12 item 1
     * now hides the details card entirely when healthy, this test's own
     * intent (a signed-in user sees the card) only still holds for a
     * problem status.
     */
    public function test_the_status_card_appears_on_the_collect_page_for_a_signed_in_user(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('queue-worker-card', false);
        $response->assertSee(__('app.queue_worker_card_title'));
    }

    public function test_banner_and_card_render_in_arabic_and_english(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $ar = $this->actingAs($user)->withSession(['locale' => 'ar'])->get(route('collect.index'));
        $ar->assertOk();
        $ar->assertSee('dir="rtl"', false);
        $ar->assertSee(__('app.queue_worker_banner_stopped', [], 'ar'));

        $en = $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('collect.index'));
        $en->assertOk();
        $en->assertSee('dir="ltr"', false);
        $en->assertSee(__('app.queue_worker_banner_stopped', [], 'en'));
    }

    public function test_linux_admin_sees_a_copyable_supervisor_command(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   STOPPED   Not started'));
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('sudo supervisorctl start '.config('queue_worker_ui.linux_supervisor_name'));
    }

    public function test_linux_non_admin_does_not_see_the_supervisor_command(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   STOPPED   Not started'));
        $member = User::factory()->create(['is_admin' => false]);

        $response = $this->actingAs($member)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('sudo supervisorctl start');
    }

    /**
     * The configured worker name must always come from config/env — never
     * duplicated as an independent hardcoded literal anywhere else. The
     * real deploy tooling's own program name
     * (App\Console\Commands\CollectorSupervisorConfig's default, also used
     * by deploy/generated/smart-contract-collector-worker.conf) and this
     * UI's config('queue_worker_ui.linux_supervisor_name') default are the
     * same string ("smart-contract-collector-worker") by convention — but
     * `config/queue_worker_ui.php` must remain the only file that defines
     * it; every other file here must reference it through config(), never
     * hardcode its own separate copy of the literal.
     */
    public function test_the_ui_never_hardcodes_a_duplicate_copy_of_the_supervisor_name(): void
    {
        $this->setOs('linux');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok('smart-contract-collector-worker   STOPPED   Not started'));
        $admin = User::factory()->create(['is_admin' => true]);

        $response = $this->actingAs($admin)->get(route('collect.index'));
        $response->assertOk();

        $cardSource = File::get(resource_path('views/partials/queue-worker-status-card.blade.php'));
        $actionsSource = File::get(resource_path('views/partials/queue-worker-start-actions.blade.php'));
        $serviceSource = File::get(app_path('Services/QueueWorkerUiStatusService.php'));
        $installerSource = File::get(app_path('Services/QueueWorkerInstaller.php'));
        $detectorSource = File::get(app_path('Services/QueueWorkerPhpCliDetector.php'));

        $this->assertStringNotContainsString("'smart-contract-collector-worker'", $cardSource);
        $this->assertStringNotContainsString("'smart-contract-collector-worker'", $actionsSource);
        $this->assertStringNotContainsString("'smart-contract-collector-worker'", $serviceSource);
        $this->assertStringNotContainsString("'smart-contract-collector-worker'", $installerSource);
        $this->assertStringNotContainsString("'smart-contract-collector-worker'", $detectorSource);
    }

    public function test_the_collect_page_still_renders_normally_alongside_the_card(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee(__('app.page_collect_title'));
    }

    public function test_card_shows_the_configured_fields_from_real_detection(): void
    {
        $this->setOs('windows');
        config(['queue_worker_ui.environment' => 'local']);
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_card_os'));
        $response->assertSee('Windows');
        $response->assertSee(__('app.queue_worker_environment_local'));
        $response->assertSee(__('app.queue_worker_mode_windows_task'));
        $response->assertSee((string) config('queue.default'));
        $response->assertSee(config('queue_worker_ui.windows_task_name'));
    }

    public function test_command_arguments_are_passed_as_an_array_not_a_shell_string(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $this->actingAs($user)->get(route('collect.index'))->assertOk();

        $this->assertCount(1, $fake->calls);
        $this->assertIsArray($fake->calls[0]['command']);
        foreach ($fake->calls[0]['command'] as $argument) {
            $this->assertIsString($argument);
        }
        $this->assertContains('schtasks', $fake->calls[0]['command']);
        $this->assertLessThanOrEqual(3.0, $fake->calls[0]['timeout']);
    }

    // -----------------------------------------------------------------
    // /collect display-only redesign (§12): hide the details card
    // entirely when healthy — nothing else changes. App\Services\
    // QueueWorkerUiStatusService, QueueWorkerInstaller, the command
    // runner, the cache, and every status (healthy/stopped/missing/
    // unknown/unsupported) are all untouched; only
    // resources/views/collect/create.blade.php gained a single
    // conditional wrapper around @include('partials.queue-worker-status-
    // card').
    // -----------------------------------------------------------------

    /**
     * 1+7) healthy: neither the card nor its details table (<dl
     * class="queue-worker-card-grid">) render on /collect.
     */
    public function test_healthy_status_hides_the_details_card_on_collect_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-card', false);
        $response->assertDontSee('queue-worker-card-grid', false);
        $response->assertDontSee(__('app.queue_worker_card_title'));
    }

    /**
     * 2) healthy: no banner either (the shared banner partial already
     * excludes healthy) — confirmed specifically on /collect.
     */
    public function test_healthy_status_shows_no_banner_on_collect_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-banner', false);
    }

    /**
     * 3) stopped: the banner and the start button both appear together on
     * /collect.
     */
    public function test_stopped_status_shows_both_the_banner_and_the_start_button_on_collect_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('queue-worker-banner', false);
        $response->assertSee(__('app.queue_worker_banner_stopped'));
        $response->assertSee('id="queueWorkerStartButton"', false);
        $response->assertSee(__('app.queue_worker_start_button'));
    }

    /**
     * 4) missing on Windows: the install button still appears on /collect
     * — unchanged, since QueueWorkerInstaller/the install route are not
     * touched by this display-only phase.
     */
    public function test_missing_status_shows_the_install_button_on_collect_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1));
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee('id="queueWorkerInstallButton"', false);
        $response->assertSee(__('app.queue_worker_install_button'));
    }

    /**
     * 5) unknown: only the short "couldn't verify" message shows — no
     * start/install button.
     */
    public function test_unknown_status_shows_only_the_short_message_on_collect_page(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::timedOut());
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_banner_unknown'));
        $response->assertDontSee('id="queueWorkerStartButton"', false);
        $response->assertDontSee('id="queueWorkerInstallButton"', false);
    }

    /**
     * 6) unsupported: the existing short hosting message still shows,
     * unchanged.
     */
    public function test_unsupported_status_shows_the_hosting_message_on_collect_page(): void
    {
        $this->setOs('other');
        $user = User::factory()->create();

        $response = $this->actingAs($user)->get(route('collect.index'));

        $response->assertOk();
        $response->assertSee(__('app.queue_worker_unsupported_contact_hosting'));
    }

    /**
     * 8) the start/install routes are completely unchanged by this
     * display-only phase.
     */
    public function test_start_and_install_routes_are_unchanged(): void
    {
        $this->assertSame('/queue-worker/start', parse_url(route('queue-worker.start'), PHP_URL_PATH));
        $this->assertSame('/queue-worker/install', parse_url(route('queue-worker.install'), PHP_URL_PATH));
    }

    /**
     * 9) no inline styles were introduced by the new conditional wrapper
     * in collect/create.blade.php. Scoped to the wrapper itself (not the
     * whole file) — the file already contains one unrelated, pre-existing
     * dynamic inline style for the active-dataset progress bar
     * (`style="width: {{ $activePercent }}%"`, added in an earlier phase),
     * which this task does not touch and is out of scope to remove.
     */
    public function test_no_inline_styles_on_the_collect_page_source(): void
    {
        $source = File::get(resource_path('views/collect/create.blade.php'));

        preg_match('/@if \(\(\$queueWorkerUiStatus.*?@endif/s', $source, $matches);
        $this->assertNotEmpty($matches, 'queue-worker-status-card conditional wrapper not found.');
        $this->assertStringNotContainsString('style="', $matches[0]);
    }

    /**
     * 10) /collect still renders correctly in Arabic and English when
     * healthy (card hidden, page otherwise intact).
     */
    public function test_collect_page_renders_in_arabic_and_english_when_healthy(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));
        $user = User::factory()->create();

        $ar = $this->actingAs($user)->withSession(['locale' => 'ar'])->get(route('collect.index'));
        $ar->assertOk();
        $ar->assertSee('dir="rtl"', false);
        $ar->assertDontSee('queue-worker-card', false);
        $ar->assertSee(__('app.page_collect_title', [], 'ar'));

        $en = $this->actingAs($user)->withSession(['locale' => 'en'])->get(route('collect.index'));
        $en->assertOk();
        $en->assertSee('dir="ltr"', false);
        $en->assertDontSee('queue-worker-card', false);
        $en->assertSee(__('app.page_collect_title', [], 'en'));
    }

    // -----------------------------------------------------------------
    // Live-process detection on Windows (false-negative fix):
    // `schtasks /Query` reports Status=Ready once the scheduler has
    // fired the task, even while its child php.exe queue:work process
    // is still running in the background. A live, project-specific
    // process match must override the task's stale "Ready" and report
    // healthy — no banner, no start button, no double-spawn.
    // -----------------------------------------------------------------

    /**
     * 1) Scenario required by the task spec: a real php.exe ...
     * artisan queue:work process whose CommandLine references THIS
     * project's base_path() is running, while the task itself reports
     * "Ready" (stopped by the old logic). The UI MUST report healthy.
     */
    public function test_live_worker_process_overrides_ready_task_status(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();

        // First the process detector runs the PowerShell/CIM query and
        // finds a CommandLine containing both "artisan queue:work" and
        // this project's base_path(), alongside an unrelated php.exe:
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 4242, 'CommandLine' => '"'.base_path().'\\artisan" queue:work database --sleep=3 --tries=3 --timeout=3600'],
            ['ProcessId' => 99, 'CommandLine' => 'php.exe'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        // No "stopped" banner — the live process proves the worker is
        // actually running, regardless of the task's stale "Ready".
        $response->assertDontSee('queue-worker-banner', false);
        $response->assertDontSee(__('app.queue_worker_banner_stopped'));
    }

    /**
     * 2) A worker process for a DIFFERENT Laravel project on the same
     * machine must NOT be mistaken for this project's worker — only
     * a CommandLine that references THIS project's base_path()
     * qualifies, even if it does contain "artisan queue:work".
     */
    public function test_foreign_project_worker_process_does_not_count_as_healthy(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();

        // The PowerShell/CIM query returns a process running queue:work
        // for another project (different base_path()):
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 555, 'CommandLine' => 'C:\\laragon\\www\\SomeOtherProject\\artisan queue:work database'],
        ])));
        // Fallback: schtasks says "Ready" (the real, this-project task
        // is genuinely stopped).
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        // The foreign-worker process does not count: the page falls
        // back to the task's "Ready" and shows the stopped banner.
        $response->assertSee('data-queue-worker-status="stopped"', false);
        $response->assertSee(__('app.queue_worker_banner_stopped'));
    }

    /**
     * 3) No matching process + task "stopped" (Ready) → stopped. This
     * is the existing fallback path; the process-detection layer adds
     * a PowerShell/CIM call ahead of it but otherwise preserves the
     * old behaviour when it cannot confirm a live worker.
     */
    public function test_no_live_process_and_ready_task_is_stopped(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        // The query returns only an unrelated php.exe (no artisan, no
        // queue:work, no project path) — process detector reports false.
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 1, 'CommandLine' => 'php.exe -S localhost:8000'],
        ])));
        // Fallback schtasks says "Ready":
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertSee('data-queue-worker-status="stopped"', false);
        $response->assertSee(__('app.queue_worker_banner_stopped'));
    }

    /**
     * 4) No process + task already reports "Running" (the very rare
     * case where schtasks itself is the live source): still healthy.
     * The process detector's empty/false result must not shadow the
     * scheduler's own Running status.
     */
    public function test_no_live_process_but_task_running_is_still_healthy(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        // Process detector finds no php.exe processes at all — the
        // real, empty-output shape ConvertTo-Json produces for zero
        // matches (never "[]" or a placeholder object).
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([])));
        // schtasks itself reports Running:
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('results.index'));

        $response->assertOk();
        $response->assertDontSee('queue-worker-banner', false);
    }

    /**
     * 5) The process detector must never spawn, kill, or otherwise
     * disturb a running worker. It only ever issues a read-only
     * PowerShell/CIM query; the start/install routes are untouched by
     * this fix.
     */
    public function test_process_detection_only_issues_a_readonly_powershell_query(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 7, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $this->actingAs($user)->get(route('collect.index'))->assertOk();

        // Exactly one call (the PowerShell/CIM query) — schtasks is NOT
        // consulted at all since the live-process detection already
        // confirmed healthy. No /Run, no /Create, no /Change, no taskkill.
        $this->assertCount(1, $fake->calls);
        $this->assertContains('powershell.exe', $fake->calls[0]['command']);
        $this->assertNotContains('taskkill', $fake->calls[0]['command']);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
    }

    /**
     * 6) No hardcoded PowerShell install path (e.g.
     * "C:\Windows\System32\WindowsPowerShell\v1.0\powershell.exe") —
     * only the bare executable name, resolved from PATH like every
     * other external command this feature runs (schtasks,
     * supervisorctl).
     */
    public function test_the_powershell_command_uses_the_bare_executable_name_resolved_from_path(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([])));
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $this->actingAs($user)->get(route('collect.index'))->assertOk();

        $this->assertSame('powershell.exe', $fake->calls[0]['command'][0]);
        foreach ($fake->calls[0]['command'] as $argument) {
            $this->assertStringNotContainsString('C:\\Windows', $argument);
            $this->assertStringNotContainsString('System32', $argument);
        }
    }

    // -----------------------------------------------------------------
    // JSON contract (UX only — see resources/views/partials/
    // queue-worker-start-inline.blade.php, queue-worker-modal.blade.php,
    // and the read-only GET /queue-worker/status endpoint). No change to
    // QueueWorkerInstaller/QueueWorkerProcessDetector business logic
    // anywhere below — only the HTTP response shape (JSON vs redirect)
    // for an AJAX request, plus the read-only status route install()'s
    // modal still polls. A real browser/DOM assertion isn't possible
    // from a PHPUnit Feature test, so these cover the actual contract
    // the JS depends on: a JSON request never gets a redirect (which
    // would navigate the page away), and the status endpoint reports
    // exactly what's expected.
    // -----------------------------------------------------------------

    /**
     * "start": a JSON (fetch) request must get a JSON body back, never
     * a redirect — the inline start handler has nowhere to read a
     * result from otherwise, and a redirect would navigate the page
     * away before the user ever saw one.
     */
    public function test_start_as_json_request_returns_json_not_a_redirect(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([]))); // not running
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok('')); // launcher
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([ // confirmed running
            ['ProcessId' => 99, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.start'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'success']);
    }

    /**
     * "running": once the worker is genuinely healthy, the read-only
     * GET /queue-worker/status endpoint the modal polls reports it —
     * the signal the modal's JS uses to show success and hide the
     * start/install buttons.
     */
    public function test_status_endpoint_reports_healthy_for_the_polling_modal(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->getJson(route('queue-worker.status'));

        $response->assertOk();
        $response->assertJson(['status' => 'healthy']);
        $response->assertJsonStructure(['status', 'status_label', 'show_windows_start_button', 'show_windows_install_button']);
    }

    /**
     * "still stopped": if the worker genuinely never starts, the status
     * endpoint must keep reporting 'stopped' consistently (never
     * silently flip to something else) — this is what drives the
     * modal's "still stopped, show the recreate button" branch once its
     * final poll attempt is reached.
     */
    public function test_status_endpoint_keeps_reporting_stopped_when_the_worker_never_starts(): void
    {
        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->getJson(route('queue-worker.status'));

        $response->assertOk();
        $response->assertJson(['status' => 'stopped', 'show_windows_start_button' => true]);
    }

    /**
     * "recreate": the recovery button posts to the existing install()
     * route as JSON — the exact same install/recovery logic as before
     * (no new service code) — and it must never create/run a second
     * worker when one is already healthy, whether triggered by the
     * plain form or the modal's recreate button.
     */
    public function test_recreate_button_install_json_request_does_not_duplicate_an_already_running_worker(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => true, 'reason' => 'already_running']);
        $this->assertCount(1, $fake->calls);
        $this->assertNotContains('/Create', $fake->calls[0]['command']);
        $this->assertNotContains('/Run', $fake->calls[0]['command']);
    }

    /**
     * "error": even a failure path must respond with JSON (never a
     * redirect) when requested as JSON, and never leak raw command
     * output — a redirect would navigate the page away and close the
     * modal before the user ever saw the error.
     */
    public function test_a_failing_install_as_json_request_still_returns_json_not_a_redirect(): void
    {
        $this->setOs('windows');
        $this->fakePhpBinary();
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed('', 'cannot find the file specified', 1)); // fresh re-check
        $fake->queueResult(FakeQueueWorkerCommandRunner::failed(
            '',
            'C:\Users\FAKE_SECRET_ADMIN\schtasks internal detail — ERROR: Access is denied.',
            5
        ));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.install'));

        $response->assertOk();
        $response->assertJson(['ok' => false, 'reason' => 'permission_denied']);
        $response->assertDontSee('FAKE_SECRET_ADMIN');
        $response->assertDontSee('Access is denied');
    }

    /**
     * The new read-only status route requires the same authentication
     * as every other Queue Worker route — a JSON request that isn't
     * signed in gets a 401 JSON body (Laravel's standard behaviour for
     * an unauthenticated request that expects JSON), never a page it
     * could redirect to.
     */
    public function test_the_status_endpoint_requires_authentication(): void
    {
        $response = $this->getJson(route('queue-worker.status'));

        $response->assertStatus(401);
    }

    // -----------------------------------------------------------------
    // Live-UI sync: the worker genuinely running must never keep showing
    // as "stopped" in the banner/card/Dashboard — see App\Services\
    // QueueWorkerUiStatusService::start()/install() (unconditional
    // Cache::forget right after the fresh re-check) and
    // resources/views/partials/queue-worker-modal.blade.php
    // (applyHealthyStatusEverywhereOnPage(), driven only by the same
    // status/status_label the status endpoint already returns).
    // -----------------------------------------------------------------

    private function snapshotCacheKey(): string
    {
        return 'queue_worker_ui_status:windows:'.config('queue_worker_ui.windows_task_name');
    }

    /**
     * A stale cached "stopped" snapshot (e.g. from before the worker
     * actually started) must not survive a start() call — even when
     * start() itself takes the "already_running" branch and issues only
     * a single live-process check. This is the exact scenario the bug
     * report describes: the worker is genuinely running, but the UI
     * (sourced from this same cache) still says stopped.
     */
    public function test_start_success_clears_the_worker_status_cache(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();

        // Prime a stale "stopped" snapshot in the cache, as if the page
        // had been rendered a moment ago while the worker was still
        // starting up (default fakeRunner() neutralises the live-process
        // detector, so this snapshot() call falls straight through to
        // schtasks).
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        app(\App\Services\QueueWorkerUiStatusService::class)->snapshot();
        $this->assertTrue(Cache::has($this->snapshotCacheKey()));

        // The worker is now actually running; start()'s own live-process
        // check confirms it.
        $this->bindRealProcessDetector();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok($this->processQueryJson([
            ['ProcessId' => 42, 'CommandLine' => base_path().'\\artisan queue:work'],
        ])));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->postJson(route('queue-worker.start'));

        $response->assertJson(['ok' => false, 'reason' => 'already_running']);
        $this->assertFalse(Cache::has($this->snapshotCacheKey()));
    }

    /**
     * Same guarantee for install() — its "already_running" branch must
     * also never leave a stale cached snapshot behind.
     */
    public function test_install_success_clears_the_worker_status_cache(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        app(\App\Services\QueueWorkerUiStatusService::class)->snapshot();
        $this->assertTrue(Cache::has($this->snapshotCacheKey()));

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $this->actingAs($user)->postJson(route('queue-worker.install'));

        $this->assertFalse(Cache::has($this->snapshotCacheKey()));
    }

    /**
     * The only status source anywhere in this feature is
     * App\Services\QueueWorkerUiStatusService::snapshot() — the
     * Dashboard's own health check (App\Services\DashboardService::
     * queueWorkerHealth()) must read the exact same cached value, never
     * a second independent detectStatus() call (which would risk a
     * second cache entry / a second source of truth going out of sync
     * with the first).
     */
    public function test_dashboard_and_collect_page_share_the_single_cached_snapshot(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();

        // Only one command should ever be run to serve BOTH the
        // Dashboard chip and the /collect card within the cache TTL —
        // proof there is exactly one status source being read twice,
        // not two independent detections.
        $this->actingAs($user)->get(route('dashboard'))->assertOk();
        $this->actingAs($user)->get(route('collect.index'))->assertOk();

        $this->assertCount(1, $fake->calls);
    }

    /**
     * A worker that never actually starts must keep reporting "stopped"
     * consistently across every surface (status endpoint, banner,
     * Dashboard) — the cache-freshness fix above must never cause a
     * genuinely-stopped worker to be reported as healthy.
     */
    public function test_still_stopped_worker_keeps_reporting_stopped_everywhere(): void
    {
        $this->setOs('windows');
        $fake = $this->fakeRunner();
        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->getJson(route('queue-worker.status'));

        $response->assertJson(['status' => 'stopped']);

        $fake->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Ready\r\n"));
        $dashboard = $this->actingAs($user)->get(route('dashboard'));
        $dashboard->assertOk();
        $dashboard->assertSee(__('app.queue_worker_status_stopped'));
    }

    /**
     * The shared DOM-sync helper (window.QueueWorkerUi in
     * resources/views/partials/queue-worker-dom-sync.blade.php) must
     * exist and be used by BOTH the install()/Recovery modal and the
     * plain-start inline handler, and the Dashboard chip markup must
     * carry the data-service marker it depends on to find the right
     * chip — a light, backend-provable contract check standing in for a
     * real browser DOM assertion (this suite has no JS runtime).
     */
    public function test_dom_sync_helper_updates_banner_badge_and_dashboard_dot_on_healthy_without_reload(): void
    {
        $domSyncJs = File::get(resource_path('views/partials/queue-worker-dom-sync.blade.php'));
        $modalJs = File::get(resource_path('views/partials/queue-worker-modal.blade.php'));
        $inlineJs = File::get(resource_path('views/partials/queue-worker-start-inline.blade.php'));

        $this->assertStringContainsString('applyHealthyStatusEverywhereOnPage', $domSyncJs);
        $this->assertStringContainsString('hideActionForms', $domSyncJs);
        $this->assertStringContainsString(".queue-worker-banner, .queue-worker-banner-compact", $domSyncJs);
        $this->assertStringContainsString('.status-badge[data-queue-worker-status]', $domSyncJs);
        $this->assertStringContainsString('[data-service="queue_worker"][data-health]', $domSyncJs);

        // Both call sites actually use the shared helper rather than
        // re-implementing their own copy.
        $this->assertStringContainsString('window.QueueWorkerUi.applyHealthyStatusEverywhereOnPage', $modalJs);
        $this->assertStringContainsString('window.QueueWorkerUi.applyHealthyStatusEverywhereOnPage', $inlineJs);
        $this->assertStringContainsString('window.QueueWorkerUi.hideActionForms', $inlineJs);

        // Never a page navigation on success — no location.assign/reload
        // anywhere in any of these partials.
        foreach ([$domSyncJs, $modalJs, $inlineJs] as $source) {
            $this->assertStringNotContainsString('location.reload', $source);
            $this->assertStringNotContainsString('location.href', $source);
        }

        $this->setOs('windows');
        $this->fakeRunner()->queueResult(FakeQueueWorkerCommandRunner::ok("Status:               Running\r\n"));

        $user = User::factory()->create();
        $response = $this->actingAs($user)->get(route('dashboard'));

        $response->assertOk();
        $response->assertSee('data-service="queue_worker"', false);
    }
}
