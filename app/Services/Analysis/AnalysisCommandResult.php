<?php

namespace App\Services\Analysis;

/**
 * Plain result of running one bounded external command via
 * App\Services\Analysis\AnalysisCommandRunnerContract — deliberately dumb
 * (no behaviour), trivial to construct by hand in tests. Mirrors
 * App\Services\QueueWorkerCommandResult's shape, plus durationMs since
 * analysis runs persist per-contract timing.
 */
final class AnalysisCommandResult
{
    public function __construct(
        public readonly bool $ok,
        public readonly int $exitCode,
        public readonly string $output,
        public readonly string $errorOutput,
        public readonly bool $timedOut,
        public readonly bool $commandNotFound,
        public readonly int $durationMs,
    ) {
    }
}
