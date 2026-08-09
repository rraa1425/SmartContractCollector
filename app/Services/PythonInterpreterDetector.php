<?php

namespace App\Services;

use App\Support\DetectedPython;
use Symfony\Component\Process\ExecutableFinder;

/**
 * Auto-detects a usable Python interpreter when neither an explicit admin
 * setting nor a COLLECTOR_PYTHON environment override is present — this is
 * what lets the project move between Windows (local development) and
 * Ubuntu (production) without anyone editing a stored file path by hand.
 *
 * Nothing this class returns is ever written to the database — see
 * App\Services\CollectorService, which calls detect() fresh on every
 * request instead of caching the result anywhere persistent.
 */
class PythonInterpreterDetector
{
    /**
     * @param  list<string>  $unixCandidates  Fixed absolute paths checked (in
     *                                        order) before falling back to a
     *                                        PATH search — overridable so
     *                                        tests can exercise the fallback
     *                                        order without depending on
     *                                        real system paths like
     *                                        /usr/bin/python3 actually
     *                                        existing on the machine running
     *                                        the test suite.
     */
    public function __construct(
        private readonly ExecutableFinder $finder = new ExecutableFinder(),
        private readonly string $osFamily = PHP_OS_FAMILY,
        private readonly array $unixCandidates = ['/usr/bin/python3', '/usr/local/bin/python3'],
    ) {
    }

    public function detect(): ?DetectedPython
    {
        return $this->osFamily === 'Windows' ? $this->detectWindows() : $this->detectUnix();
    }

    private function detectWindows(): ?DetectedPython
    {
        $python = $this->finder->find('python');

        if ($python !== null) {
            return new DetectedPython($python);
        }

        // The "py" launcher (installed alongside the official python.org
        // Windows installer) runs whichever version is registered as the
        // machine default, which — on an old dual Python 2/3 install —
        // is not guaranteed to be 3. Passing -3 explicitly makes that
        // choice safe and deterministic instead of relying on machine
        // configuration.
        $launcher = $this->finder->find('py');

        if ($launcher !== null) {
            return new DetectedPython($launcher, ['-3']);
        }

        return null;
    }

    private function detectUnix(): ?DetectedPython
    {
        // A project-local virtual environment (see
        // deploy/install-collector-dependencies.sh) always wins over the
        // system interpreter: it is the one guaranteed to actually have
        // collector/requirements.txt installed.
        $venvPython = storage_path('app/collector-venv/bin/python');

        if (is_file($venvPython)) {
            return new DetectedPython($venvPython);
        }

        foreach ($this->unixCandidates as $candidate) {
            if (is_file($candidate)) {
                return new DetectedPython($candidate);
            }
        }

        $python3 = $this->finder->find('python3');

        return $python3 !== null ? new DetectedPython($python3) : null;
    }
}
