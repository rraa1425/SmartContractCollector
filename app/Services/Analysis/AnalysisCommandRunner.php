<?php

namespace App\Services\Analysis;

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
        } catch (Throwable) {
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
}
