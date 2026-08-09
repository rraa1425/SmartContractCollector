<?php

namespace App\Services;

use Symfony\Component\Process\ExecutableFinder;

/**
 * Finds a genuine PHP CLI executable for the Windows Queue Worker
 * install-and-start feature (App\Services\QueueWorkerInstaller) — never
 * PHP_BINARY directly, since when Laravel is served through Apache/Laragon,
 * PHP_BINARY resolves to httpd.exe (Apache's own bundled PHP module), not a
 * standalone php.exe that can be handed to `queue:work` on the command
 * line. Writing httpd.exe into run-worker.bat produced a Scheduled Task
 * that could never actually run the queue worker.
 *
 * Detection order (first genuinely valid match wins):
 *   1. The configured override (config('queue_worker_ui.php_binary'), i.e.
 *      QUEUE_WORKER_PHP_BINARY) — but only if it is a real file whose name
 *      is exactly php.exe / php-cgi.exe / php, never httpd.exe, nginx.exe,
 *      apache.exe, or anything else.
 *   2. The Laragon convention: C:\laragon\bin\php\php-*\php.exe — every
 *      installed version is checked, the highest version-sorted one wins
 *      (a fresh Laragon install commonly keeps several side by side).
 *      The glob pattern itself is overridable via
 *      config('queue_worker_ui.laragon_php_glob') (QUEUE_WORKER_LARAGON
 *      _PHP_GLOB), defaulting when blank to the standard Laragon path
 *      above; a non-empty pattern passed explicitly to the constructor
 *      (as tests do) always wins and never reads config.
 *   3. A PATH search ("where php" on Windows / "which php" elsewhere, via
 *      Symfony's ExecutableFinder), again only if it resolves to a
 *      genuinely valid CLI binary.
 *   4. null — QueueWorkerInstaller turns this into a safe rejection
 *      ("تعذر العثور على PHP CLI المطلوب لتشغيل Queue Worker."), never a
 *      guess.
 *
 * The finder, OS family, and Laragon glob pattern are all
 * constructor-injectable (mirroring App\Services\PythonInterpreterDetector)
 * specifically so tests can exercise every branch deterministically,
 * without depending on a real Laragon install or a real "php" on PATH on
 * whichever machine happens to run the test suite. When no Laragon
 * pattern is passed (the production path), the constructor consults
 * config('queue_worker_ui.laragon_php_glob') and falls back to the
 * standard Laragon convention if that is blank — the pattern itself
 * never leaks from env directly into the service (config is the only
 * intermediary, per the project's "no env() in services" rule). The
 * laragonPhpGlobPattern property is the only constructor parameter
 * without `readonly`: its effective value depends on whether an explicit
 * pattern was passed (tests) or config must be consulted (production),
 * a decision that happens inside the constructor body.
 */
class QueueWorkerPhpCliDetector
{
    /**
     * The default Laragon PHP glob pattern, used both as the
     * constructor's fallback (config value absent/invalid) and as the
     * documented default in config/queue_worker_ui.php. Kept as a class
     * constant so the service and its tests share a single source of
     * truth instead of duplicating the literal string.
     */
    public const DEFAULT_LARAGON_PHP_GLOB = 'C:\\laragon\\bin\\php\\php-*\\php.exe';

    public function __construct(
        private readonly ExecutableFinder $finder = new ExecutableFinder(),
        private readonly string $osFamily = PHP_OS_FAMILY,
        private string $laragonPhpGlobPattern = '',
    ) {
        // An empty/whitespace-only pattern (e.g. a misconfigured
        // QUEUE_WORKER_LARAGON_PHP_GLOB, or no pattern passed at all on
        // the production path) resolves here from config before any
        // detection runs — never hardcoded, never empty (an empty glob
        // would silently match every file on the machine). When the
        // constructor was given an explicit non-blank pattern (tests
        // inject storage_path('app/...php-*/php.exe')), that value wins
        // as before and config() is never consulted.
        if (trim($this->laragonPhpGlobPattern) === '') {
            $configGlob = trim((string) config('queue_worker_ui.laragon_php_glob', ''));
            $this->laragonPhpGlobPattern = $configGlob !== ''
                ? $configGlob
                : self::DEFAULT_LARAGON_PHP_GLOB;
        }
    }

    public function detect(): ?string
    {
        $configured = trim((string) config('queue_worker_ui.php_binary', ''));

        if ($configured !== '' && $this->isValidCli($configured)) {
            return $configured;
        }

        $laragon = $this->detectLaragon();

        if ($laragon !== null) {
            return $laragon;
        }

        $onPath = $this->finder->find('php');

        if ($onPath !== null && $this->isValidCli($onPath)) {
            return $onPath;
        }

        return null;
    }

    private function detectLaragon(): ?string
    {
        $matches = glob($this->laragonPhpGlobPattern) ?: [];

        $candidates = array_values(array_filter(
            $matches,
            fn (string $path): bool => $this->isValidCli($path)
        ));

        if ($candidates === []) {
            return null;
        }

        // Newest installed version wins — version_compare on the directory
        // name (e.g. "php-8.3.30-...") rather than a plain string sort, so
        // "php-8.10.0" (hypothetically) would not lose to "php-8.9.0"
        // purely lexicographically.
        usort($candidates, fn (string $a, string $b): int => version_compare(
            $this->extractVersion($b),
            $this->extractVersion($a)
        ));

        return $candidates[0];
    }

    private function extractVersion(string $path): string
    {
        return preg_match('/php-([0-9]+(?:\.[0-9]+)*)/i', $path, $matches) === 1
            ? $matches[1]
            : '0';
    }

    /**
     * A "valid PHP CLI" here means: the file genuinely exists on disk, and
     * its basename is exactly php.exe / php-cgi.exe / php (case-
     * insensitively) — never httpd.exe, nginx.exe, apache.exe, or any other
     * executable a misconfigured or web-server-relative PHP_BINARY-style
     * value might point at.
     */
    private function isValidCli(string $path): bool
    {
        if (! is_file($path)) {
            return false;
        }

        return in_array(strtolower(basename($path)), ['php.exe', 'php-cgi.exe', 'php'], true);
    }
}
