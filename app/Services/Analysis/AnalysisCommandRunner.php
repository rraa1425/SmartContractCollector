<?php

namespace App\Services\Analysis;

use Illuminate\Support\Facades\Log;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The only place in Phase 2 that actually spawns a process to run an
 * analysis tool — a thin Symfony Process wrapper, deliberately mirroring
 * App\Services\QueueWorkerCommandRunner's shape (array-only arguments,
 * explicit timeout, every failure mode caught and turned into a plain
 * result object instead of an exception reaching a controller/job).
 *
 * Not a literal reuse of QueueWorkerCommandRunner: that class's result type
 * has no working-directory/env/duration concept, and mixing Queue-Worker-
 * specific process semantics with tool-analysis semantics was explicitly
 * ruled out (see docs/PROGRESS_LOG.md's Phase 2 batch 1 entry). The safety
 * pattern is reused; the class is not.
 *
 * $env is passed through to Symfony Process's constructor as-is — Symfony
 * always additionally inherits the current PHP process's own environment
 * (needed for PATH-based executable resolution), so this can never achieve
 * perfect isolation. What this guarantees is narrower and sufficient: only
 * an explicit, small whitelist is ever intentionally added, and this class
 * never reads or forwards any of this application's own secrets (API keys,
 * DB credentials) into that whitelist.
 */
class AnalysisCommandRunner implements AnalysisCommandRunnerContract
{
    /**
     * Hard ceiling on captured stdout/stderr, so a runaway or extremely
     * verbose tool can never exhaust memory here. The full raw output on
     * disk (App\Support\AnalysisStoragePath) is written separately by the
     * caller and is not subject to this cap.
     */
    private const MAX_CAPTURED_OUTPUT_CHARS = 20 * 1024 * 1024;

    public function run(array $command, string $workingDirectory, array $env, float $timeoutSeconds): AnalysisCommandResult
    {
        $start = microtime(true);

        try {
            $process = new Process($command, $workingDirectory, $env);
            $process->setTimeout($timeoutSeconds);
            $process->run();

            $exitCode = $process->getExitCode();

            if (! $process->isSuccessful()) {
                // Temporary observability only — the process completed
                // (no Throwable), but isSuccessful() is false. No command,
                // executable path, environment array, secret, request
                // data, or stack trace is logged, only these bounded
                // values.
                Log::warning('AnalysisCommandRunner: process completed unsuccessfully', [
                    'exit_code' => $exitCode,
                    'php_sapi' => PHP_SAPI,
                    'sys_get_temp_dir' => sys_get_temp_dir(),
                    'env_TEMP' => getenv('TEMP'),
                    'env_TMP' => getenv('TMP'),
                    'env_diagnostics' => $this->environmentDiagnostics($env),
                    'stdout' => mb_substr($process->getOutput(), 0, 2000),
                    'stderr' => mb_substr($process->getErrorOutput(), 0, 2000),
                ]);
            }

            return new AnalysisCommandResult(
                ok: $process->isSuccessful(),
                exitCode: $exitCode ?? -1,
                output: $this->bounded($process->getOutput()),
                errorOutput: $this->bounded($process->getErrorOutput()),
                timedOut: false,
                commandNotFound: $exitCode === 127,
                durationMs: $this->elapsedMs($start),
            );
        } catch (ProcessTimedOutException) {
            return new AnalysisCommandResult(false, -1, '', '', true, false, $this->elapsedMs($start));
        } catch (Throwable $exception) {
            // Temporary observability only — diagnosing a web-UI-only
            // availability-check failure (works from tinker, fails only
            // through HTTP). No command, secret, environment array, stack
            // trace, or request data is logged, only these five bounded
            // values.
            Log::warning('AnalysisCommandRunner: process could not be started', [
                'exception_class' => $exception::class,
                'exception_message' => $exception->getMessage(),
                'php_sapi' => PHP_SAPI,
                'sys_get_temp_dir' => sys_get_temp_dir(),
                'env_TEMP' => getenv('TEMP'),
                'env_TMP' => getenv('TMP'),
                'env_diagnostics' => $this->environmentDiagnostics($env),
            ]);

            // The executable itself could not be found/started at all.
            return new AnalysisCommandResult(false, -1, '', '', false, true, $this->elapsedMs($start));
        }
    }

