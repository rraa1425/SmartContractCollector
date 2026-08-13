<?php

namespace App\Services;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Builds the real Queue Worker status snapshot behind the banner (shared
 * layout), the /collect status card, and the Dashboard system-status chip.
 *
 * Two distinct Windows action paths, deliberately kept separate:
 *   - start()   — the plain "تشغيل Queue Worker" button (everywhere it
 *     appears: /collect, the shared banner, the admin page). Launches
 *     storage/app/queue-worker/run-worker.bat directly as an independent,
 *     detached process (`cmd.exe /c start "" <bat>`) — the Windows
 *     Scheduled Task is never touched by this path at all. A short,
 *     synchronous wait then re-checks the live process to confirm the
 *     launch actually took before responding.
 *   - install() — "تثبيت وتشغيل Queue Worker" / the admin "إعادة إنشاء
 *     إعدادات Queue Worker" recovery button. The one place that still
 *     creates/repairs/runs the Windows Scheduled Task (App\Services\
 *     QueueWorkerInstaller), so a Windows user never has to open
 *     PowerShell by hand for the durable, survives-a-reboot setup.
 * adminDiagnostics() (used only by "الإدارة → إدارة Queue Worker",
 * App\Http\Controllers\Admin\QueueWorkerController) exposes the same
 * detection plus the implementation details an ordinary user never
 * needs — still entirely read-only.
 *
 * Detection (snapshot()/adminDiagnostics(), and start()'s own launch
 * confirmation) is read-only and safe by construction:
 *   - Windows: a live `php.exe ... artisan queue:work` process for this
 *     project (App\Services\QueueWorkerProcessDetector) first, then
 *     `schtasks /Query /TN "<configured name>" /FO LIST /V` as a fallback
 *     (start() itself only ever uses the live-process check — see its own
 *     docblock)
 *   - Linux:   `supervisorctl status <configured name>`
 *   - anything else (typical shared hosting): always "unsupported", no
 *     command is ever run.
 * Every command runs through App\Services\QueueWorkerCommandRunnerContract
 * with a short timeout; a timeout, a missing executable, or any other
 * failure is always caught here and reported as "unknown" — this service
 * can never turn an external-command failure into a 500 for the page that
 * renders it. The configured task/program name (config/queue_worker_ui.php)
 * is the ONLY source for the command's arguments — never the request, and
 * never a hardcoded project name.
 */
class QueueWorkerUiStatusService
{
    public const STATUS_HEALTHY = 'healthy';

    public const STATUS_STOPPED = 'stopped';

    public const STATUS_MISSING = 'missing';

    public const STATUS_UNSUPPORTED = 'unsupported';

    public const STATUS_UNKNOWN = 'unknown';

    /**
     * @var list<string>
     */
    public const STATUSES = [
        self::STATUS_HEALTHY,
        self::STATUS_STOPPED,
        self::STATUS_MISSING,
        self::STATUS_UNSUPPORTED,
        self::STATUS_UNKNOWN,
    ];

    public const OS_WINDOWS = 'windows';

    public const OS_LINUX = 'linux';

    public const OS_OTHER = 'other';

    public function __construct(
        private readonly QueueWorkerCommandRunnerContract $commandRunner,
        private readonly QueueWorkerInstaller $installer,
        private readonly QueueWorkerProcessDetector $processDetector,
    ) {
    }

    /**
     * @return array{
     *     status: string,
     *     os: string,
     *     environment: string,
     *     mode: string,
     *     worker_name: string,
     *     task_name: string,
     *     supervisor_name: string,
     *     queue_connection: string,
     *     pending_jobs: int,
     *     failed_jobs: int,
     *     checked_at: \Illuminate\Support\Carbon,
     *     status_label: string,
     *     os_label: string,
     *     environment_label: string,
     *     mode_label: string,
     *     show_banner: bool,
     *     show_windows_start_button: bool,
     *     show_windows_install_button: bool,
     *     show_linux_stopped_hint: bool,
     *     show_missing_instructions: bool,
     *     show_unsupported_instructions: bool,
     *     show_unknown_hint: bool,
     * }
     */
    public function snapshot(): array
    {
        $os = $this->normalizedOs();
        $workerName = $this->workerName($os);

        $status = Cache::remember(
            $this->cacheKey($os, $workerName),
            max(1, (int) config('queue_worker_ui.cache_ttl_seconds', 8)),
            fn () => $this->detectStatus($os, $workerName)
        );

        return $this->buildSnapshot($status, $os, $workerName);
    }

