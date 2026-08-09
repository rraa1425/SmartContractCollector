<?php

namespace App\Support;

/**
 * The result of PythonInterpreterDetector::detect(): an absolute,
 * already-verified-to-exist interpreter path, plus any fixed arguments that
 * must always precede the script path when invoking it (e.g. ["-3"] for
 * the Windows "py" launcher, so it can never silently fall back to
 * Python 2 on a machine with both registered). Never persisted anywhere —
 * computed fresh on every request so the project stays portable between
 * machines without a stale path lingering in the database.
 */
final class DetectedPython
{
    /**
     * @param  list<string>  $args
     */
    public function __construct(
        public readonly string $path,
        public readonly array $args = [],
    ) {
    }
}