    private function bounded(string $text): string
    {
        return mb_strlen($text) > self::MAX_CAPTURED_OUTPUT_CHARS
            ? mb_substr($text, 0, self::MAX_CAPTURED_OUTPUT_CHARS).'...[truncated]'
            : $text;
    }

    private function elapsedMs(float $start): int
    {
        return (int) round((microtime(true) - $start) * 1000);
    }

    /**
     * Temporary, bounded diagnostics only — diagnosing the confirmed
     * Apache-only Slither failure (works from an interactive shell, fails
     * only through the web UI) without ever logging an actual directory
     * path, a secret, or the full environment array. For each of the five
     * user-profile-shaped variables the failure hinges on (HOME,
     * USERPROFILE, APPDATA, LOCALAPPDATA, PYTHONUSERBASE), this reports
     * only: whether the final child process would see it at all, where
     * that value would come from (an explicit override this runner itself
     * received — i.e. App\Services\Analysis\AnalysisProcessHomeResolver
     * — or simply inherited from this PHP process's own environment, or
     * entirely absent), and whether the directory it points at actually
     * exists and is readable. PYTHONNOUSERSITE is a boolean-style flag
     * (when truthy, it disables Python's user-site-packages lookup
     * entirely, on its own independently explaining a "module not found"
     * failure regardless of APPDATA) — only its presence/source and
     * truthiness are reported, never a directory check.
     *
     * "Source" mirrors Symfony Process's own merge order exactly (see
     * vendor/symfony/process/Process.php Process::start(): the explicit
     * $env this runner receives is merged in before Symfony's own
     * getDefaultEnv() fallback, and never overwritten by it), so
     * 'explicit_override' here reliably means the final child process
     * will use it too, regardless of whatever this PHP process's own
     * getenv() happens to return.
     *
     * @param  array<string, string>  $explicitEnv  The $env this runner
     *   itself received — i.e. AnalysisProcessHomeResolver's overrides.
     * @return array<string, array<string, bool|string>>
     */
    private function environmentDiagnostics(array $explicitEnv): array
    {
        $diagnostics = [];

        // PYTHONUSERBASE's explicit-source label is more specific than the
        // generic 'explicit_override' the other four use: when present in
        // $explicitEnv, it can only have gotten there via
        // App\Services\Analysis\AnalysisProcessHomeResolver::withPythonUserBase()
        // reading the saved "بيئة تشغيل أدوات التحليل" admin setting (see
        // App\Services\SystemSettingsService) — never auto-derived like
        // HOME/APPDATA/LOCALAPPDATA are.
        $pathVars = ['HOME', 'USERPROFILE', 'APPDATA', 'LOCALAPPDATA', 'PYTHONUSERBASE'];

        foreach ($pathVars as $name) {
            $explicitLabel = $name === 'PYTHONUSERBASE' ? 'admin_setting' : 'explicit_override';
            [$value, $source] = $this->diagnosticValue($explicitEnv, $name, $explicitLabel);

            $diagnostics[$name] = [
                'present' => $value !== null,
                'source' => $source,
                'dir_exists' => $value !== null && is_dir($value),
                'dir_readable' => $value !== null && is_dir($value) && is_readable($value),
            ];
        }

        [$flagValue, $flagSource] = $this->diagnosticValue($explicitEnv, 'PYTHONNOUSERSITE');

        $diagnostics['PYTHONNOUSERSITE'] = [
            'present' => $flagValue !== null,
            'source' => $flagSource,
            'truthy' => $flagValue !== null && ! in_array($flagValue, ['', '0'], true),
        ];

        return $diagnostics;
    }

    /**
     * @param  array<string, string>  $explicitEnv
     * @return array{0: ?string, 1: string}
     */
    private function diagnosticValue(array $explicitEnv, string $name, string $explicitSourceLabel = 'explicit_override'): array
    {
        if (array_key_exists($name, $explicitEnv) && $explicitEnv[$name] !== '') {
            return [$explicitEnv[$name], $explicitSourceLabel];
        }

        $inherited = getenv($name);

        if (is_string($inherited) && $inherited !== '') {
            return [$inherited, 'inherited_process'];
        }

        return [null, 'absent'];
    }
}