    /**
     * Windows-only: launches the worker directly and independently — no
     * Scheduled Task involved at all (that machinery belongs exclusively
     * to install(), the admin "إعادة إنشاء إعدادات Queue Worker" recovery
     * action — see its own docblock). Always re-checks the real, live
     * process first — never trusts a stale cached "stopped" — so a
     * genuinely-running worker is never started twice.
     *
     * Flow:
     *   1. A live `php.exe ... artisan queue:work` process already
     *      running for THIS project (App\Services\
     *      QueueWorkerProcessDetector) => nothing to do, reported as
     *      already running. This is the ONLY check used here — unlike
     *      install()/snapshot(), start() never even queries schtasks.
     *   2. run-worker.bat is (re)created if missing/stale, exactly as
     *      install() already does (App\Services\QueueWorkerInstaller —
     *      base_path()/storage_path()/QueueWorkerPhpCliDetector only,
     *      never a hardcoded project path).
     *   3. The .bat is launched directly and detached via
     *      `cmd.exe /c start "" <bat>` (see launchDetached() — never
     *      `start /B`, never taskkill, never anything that could stop an
     *      existing process). The HTTP request never waits for
     *      queue:work itself (which runs forever) to exit — only for the
     *      near-instant launcher command.
     *   4. After a short, configurable wait (waitForConfirmation()), the
     *      live process is re-checked to CONFIRM the launch actually
     *      took — never trusting the launcher command's own zero exit
     *      code as proof by itself.
     *
     * The snapshot() cache is forgotten both up front and again after the
     * outcome is known, so the very next snapshot() read (banner/card/
     * Dashboard, or the read-only status endpoint) always reflects what
     * was just verified here — never a stale value.
     *
     * @return array{ok: bool, reason: ?string}
     */
    public function start(): array
    {
        $os = $this->normalizedOs();

        if ($os !== self::OS_WINDOWS) {
            return ['ok' => false, 'reason' => 'unsupported'];
        }

        $taskName = $this->workerName($os);

        Cache::forget($this->cacheKey($os, $taskName));

        if ($this->liveWorkerProcessIsRunning()) {
            return ['ok' => false, 'reason' => 'already_running'];
        }

        try {
            $batPath = $this->installer->ensureValidRunWorkerBat();
        } catch (QueueWorkerPhpCliNotFoundException) {
            return ['ok' => false, 'reason' => 'php_cli_not_found'];
        } catch (Throwable) {
            return ['ok' => false, 'reason' => 'misconfigured'];
        }

        if (! $this->launchDetached($batPath)) {
            return ['ok' => false, 'reason' => 'command_failed'];
        }

        $this->waitForConfirmation();

        Cache::forget($this->cacheKey($os, $taskName));

        if ($this->liveWorkerProcessIsRunning()) {
            return ['ok' => true, 'reason' => null];
        }

        return ['ok' => false, 'reason' => 'command_failed'];
    }

    /**
     * Launches run-worker.bat as a new, independent, detached process:
     * `cmd.exe /c start "" <bat>`. The empty '' argument is the required
     * window-title placeholder `start` itself needs so it never mistakes
     * the quoted .bat path for a title. Deliberately never `start /B`
     * (would tie the child to this same console/process group instead of
     * fully detaching it) and never a raw shell string — array arguments
     * only, resolved through the exact same
     * App\Services\QueueWorkerCommandRunnerContract seam every other
     * command in this class uses. Never taskkill, never touches any
     * existing process.
     *
     * The OUTER `cmd.exe /c start ...` call is what run()/Symfony Process
     * waits on — and `start` itself is what makes this non-blocking: it
     * hands the new process off to Windows and returns almost instantly,
     * so the HTTP request never waits for queue:work (which runs
     * forever) to exit.
     */
    private function launchDetached(string $batPath): bool
    {
        try {
            $result = $this->commandRunner->run(
                ['cmd.exe', '/c', 'start', '', $batPath],
                $this->timeout()
            );
        } catch (Throwable) {
            return false;
        }

        return $result->ok && ! $result->timedOut;
    }

    /**
     * A short, fixed pause before re-checking the live process — long
     * enough for a freshly-`start`-ed cmd.exe/php.exe to actually
     * register in a process enumeration, short enough the HTTP request
     * never feels hung. Configurable (config/queue_worker_ui.php
     * start_confirmation_wait_seconds) rather than a magic number baked
     * in here — the test suite overrides it to 0 so the whole suite
     * never pays this wait in real time.
     */
    private function waitForConfirmation(): void
    {
        $seconds = max(0.0, (float) config('queue_worker_ui.start_confirmation_wait_seconds', 1.5));

        if ($seconds > 0) {
            usleep((int) round($seconds * 1_000_000));
        }
    }

    /**
     * Windows-only "تثبيت وتشغيل Queue Worker" / admin "إعادة إنشاء
     * إعدادات Queue Worker" — the one recovery path for a genuinely
     * broken/missing setup, so a user never has to open PowerShell by
     * hand. Always re-checks the real, non-cached status first, same as
     * start():
     *   - healthy  -> nothing to do, reported as already running.
     *   - stopped  -> re-verifies run-worker.bat is correct (regenerating
     *                 it if an earlier broken install left it pointing at
     *                 the wrong executable), then reuses the existing
     *                 Scheduled Task (schtasks /Run) — never recreates the
     *                 task itself.
     *   - missing  -> writes/verifies run-worker.bat (App\Services\
     *                 QueueWorkerInstaller), registers it as a Scheduled
     *                 Task (schtasks /Create), confirms it genuinely
     *                 exists via a fresh /Query, then runs it.
     *   - unknown  -> never installs automatically — the real state could
     *                 not be verified, so nothing is created or started.
     *
     * @return array{ok: bool, reason: ?string}
     */
    public function install(): array
    {
        $os = $this->normalizedOs();

        if ($os !== self::OS_WINDOWS) {
            return ['ok' => false, 'reason' => 'unsupported'];
        }

        $taskName = $this->workerName($os);
        $currentStatus = $this->detectStatus($os, $taskName);

        // Same cache-freshness guarantee as start() above — see its
        // comment for why this must happen unconditionally, before the
        // healthy/recovery branch below.
        Cache::forget($this->cacheKey($os, $taskName));

        if ($currentStatus === self::STATUS_HEALTHY) {
            return ['ok' => true, 'reason' => 'already_running'];
        }

        return $this->recoverAndRun($os, $taskName, $currentStatus);
    }

