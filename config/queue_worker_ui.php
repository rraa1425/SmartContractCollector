<?php

/**
 * Real Queue Worker status detection (see App\Services\
 * QueueWorkerUiStatusService / App\Services\QueueWorkerCommandRunner). The
 * status shown in the banner (shared layout), the /collect status card, and
 * the Dashboard system-status chip is computed by actually querying the
 * configured Windows Scheduled Task or Linux Supervisor program named
 * below — never a manually-set "pretend" value, and never derived from the
 * mere presence of rows in the `jobs` table (a queued job proves nothing
 * about whether a worker process is actually consuming it).
 *
 * The worker/task name below is deliberately NOT a project-specific
 * hardcoded string like "SmartContractCollector Laravel Queue Worker" — it is entirely
 * config/env-driven so it can be renamed per deployment without touching
 * any PHP code, and it is the ONLY source ever used to build the
 * read-only query command or the Windows start command; a request can
 * never influence which task/program name gets queried or started.
 */
return [

    /*
    |--------------------------------------------------------------------
    | Operating system
    |--------------------------------------------------------------------
    |
    | One of: windows, linux, other. Auto-detected from PHP_OS_FAMILY by
    | default (so a real deployment needs zero configuration), but
    | overridable via QUEUE_WORKER_UI_OS for a deployment that wants to
    | force a specific detection path. "other" (e.g. typical shared
    | hosting with no persistent process manager) always resolves to the
    | "unsupported" status — no command is ever run for it.
    */
    'os' => env('QUEUE_WORKER_UI_OS', match (PHP_OS_FAMILY) {
        'Windows' => 'windows',
        'Linux' => 'linux',
        default => 'other',
    }),

    /*
    |--------------------------------------------------------------------
    | Environment label (display only)
    |--------------------------------------------------------------------
    */
    'environment' => env('QUEUE_WORKER_UI_ENVIRONMENT', 'local'),

    /*
    |--------------------------------------------------------------------
    | Windows Scheduled Task name
    |--------------------------------------------------------------------
    |
    | The exact -TaskName queried via `schtasks /Query` (read-only) and,
    | only when the user explicitly presses "Start", run via
    | `schtasks /Run` — always passed as a single array argument to
    | Symfony Process, never interpolated into a shell string.
    */
    'windows_task_name' => env(
        'QUEUE_WORKER_WINDOWS_TASK_NAME',
        'Smart Contract Collector Queue Worker'
    ),

    /*
    |--------------------------------------------------------------------
    | Linux Supervisor program name
    |--------------------------------------------------------------------
    |
    | Queried read-only via `supervisorctl status <name>`. This project
    | never runs a Supervisor start/stop/restart command from PHP — the
    | Linux card only ever shows a copyable command for an active admin to
    | run themselves.
    */
    'linux_supervisor_name' => env(
        'QUEUE_WORKER_SUPERVISOR_NAME',
        'smart-contract-collector-worker'
    ),

    /*
    |--------------------------------------------------------------------
    | Windows install-and-start-only settings (App\Services\
    | QueueWorkerInstaller)
    |--------------------------------------------------------------------
    |
    | Used only when a Windows user presses "تثبيت وتشغيل Queue Worker"
    | (POST /queue-worker/install) — never read from the request, and
    | project_path is independently re-validated against the application's
    | real base_path() before being trusted (see QueueWorkerInstaller::
    | ensureValidRunWorkerBat()). Irrelevant on Linux/other, where this
    | project never installs anything from the web.
    |
    | IMPORTANT: php_binary deliberately does NOT default to PHP_BINARY.
    | When Laravel is served through Apache/Laragon, PHP_BINARY resolves
    | to httpd.exe (Apache's own bundled PHP module) — not a standalone
    | CLI binary that can run `queue:work` on the command line. This value
    | is only the first, optional candidate consulted by
    | App\Services\QueueWorkerPhpCliDetector, which validates it is a real
    | php.exe/php-cgi.exe before trusting it, then falls back to the
    | Laragon convention (C:\laragon\bin\php\php-*\php.exe) and finally a
    | PATH search — never a guess, never httpd.exe/nginx.exe/apache.exe.
    */
    'php_binary' => env('QUEUE_WORKER_PHP_BINARY'),

    /*
    |--------------------------------------------------------------------
    | Laragon PHP glob pattern
    |--------------------------------------------------------------------
    |
    | The glob pattern consulted by App\Services\QueueWorkerPhpCliDetector
    | as the second detection step (after the optional php_binary
    | override, before the PATH search). Defaults to the standard
    | Laragon convention C:\laragon\bin\php\php-*\php.exe — irrelevant on
    | Linux/other, where glob() simply returns no matches. Override via
    | QUEUE_WORKER_LARAGON_PHP_GLOB only when the Laragon PHP tree is
    | installed in a non-default location (the value is used verbatim as
    | a glob() pattern, so it must include the trailing glob wildcards).
    | A blank or whitespace-only value falls back to the default pattern,
    | never an empty/ever-matching glob.
    */
    'laragon_php_glob' => env(
        'QUEUE_WORKER_LARAGON_PHP_GLOB',
        'C:\\laragon\\bin\\php\\php-*\\php.exe'
    ),

    'project_path' => env('QUEUE_WORKER_PROJECT_PATH', base_path()),

    'queue_command' => env(
        'QUEUE_WORKER_COMMAND',
        'artisan queue:work database --sleep=3 --tries=3 --timeout=3600'
    ),

    /*
    |--------------------------------------------------------------------
    | Command timeout (seconds)
    |--------------------------------------------------------------------
    |
    | Kept short on purpose — a hung schtasks/supervisorctl call must
    | never hang a page load. A timeout is treated as "unknown", never as
    | "stopped" (silence is not evidence of a stopped worker).
    */
    'command_timeout_seconds' => (float) env('QUEUE_WORKER_UI_COMMAND_TIMEOUT', 3),

    /*
    |--------------------------------------------------------------------
    | Status cache TTL (seconds)
    |--------------------------------------------------------------------
    |
    | Short-lived on purpose: long enough that rendering several partials
    | on the same page (banner + card + Dashboard chip) never re-runs the
    | external command more than once, short enough that the status never
    | looks stale for long. Cleared immediately after a successful start
    | attempt (see QueueWorkerUiStatusService::start()).
    */
    'cache_ttl_seconds' => (int) env('QUEUE_WORKER_UI_CACHE_TTL', 8),

    /*
    |--------------------------------------------------------------------
    | Start confirmation wait (seconds)
    |--------------------------------------------------------------------
    |
    | App\Services\QueueWorkerUiStatusService::start() launches
    | run-worker.bat directly and detached (`cmd.exe /c start "" <bat>`,
    | never through the Windows Scheduled Task), then pauses for this
    | long before re-checking the live process
    | (App\Services\QueueWorkerProcessDetector) to CONFIRM the launch
    | actually took, rather than trusting the launcher command's own
    | exit code by itself. Short enough the HTTP request never feels
    | hung, long enough for a freshly-started php.exe to actually
    | register in a process enumeration. The test suite overrides this
    | to 0 so the whole suite never pays this wait in real time.
    */
    'start_confirmation_wait_seconds' => (float) env('QUEUE_WORKER_UI_START_CONFIRMATION_WAIT', 1.5),

];
