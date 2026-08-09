<?php

namespace App\Services;

use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\Process;
use Throwable;

/**
 * The only place in this project that actually spawns a process for the
 * Queue Worker UI feature — a thin wrapper around Symfony Process. Always
 * called with an array of arguments (never a shell string), always with an
 * explicit short timeout, and every failure mode (timeout, the executable
 * itself not existing, a non-zero exit code) is caught here and turned into
 * a plain App\Services\QueueWorkerCommandResult instead of ever throwing
 * out to a controller/view and turning into a 500.
 */
class QueueWorkerCommandRunner implements QueueWorkerCommandRunnerContract
{
    public function run(array $command, float $timeoutSeconds): QueueWorkerCommandResult
    {
        try {
            $process = new Process($command);
            $process->setTimeout($timeoutSeconds);
            $process->run();

            $exitCode = $process->getExitCode();

            return new QueueWorkerCommandResult(
                ok: $process->isSuccessful(),
                exitCode: $exitCode ?? -1,
                output: $process->getOutput(),
                errorOutput: $process->getErrorOutput(),
                timedOut: false,
                // 127 is the POSIX-shell convention for "command not
                // found" — Symfony Process reports it as a normal (failed)
                // exit code rather than throwing, on the platforms where
                // the shell itself resolves the executable.
                commandNotFound: $exitCode === 127,
            );
        } catch (ProcessTimedOutException) {
            return new QueueWorkerCommandResult(false, -1, '', '', true, false);
        } catch (Throwable) {
            // The executable itself could not be found/started at all
            // (e.g. "schtasks"/"supervisorctl" is not on PATH on this
            // machine) — Symfony throws in that case on some platforms
            // instead of returning a 127 exit code.
            return new QueueWorkerCommandResult(false, -1, '', '', false, true);
        }
    }
}