    /**
     * Windows-only "إعادة إنشاء إعدادات Queue Worker" — the admin page's
     * dedicated repair/recreate action (App\Http\Controllers\Admin\
     * QueueWorkerController::recreate()), deliberately separate from
     * install() above: install() also backs the general-access "تثبيت
     * وتشغيل Queue Worker" button (POST /queue-worker/install, used on
     * /collect and the shared banner), whose established behavior is to
     * start the worker afterward — that must stay unchanged. This method
     * repairs/verifies the Scheduled Task's configuration ONLY and never
     * calls `schtasks /Run`, regardless of the resulting state.
     *
     * Root cause this exists to fix: the Scheduled Task can end up
     * pointing at a stale .bat from a previous project location/name
     * (e.g. an old `C:\...\rj14\...\run-worker.bat`) after the project
     * folder moved or was renamed. The previous single recovery path
     * (still used by install() above, see ensureTaskTrPointsToBat())
     * trusted `schtasks /Change`'s own zero exit code as proof the task
     * was actually updated — a real, observed Windows quirk is that
     * `/Change /TR` can report success without the Action genuinely
     * changing. This method never trusts a command's exit code alone:
     *
     *   1. Regenerate run-worker.bat for the CURRENT project (App\Services\
     *      QueueWorkerInstaller — base_path()/storage_path() only, never a
     *      hardcoded path).
     *   2. Unconditionally run `schtasks /Create /TN <configured name> /TR
     *      <new .bat> /SC ONLOGON /RL LIMITED /F`. `/F` replaces an
     *      existing task of the exact same name outright — no separate
     *      `/Delete` step is needed (or safer: a delete-then-create would
     *      leave a window where the task briefly would not exist at all if
     *      creation then failed). Only ever the one exact, configured task
     *      name (config('queue_worker_ui.windows_task_name')) — never a
     *      request-supplied name, never any other Scheduled Task.
     *   3. ALWAYS read the task's action back afterward via a fresh
     *      `schtasks /Query /TN <name> /XML` (readTaskTr()) — never
     *      skipped, regardless of /Create's own reported exit code.
     *   4. Compare the read-back value against the expected .bat path
     *      (taskActionMatchesBat() — realpath() first, falling back to a
     *      textual quote/slash/case-normalized comparison for a stale
     *      action whose target no longer exists on disk at all, e.g. the
     *      old rj14 .bat after that folder was removed).
     *   5. `ok` is true ONLY when the read-back action genuinely matches —
     *      never merely because /Create returned exit code 0.
     *
     * Never runs the task, never touches the live worker process, and
     * never affects any Scheduled Task other than the one exact configured
     * name.
     *
     * @return array{
     *     ok: bool,
     *     reason: ?string,
     *     task_name: ?string,
     *     bat_path: ?string,
     *     expected_action: ?string,
     *     actual_action: ?string,
     *     matches: ?bool,
     *     started: bool,
     * }
     */
    public function recreateConfiguration(): array
    {
        $os = $this->normalizedOs();

        if ($os !== self::OS_WINDOWS) {
            return $this->recreateResult(false, 'unsupported', null, null, null, null);
        }

        $taskName = $this->workerName($os);

        try {
            $batPath = $this->installer->ensureValidRunWorkerBat();
        } catch (QueueWorkerPhpCliNotFoundException) {
            return $this->recreateResult(false, 'php_cli_not_found', $taskName, null, null, null);
        } catch (Throwable) {
            return $this->recreateResult(false, 'misconfigured', $taskName, null, null, null);
        }

        try {
            $createResult = $this->commandRunner->run(
                ['schtasks', '/Create', '/TN', $taskName, '/TR', $batPath, '/SC', 'ONLOGON', '/RL', 'LIMITED', '/F'],
                $this->timeout()
            );
            $createOk = $createResult->ok;
            $createOutput = $createResult->output.' '.$createResult->errorOutput;
        } catch (Throwable) {
            $createOk = false;
            $createOutput = '';
        }

        // The read-back happens unconditionally — even when /Create itself
        // reported a non-zero exit — so the dialog always shows the real
        // current state of the task, never just the command's own claim.
        $actualAction = $this->readTaskTr($taskName);
        $matches = $actualAction !== null && $this->taskActionMatchesBat($actualAction, $batPath);

        Cache::forget($this->cacheKey($os, $taskName));

        if (! $createOk) {
            $permissionDenied = $this->isPermissionDeniedOutput($createOutput);

            return $this->recreateResult(
                false,
                $permissionDenied ? 'permission_denied' : 'command_failed',
                $taskName,
                $batPath,
                $actualAction,
                $matches
            );
        }

        if (! $matches) {
            return $this->recreateResult(false, 'task_tr_mismatch', $taskName, $batPath, $actualAction, false);
        }

        return $this->recreateResult(true, null, $taskName, $batPath, $actualAction, true);
    }

