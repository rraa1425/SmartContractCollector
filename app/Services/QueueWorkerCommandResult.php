<?php

namespace App\Services;

/**
 * Plain result of running one read-only detection or start command via
 * App\Services\QueueWorkerCommandRunnerContract — deliberately dumb (no
 * behaviour), so it is trivial to construct by hand inside tests without
 * ever spawning a real process.
 */
final class QueueWorkerCommandResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
        public readonly bool $timedOut,
        public readonly bool $commandNotFound,
    ) {
    }
}
