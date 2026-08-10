<?php

namespace App\Services\Analysis;

/**
 * The result of one App\Services\Analysis\AnalysisToolInstaller::install()
 * attempt. $success is only ever true after a real post-install version
 * check has actually succeeded — never on pip-install success alone (see
 * AnalysisToolInstaller::installViaPython()). $failureReason is always a
 * short, safe, pre-defined code (never raw process output or a stack
 * trace) — the admin UI maps it to translated text via lang keys.
 * $manualCommand, when present, is a ready-to-copy string shown to the
 * admin — it is only ever displayed, never executed by this application.
 */
readonly class AnalysisToolInstallOutcome
{
    public function __construct(
        public bool $success,
        public ?string $version = null,
        public ?string $executablePath = null,
        public ?string $failureReason = null,
        public ?string $manualCommand = null,
    ) {
    }

    public static function success(?string $version, string $executablePath): self
    {
        return new self(true, $version, $executablePath);
    }

    public static function failure(string $failureReason, ?string $manualCommand = null): self
    {
        return new self(false, null, null, $failureReason, $manualCommand);
    }
}