    /**
     * @return array{
     *     ok: bool, reason: ?string, task_name: ?string, bat_path: ?string,
     *     expected_action: ?string, actual_action: ?string, matches: ?bool,
     *     started: bool,
     * }
     */
    private function recreateResult(
        bool $ok,
        ?string $reason,
        ?string $taskName,
        ?string $batPath,
        ?string $actualAction,
        ?bool $matches,
    ): array {
        return [
            'ok' => $ok,
            'reason' => $reason,
            'task_name' => $taskName,
            'bat_path' => $batPath,
            'expected_action' => $batPath,
            'actual_action' => $actualAction,
            'matches' => $matches,
            // recreateConfiguration() never calls schtasks /Run — always
            // false, unconditionally, regardless of outcome.
            'started' => false,
        ];
    }

    /**
     * Compares a Scheduled Task's current action (as read back from
     * Windows via readTaskTr()) against the canonical run-worker.bat this
     * request just (re)generated. realpath() first (resolves slash
     * direction/drive-letter case for two paths that both genuinely exist
     * on disk); when either side cannot be resolved this way — most
     * notably a stale action pointing at a .bat that no longer exists at
     * all, e.g. the old rj14 project's script after that folder was
     * removed — falls back to a textual comparison with surrounding
     * quotes stripped and slash direction/case normalized, so a genuinely
     * different (but still real) path is never mistaken for a match, and
     * a stale/deleted path is never mistaken for "cannot tell".
     */
    private function taskActionMatchesBat(string $currentAction, string $expectedBat): bool
    {
        $currentClean = $this->stripSurroundingQuotes(trim($currentAction));
        $expectedClean = $this->stripSurroundingQuotes(trim($expectedBat));

        $currentReal = realpath($currentClean);
        $expectedReal = realpath($expectedClean);

        if ($currentReal !== false && $expectedReal !== false) {
            return $currentReal === $expectedReal;
        }

        return $this->normalizeForTextualComparison($currentClean) === $this->normalizeForTextualComparison($expectedClean);
    }

    private function normalizeForTextualComparison(string $path): string
    {
        return strtolower(str_replace('/', '\\', $path));
    }

    private function stripSurroundingQuotes(string $value): string
    {
        if (strlen($value) >= 2 && $value[0] === '"' && $value[-1] === '"') {
            return substr($value, 1, -1);
        }

        return $value;
    }

    /**
     * Used by recreateConfiguration()'s own /Create failure branch — the
     * same "does this command's output indicate a Windows permission
     * problem, not a generic failure" check createAndRunTask() already
     * applies inline for install()'s /Create call (left untouched here,
     * to avoid touching install()'s existing, already-tested behavior),
     * so both report the identical permission_denied reason for the
     * identical underlying cause.
     */
    private function isPermissionDeniedOutput(string $combined): bool
    {
        $lower = strtolower($combined);

        return str_contains($lower, 'access is denied')
            || str_contains($lower, 'administrator')
            || str_contains($lower, 'elevat');
    }

    /**
     * Windows/Linux read-only diagnostics for "الإدارة → إدارة Queue
     * Worker" (App\Http\Controllers\Admin\QueueWorkerController) — a
     * superset of snapshot() with implementation details an ordinary
     * user never needs: the expected run-worker.bat path and whether it
     * currently exists, the Scheduled Task's actual current /TR and
     * whether it matches the expected .bat, and the detected PHP CLI/
     * project root (both via the exact same App\Services\
     * QueueWorkerInstaller/QueueWorkerPhpCliDetector every other action
     * already uses — nothing new is resolved here).
     *
     * Always a fresh, non-cached detectStatus() call, like start()/
     * install() (never reading snapshot()'s short-lived cache) — an
     * admin explicitly opening this page wants the real-time truth.
     * Purely read-only: never writes run-worker.bat, never runs
     * schtasks /Create, /Change, /Run, or taskkill, and never touches
     * Supervisor.
     *
     * The fresh result IS written into that same cache (never just
     * read from it) immediately after detection — this admin page's
     * own layout renders the shared queue-worker-status-*.blade.php
     * partials in the very same request, and those read via
     * snapshot(). Without this, a single page load would run the real
     * schtasks/supervisorctl (and PowerShell/CIM) commands twice —
     * once here, once again for the layout's own snapshot() — wasteful
     * at best, and a source of two detections disagreeing with each
     * other at worst. One detectStatus() call now feeds both.
     *
     * @return array<string, mixed>
     */
    public function adminDiagnostics(): array
    {
        $os = $this->normalizedOs();
        $workerName = $this->workerName($os);

        // Windows uses the detailed variant directly (instead of
        // detectStatus()) so the live-process flag below comes from
        // this SAME detection pass — never a second QueueWorkerProcessDetector
        // call just to display it.
        $liveProcessDetected = null;

        if ($os === self::OS_WINDOWS) {
            $detail = $this->detectWindowsStatusDetailed($workerName);
            $status = $detail['status'];
            $liveProcessDetected = $detail['live_process_detected'];
        } else {
            $status = $this->detectStatus($os, $workerName);
        }

        Cache::put(
            $this->cacheKey($os, $workerName),
            $status,
            max(1, (int) config('queue_worker_ui.cache_ttl_seconds', 8))
        );

        $diagnostics = $this->buildSnapshot($status, $os, $workerName) + [
            'project_root' => null,
            'php_cli' => null,
            'bat_path' => null,
            'bat_exists' => null,
            'task_to_run' => null,
            'tr_matches' => null,
            'live_process_detected' => $liveProcessDetected,
        ];

        if ($os !== self::OS_WINDOWS) {
            return $diagnostics;
        }

        $batPath = storage_path('app/queue-worker/run-worker.bat');
        $diagnostics['bat_path'] = $batPath;
        $diagnostics['bat_exists'] = is_file($batPath);

        try {
            $diagnostics['project_root'] = $this->installer->projectPath();
        } catch (Throwable) {
            $diagnostics['project_root'] = null;
        }

        try {
            $workerCommand = $this->installer->workerCommand();
            $diagnostics['php_cli'] = $workerCommand[0] ?? null;
        } catch (Throwable) {
            $diagnostics['php_cli'] = null;
        }

        $currentTr = $this->readTaskTr($workerName);
        $diagnostics['task_to_run'] = $currentTr;

        if ($currentTr !== null) {
            $currentReal = realpath($currentTr);
            $expectedReal = realpath($batPath);
            $diagnostics['tr_matches'] = $currentReal !== false && $expectedReal !== false && $currentReal === $expectedReal;
        }

        return $diagnostics;
    }

