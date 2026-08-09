<?php

namespace App\Services;

use Throwable;

/**
 * Detects whether a real `php.exe ... artisan queue:work` process
 * belonging to THIS project is currently running on Windows.
 *
 * On Windows, `schtasks /Query` reports a task's Status as "Ready"
 * (meaning the scheduler fired it) even while its child php.exe
 * process is still actively consuming the queue in the background.
 * Relying on the task's Status alone produced a false "stopped" —
 * this detector closes that gap by checking live, per-project
 * process presence first; the scheduler is only consulted as a
 * fallback (by the caller, App\Services\QueueWorkerUiStatusService)
 * when no matching process is found.
 *
 * Detection runs `Get-CimInstance Win32_Process -Filter "Name='php.exe'"`
 * through `powershell.exe` (resolved from PATH — never a hardcoded
 * install path), piped to `ConvertTo-Json` for a stable, structured
 * result instead of the legacy `wmic` text format (removed: `wmic` is
 * deprecated on modern Windows and produced unreliable/garbled output
 * in practice — the actual root cause of the "stopped"/"unknown"
 * flapping this class exists to fix). Read-only, never kills or spawns
 * anything. Each running php.exe's CommandLine is inspected for BOTH:
 *   1. The literal `artisan queue:work` token (case-insensitive),
 *      so unrelated php.exe processes (composer, phpunit, a web
 *      server, etc.) are never mistaken for the worker; AND
 *   2. A reference to THIS project's base_path() — so a Laravel
 *      worker belonging to a different project on the same machine
 *      is never mistaken for this one.
 *
 * Both criteria are matched on the same CommandLine string. The
 * command runs through QueueWorkerCommandRunnerContract (array
 * arguments, short timeout), so the same fake-runner seam used for
 * the schtasks/supervisorctl tests covers this detector too — no
 * test ever depends on a real process existing on the machine.
 *
 * This is a concrete class (not behind an interface) because it is a
 * small, single-purpose detector with no alternate production
 * implementation; tests that need to neutralise it simply bind a
 * stub instance in the container from QueueWorkerUiTest::fakeRunner()
 * (an anonymous subclass that overrides isWorkerRunningForProject()
 * and skips the parent constructor — see neverMatchingProcessDetector()
 * there). Deliberately not `final` for exactly that reason: a real
 * `implements` seam would mean introducing an interface with no other
 * production implementation, which is more machinery than this
 * single-purpose detector needs.
 */
class QueueWorkerProcessDetector
{
    /**
     * Single quotes only (never a bare `"`) so this survives Symfony
     * Process's own Windows argument escaping unchanged — the WQL
     * filter's inner quoting (`Name='php.exe'`) is expressed as a
     * doubled single quote, PowerShell's own escape for a literal `'`
     * inside a single-quoted string, so the whole script never
     * contains a `"` for the OS argument layer to mangle.
     */
    private const PS_STATUS_SCRIPT = 'Get-CimInstance Win32_Process -Filter '
        ."'Name=''php.exe''' "
        .'| Select-Object ProcessId,CommandLine | ConvertTo-Json -Compress';

    public function __construct(
        private readonly QueueWorkerCommandRunnerContract $commandRunner,
    ) {
    }

    /**
     * Returns true iff a live `php.exe ... artisan queue:work`
     * process whose CommandLine references this project's
     * base_path() is currently running.
     *
     * Returns false on any failure to enumerate processes (timeout,
     * powershell missing, malformed JSON) — the caller's fallback is
     * the existing schtasks/supervisorctl path, which is the safe
     * default when live-process detection can't confirm anything.
     */
    public function isWorkerRunningForProject(string $projectPath): bool
    {
        $normalizedProject = $this->normalizePath($projectPath);

        if ($normalizedProject === '') {
            return false;
        }

        try {
            $result = $this->commandRunner->run(
                ['powershell.exe', '-NoProfile', '-NonInteractive', '-Command', self::PS_STATUS_SCRIPT],
                $this->timeout(),
            );
        } catch (Throwable) {
            return false;
        }

        if ($result->timedOut || ! $result->ok) {
            return false;
        }

        foreach ($this->parseCommandLines($result->output) as $commandLine) {
            if ($this->commandLineIsOurWorker($commandLine, $normalizedProject)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Parses `ConvertTo-Json`'s output into a plain list of CommandLine
     * strings. PowerShell serialises a single matching process as one
     * JSON object (not wrapped in an array) and several as a JSON
     * array — both shapes are normalised here. No matching process at
     * all produces empty output, which decodes to an empty list rather
     * than an error.
     *
     * @return list<string>
     */
    private function parseCommandLines(string $output): array
    {
        $trimmed = trim($output);

        if ($trimmed === '') {
            return [];
        }

        $decoded = json_decode($trimmed, true);

        if (! is_array($decoded)) {
            // Malformed/unexpected output (e.g. a PowerShell warning
            // printed ahead of the JSON) — treated as "no processes
            // found", never as a crash; the caller falls back to
            // schtasks.
            return [];
        }

        $processes = array_is_list($decoded) ? $decoded : [$decoded];

        return array_values(array_filter(array_map(
            static fn (mixed $process): string => is_array($process) ? (string) ($process['CommandLine'] ?? '') : '',
            $processes
        )));
    }

    private function commandLineIsOurWorker(string $commandLine, string $normalizedProject): bool
    {
        $lower = strtolower($commandLine);

        $hasArtisanQueueWork = str_contains($lower, 'artisan')
            && str_contains($lower, 'queue:work');

        if (! $hasArtisanQueueWork) {
            return false;
        }

        $normalizedCommandLine = $this->normalizePath($commandLine);

        return $normalizedCommandLine !== ''
            && str_contains($normalizedCommandLine, $normalizedProject);
    }

    /**
     * Normalises a path for case- and slash-insensitive substring
     * matching: lowercase, backslashes turned to forward slashes,
     * duplicated slashes collapsed, surrounding whitespace trimmed.
     * Returns empty string for empty/null input.
     */
    private function normalizePath(string $path): string
    {
        $trimmed = trim($path);

        if ($trimmed === '') {
            return '';
        }

        $lower = strtolower($trimmed);
        $forward = str_replace('\\', '/', $lower);

        return preg_replace('#/{2,}#', '/', $forward) ?: $forward;
    }

    private function timeout(): float
    {
        return (float) config('queue_worker_ui.command_timeout_seconds', 3);
    }
}