    /**
     * Shared by start() and install() for every non-healthy status —
     * the only difference between the two public methods is what a
     * healthy worker reports back (start() treats it as nothing-to-do
     * with ok:false, install() with ok:true), never how a stopped/
     * missing worker gets recovered.
     *
     *   - stopped -> re-verifies run-worker.bat is correct (regenerating
     *                it if missing entirely, or if an earlier broken
     *                install left it pointing at the wrong executable —
     *                the file's mere existence is never treated as
     *                proof), corrects the Scheduled Task's /TR if it
     *                still points at a stale/nonexistent .bat (e.g.
     *                after the project moved directories), then reuses
     *                the existing Scheduled Task (schtasks /Run). If the
     *                /TR correction itself cannot be applied (observed
     *                on a real machine: `schtasks /Change /TR` alone
     *                demands the task's run-as password interactively
     *                and fails with "Access is denied" when nothing can
     *                answer that prompt, even though the task itself is
     *                otherwise perfectly usable) or the current /TR
     *                could not even be read, the task is recreated from
     *                scratch via `/Create /F` — the exact same repair
     *                the MISSING branch already performs — rather than
     *                giving up on an otherwise-fixable task.
     *   - missing -> writes/verifies run-worker.bat (App\Services\
     *                QueueWorkerInstaller), registers it as a Scheduled
     *                Task (schtasks /Create), confirms it genuinely
     *                exists via a fresh /Query, then runs it.
     *   - unknown -> never installs/runs automatically — the real state
     *                could not be verified, so nothing is created or
     *                started.
     *
     * @return array{ok: bool, reason: ?string}
     */
    private function recoverAndRun(string $os, string $taskName, string $currentStatus): array
    {
        if ($currentStatus === self::STATUS_STOPPED) {
            try {
                $batPath = $this->installer->ensureValidRunWorkerBat();
            } catch (QueueWorkerPhpCliNotFoundException) {
                return ['ok' => false, 'reason' => 'php_cli_not_found'];
            } catch (Throwable) {
                return ['ok' => false, 'reason' => 'misconfigured'];
            }

            // The task itself may have been installed on a previous
            // machine/path layout (e.g. before the project moved from
            // its old directory to the current one). Even when a
            // previous run() succeeded before, after a project move the
            // task's /TR can still point at a stale .bat that no longer
            // exists or no longer belongs to this project. Before /Run,
            // re-check the task's current /TR against the freshly
            // -written .bat and, on a mismatch, try `schtasks /Change
            // /TN ... /TR <newBat>` — never just call /Run against the
            // stale /TR, which would silently start the wrong/missing
            // bat and report success.
            $trUpdate = $this->ensureTaskTrPointsToBat($taskName, $batPath);
            if ($trUpdate !== null) {
                // /Change couldn't repair the task in place (or its
                // current /TR couldn't even be read) — recreate it from
                // scratch instead of giving up, exactly like the
                // MISSING branch below. This is what actually recovers
                // from the real failure this fix targets: `schtasks
                // /Change /TR` alone can demand the task's run-as
                // password interactively and fail with "Access is
                // denied" purely because the Action changed, even
                // though `/Create /F` against the very same task name
                // succeeds outright.
                return $this->createAndRunTask($os, $taskName);
            }

            return $this->runExistingTask($os, $taskName);
        }

        if ($currentStatus === self::STATUS_MISSING) {
            return $this->createAndRunTask($os, $taskName);
        }

        // STATUS_UNKNOWN (or, defensively, STATUS_UNSUPPORTED — never
        // actually reachable here since $os === OS_WINDOWS): the real
        // state could not be verified, so this never falls through to an
        // automatic install.
        return ['ok' => false, 'reason' => 'unknown'];
    }

    /**
     * Compares the Windows Scheduled Task's current /TR (the command the
     * task will invoke when it fires or when /Run is called) with the
     * canonical run-worker.bat this installer just wrote. If they match,
     * nothing happens (the existing task is already wired to the right
     * .bat). On a mismatch — classically after the project folder moved
     * (e.g. `C:\old\path\to\project\...` → `C:\new\path\to\project\...`),
     * where the task itself still exists under the same `-TaskName` but its
     * /TR still points at the long-dead old .bat — this issues `schtasks
     * /Change /TN <name> /TR <newBat>`.
     *
     * Returns:
     *   - null          → either the /TR already matched, or the /Change
     *                      succeeded; the caller may proceed to /Run.
     *   - a reason key  → 'command_failed' (the /Change itself was attempted
     *                      but returned a non-zero exit), or
     *                      'task_tr_unreadable' (the current /TR could not
     *                      even be read from the task — e.g. the task was
     *                      deleted between detectStatus() and here, or the
     *                      /Query output changed shape). In both cases the
     *                      caller MUST NOT call /Run, since doing so would
     *                      either silently start the wrong .bat or fail
     *                      opaquely.
     *
     * Never throws — every failure path is converted to a reason key, so
     * the caller's branch (install()'s STOPPED path) can report it
     * cleanly instead of turning a schtasks failure wall into a 500.
     */
    private function ensureTaskTrPointsToBat(string $taskName, string $expectedBat): ?string
    {
        $currentTr = $this->readTaskTr($taskName);

        if ($currentTr === null) {
            return 'task_tr_unreadable';
        }

        // Normalise both paths via realpath() so a difference that is
        // purely textual (drive letter case, forward/back slashes) does
        // not trigger a needless /Change.
        $currentReal = realpath($currentTr);
        $expectedReal = realpath($expectedBat);

        if ($currentReal !== false && $expectedReal !== false && $currentReal === $expectedReal) {
            return null;
        }

        try {
            $result = $this->commandRunner->run(
                ['schtasks', '/Change', '/TN', $taskName, '/TR', $expectedBat],
                $this->timeout()
            );
        } catch (Throwable) {
            return 'command_failed';
        }

        return $result->ok ? null : 'command_failed';
    }

    /**
     * Reads the Windows Scheduled Task's currently-registered /TR (the
     * .bat path the task invokes). Uses the XML export (`schtasks /Query
     * /TN <name> /XML`) rather than the LIST view, because the XML's
     * <Command> node is the single, parseable source for the action's
     * executable path; the LIST view's "Task To Run" line may quote or
     * truncate, especially if the path contains spaces.
     *
     * Returns null if the task no longer exists, the query failed, or the
     * <Command> node could not be located — every one of which is treated
     * by ensureTaskTrPointsToBat() as "do not /Run against an unknown
     * state", and by adminDiagnostics() as "unknown" for display.
     */
    private function readTaskTr(string $taskName): ?string
    {
        try {
            $result = $this->commandRunner->run(
                ['schtasks', '/Query', '/TN', $taskName, '/XML'],
                $this->timeout()
            );
        } catch (Throwable) {
            return null;
        }

        if (! $result->ok) {
            return null;
        }

        if (preg_match('#<Command>([^<]+)</Command>#i', $result->output, $m) !== 1) {
            return null;
        }

        return trim($m[1]);
    }

    /**
     * Runs an already-existing Scheduled Task (`schtasks /Run`) — shared
     * by start() (button shown when "stopped") and install() (the
     * "stopped" and post-create branches), so a stopped-but-installed task
     * is always resumed via its existing definition, never recreated.
     *
     * @return array{ok: bool, reason: ?string}
     */
    private function runExistingTask(string $os, string $taskName): array
    {
        try {
            $result = $this->commandRunner->run(['schtasks', '/Run', '/TN', $taskName], $this->timeout());
        } catch (Throwable) {
            return ['ok' => false, 'reason' => 'command_failed'];
        }

        if (! $result->ok) {
            return ['ok' => false, 'reason' => 'command_failed'];
        }

        Cache::forget($this->cacheKey($os, $taskName));

        return ['ok' => true, 'reason' => null];
    }

    /**
     * install()'s "missing" branch: writes run-worker.bat, registers it as
     * a Scheduled Task, verifies it genuinely exists now, then starts it.
     * Every argument passed to `schtasks /Create` is either the configured
     * task name or the path this class itself just wrote — never anything
     * from a request.
     *
     * @return array{ok: bool, reason: ?string}
     */
    private function createAndRunTask(string $os, string $taskName): array
    {
        try {
            $batPath = $this->installer->ensureValidRunWorkerBat();
        } catch (QueueWorkerPhpCliNotFoundException) {
            return ['ok' => false, 'reason' => 'php_cli_not_found'];
        } catch (Throwable) {
            return ['ok' => false, 'reason' => 'misconfigured'];
        }

        try {
            $createResult = $this->commandRunner->run(
                ['schtasks', '/Create', '/TN', $taskName, '/TR', $batPath, '/SC', 'ONLOGON', '/RL', 'LIMITED', '/F'],
                $this->timeout()
            );
        } catch (Throwable) {
            return ['ok' => false, 'reason' => 'command_failed'];
        }

        if (! $createResult->ok) {
            $combined = strtolower($createResult->output.' '.$createResult->errorOutput);

            $permissionDenied = str_contains($combined, 'access is denied')
                || str_contains($combined, 'administrator')
                || str_contains($combined, 'elevat');

            return ['ok' => false, 'reason' => $permissionDenied ? 'permission_denied' : 'command_failed'];
        }

        // A zero exit code from /Create is not, by itself, trusted as
        // proof the task really exists — a fresh, uncached /Query must
        // stop reporting "missing" first. This never opens a PowerShell
        // window for the user and never surfaces raw command output.
        if ($this->detectStatus($os, $taskName) === self::STATUS_MISSING) {
            return ['ok' => false, 'reason' => 'command_failed'];
        }

        return $this->runExistingTask($os, $taskName);
    }

    private function detectStatus(string $os, string $workerName): string
    {
        return match ($os) {
            self::OS_WINDOWS => $this->detectWindowsStatus($workerName),
            self::OS_LINUX => $this->detectLinuxStatus($workerName),
            default => self::STATUS_UNSUPPORTED,
        };
    }

    private function detectWindowsStatus(string $taskName): string
    {
        return $this->detectWindowsStatusDetailed($taskName)['status'];
    }

    /**
     * Same detection as detectWindowsStatus(), plus whether a live,
     * this-project process was what actually decided it — surfaced to
     * "الإدارة → إدارة Queue Worker" (adminDiagnostics()) so an admin
     * can see whether "healthy" came from a real running php.exe or
     * merely from the scheduler's own (sometimes stale) Status. A
     * single QueueWorkerProcessDetector call feeds both the status
     * and this flag — never queried twice.
     *
     * @return array{status: string, live_process_detected: bool}
     */
    private function detectWindowsStatusDetailed(string $taskName): array
    {
        // Live-process check runs FIRST, before the scheduled-task
        // query. On Windows, `schtasks /Query` reports the task's
        // Status as "Ready" once the scheduler has fired it, even
        // while its child php.exe process is still actively consuming
        // the queue in the background. Relying on Status alone
        // produced a false "stopped" whenever the task fired but the
        // process outlived the scheduler's notion of "running". A live
        // process that genuinely belongs to THIS project (artisan
        // queue:work + base_path()) is unambiguous proof the worker
        // is running — never overruled by the task's own Status.
        $liveProcessDetected = $this->liveWorkerProcessIsRunning();

        if ($liveProcessDetected) {
            return ['status' => self::STATUS_HEALTHY, 'live_process_detected' => true];
        }

        try {
            $result = $this->commandRunner->run(
                ['schtasks', '/Query', '/TN', $taskName, '/FO', 'LIST', '/V'],
                $this->timeout()
            );
        } catch (Throwable) {
            return ['status' => self::STATUS_UNKNOWN, 'live_process_detected' => false];
        }

        if ($result->timedOut) {
            return ['status' => self::STATUS_UNKNOWN, 'live_process_detected' => false];
        }

        if (! $result->ok) {
            $combined = $result->output.' '.$result->errorOutput;

            // schtasks' own wording for "no such task" ("ERROR: The
            // system cannot find the file specified." / "...does not
            // exist...") — anything else non-zero (permissions, a
            // genuinely broken schtasks install, etc.) is reported as
            // "unknown" rather than guessed at.
            $status = (stripos($combined, 'cannot find') !== false || stripos($combined, 'does not exist') !== false)
                ? self::STATUS_MISSING
                : self::STATUS_UNKNOWN;

            return ['status' => $status, 'live_process_detected' => false];
        }

        if (preg_match('/^\s*Status:\s*(.+)$/mi', $result->output, $matches)) {
            $state = trim($matches[1]);

            $status = match (true) {
                stripos($state, 'running') !== false => self::STATUS_HEALTHY,
                stripos($state, 'ready') !== false => self::STATUS_STOPPED,
                stripos($state, 'disabled') !== false => self::STATUS_STOPPED,
                default => self::STATUS_UNKNOWN,
            };

            return ['status' => $status, 'live_process_detected' => false];
        }

        return ['status' => self::STATUS_UNKNOWN, 'live_process_detected' => false];
    }

    private function detectLinuxStatus(string $supervisorName): string
    {
        try {
            $result = $this->commandRunner->run(
                ['supervisorctl', 'status', $supervisorName],
                $this->timeout()
            );
        } catch (Throwable) {
            return self::STATUS_UNKNOWN;
        }

        if ($result->timedOut) {
            return self::STATUS_UNKNOWN;
        }

        // supervisorctl itself is not installed/available at all — this
        // machine has no persistent process manager, same as shared
        // hosting.
        if ($result->commandNotFound) {
            return self::STATUS_UNSUPPORTED;
        }

        $combined = trim($result->output.' '.$result->errorOutput);

        if (stripos($combined, 'no such process') !== false) {
            return self::STATUS_MISSING;
        }

        // Could not verify due to access rights, rather than genuinely
        // having no worker infrastructure at all.
        if (stripos($combined, 'permission denied') !== false || stripos($combined, 'refused') !== false) {
            return self::STATUS_UNKNOWN;
        }

        if (preg_match('/\bRUNNING\b/', $combined)) {
            return self::STATUS_HEALTHY;
        }

        if (preg_match('/\b(STOPPED|EXITED|FATAL|BACKOFF)\b/', $combined)) {
            return self::STATUS_STOPPED;
        }

        return self::STATUS_UNKNOWN;
    }

    /**
     * @return array{
     *     status: string, os: string, environment: string, mode: string,
     *     worker_name: string, task_name: string, supervisor_name: string,
     *     queue_connection: string, pending_jobs: int, failed_jobs: int,
     *     checked_at: \Illuminate\Support\Carbon, status_label: string,
     *     os_label: string, environment_label: string, mode_label: string,
     *     show_banner: bool, show_windows_start_button: bool,
     *     show_windows_install_button: bool, show_linux_stopped_hint: bool,
     *     show_missing_instructions: bool,
     *     show_unsupported_instructions: bool, show_unknown_hint: bool,
     * }
     */
    private function buildSnapshot(string $status, string $os, string $workerName): array
    {
        $environment = (string) config('queue_worker_ui.environment', 'local');
        $mode = $this->modeForOs($os);

        return [
            'status' => $status,
            'os' => $os,
            'environment' => $environment,
            'mode' => $mode,
            'worker_name' => $workerName,
            'task_name' => (string) config('queue_worker_ui.windows_task_name'),
            'supervisor_name' => (string) config('queue_worker_ui.linux_supervisor_name'),
            'queue_connection' => (string) config('queue.default'),
            'pending_jobs' => $this->safeTableCount('jobs'),
            'failed_jobs' => $this->safeTableCount('failed_jobs'),
            'checked_at' => now(),

            'status_label' => __('app.queue_worker_status_'.$status),
            'os_label' => match ($os) {
                self::OS_WINDOWS => 'Windows',
                self::OS_LINUX => 'Linux',
                default => __('app.queue_worker_os_other'),
            },
            'environment_label' => $this->environmentLabel($environment),
            'mode_label' => $this->modeLabel($mode),

            'show_banner' => $status !== self::STATUS_HEALTHY,
            'show_windows_start_button' => $status === self::STATUS_STOPPED && $os === self::OS_WINDOWS,
            // Windows + missing gets a real "تثبيت وتشغيل Queue Worker"
            // button instead of the generic contact-admin hint below —
            // see install(). Linux/other + missing is unchanged.
            'show_windows_install_button' => $status === self::STATUS_MISSING && $os === self::OS_WINDOWS,
            'show_linux_stopped_hint' => $status === self::STATUS_STOPPED && $os === self::OS_LINUX,
            'show_missing_instructions' => $status === self::STATUS_MISSING && $os !== self::OS_WINDOWS,
            'show_unsupported_instructions' => $status === self::STATUS_UNSUPPORTED,
            'show_unknown_hint' => $status === self::STATUS_UNKNOWN,
        ];
    }

    private function cacheKey(string $os, string $workerName): string
    {
        return 'queue_worker_ui_status:'.$os.':'.$workerName;
    }

    private function timeout(): float
    {
        return (float) config('queue_worker_ui.command_timeout_seconds', 3);
    }

    /**
     * Reports whether a real `php.exe ... artisan queue:work` process
     * belonging to this project is currently running on Windows. On
     * any failure to confirm (timeout, powershell missing, parse error,
     * non-Windows OS), returns false — the caller (detectWindowsStatus)
     * then falls back to the scheduled-task query below, which is the
     * safe default when live-process detection cannot confirm
     * anything. Never spawns, kills, or otherwise disturbs any
     * running process or job.
     */
    private function liveWorkerProcessIsRunning(): bool
    {
        try {
            $projectPath = $this->installer->projectPath();
        } catch (Throwable) {
            return false;
        }

        return $this->processDetector->isWorkerRunningForProject($projectPath);
    }

    private function workerName(string $os): string
    {
        return match ($os) {
            self::OS_WINDOWS => (string) config('queue_worker_ui.windows_task_name'),
            self::OS_LINUX => (string) config('queue_worker_ui.linux_supervisor_name'),
            default => '',
        };
    }

    private function safeTableCount(string $table): int
    {
        try {
            return (int) DB::table($table)->count();
        } catch (Throwable) {
            return 0;
        }
    }

    private function normalizedOs(): string
    {
        return match ((string) config('queue_worker_ui.os')) {
            self::OS_WINDOWS => self::OS_WINDOWS,
            self::OS_LINUX => self::OS_LINUX,
            default => self::OS_OTHER,
        };
    }

    private function modeForOs(string $os): string
    {
        return match ($os) {
            self::OS_WINDOWS => 'windows_task',
            self::OS_LINUX => 'supervisor',
            default => 'none',
        };
    }

    private function environmentLabel(string $environment): string
    {
        return match ($environment) {
            'production' => __('app.queue_worker_environment_production'),
            default => __('app.queue_worker_environment_local'),
        };
    }

    private function modeLabel(string $mode): string
    {
        return match ($mode) {
            'supervisor' => __('app.queue_worker_mode_supervisor'),
            'cron' => __('app.queue_worker_mode_cron'),
            'none' => __('app.queue_worker_mode_none'),
            default => __('app.queue_worker_mode_windows_task'),
        };
    }
}
