<?php

namespace App\Services;

use RuntimeException;

/**
 * Writes/verifies the local run-worker.bat script that the Windows
 * Scheduled Task (see QueueWorkerUiStatusService::install()) is pointed
 * at — the only place in this feature that writes to disk. Every value
 * that ends up in the file comes from config/queue_worker_ui.php alone
 * (never the current HTTP request); project_path is independently
 * re-validated against the application's own base_path(), and php_binary
 * is resolved through App\Services\QueueWorkerPhpCliDetector rather than
 * PHP_BINARY directly — PHP_BINARY resolves to httpd.exe when Laravel is
 * served through Apache/Laragon, which cannot run `queue:work`.
 */
class QueueWorkerInstaller
{
    public function __construct(
        private readonly QueueWorkerPhpCliDetector $phpCliDetector = new QueueWorkerPhpCliDetector(),
    ) {
    }

    /**
     * Ensures storage/app/queue-worker/run-worker.bat exists and has
     * exactly the content it should have — the existing file's own
     * presence is never treated as proof of correctness. If a previous
     * (possibly broken — e.g. pointing at httpd.exe) copy exists, its
     * content is compared byte-for-byte against what should be there; a
     * mismatch (or no file at all) triggers a fresh write via
     * write-to-temp-then-rename, so a reader (or a scheduled task that
     * happens to fire mid-write) never sees a half-written file. A file
     * that already matches exactly is left untouched — no unnecessary
     * rewrite on every install() call.
     *
     * @return string The absolute path to the (now guaranteed-correct)
     *                 .bat file — used only internally as the `/TR`
     *                 argument for `schtasks /Create`, never returned to
     *                 the browser.
     *
     * @throws QueueWorkerPhpCliNotFoundException when no real PHP CLI
     *         executable could be found at all.
     * @throws RuntimeException on any other misconfiguration or I/O
     *         failure.
     */
    public function ensureValidRunWorkerBat(): string
    {
        $projectPath = $this->projectPath();
        $workerCommand = $this->workerCommand();

        $directory = storage_path('app/queue-worker');

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            throw new RuntimeException('Could not create the queue-worker storage directory.');
        }

        // No request data, no secrets — just the three config-sourced
        // values above, exactly the shape shown in the task spec.
        $expectedContent = "@echo off\r\n"
            ."cd /d \"{$projectPath}\"\r\n"
            .$this->batchCommandLine($workerCommand)."\r\n";

        $finalPath = $directory.DIRECTORY_SEPARATOR.'run-worker.bat';

        if (is_file($finalPath) && @file_get_contents($finalPath) === $expectedContent) {
            // Already correct (e.g. a previous install already wrote this
            // exact content) — nothing to regenerate.
            return $finalPath;
        }

        $tempPath = $directory.DIRECTORY_SEPARATOR.'.run-worker-'.bin2hex(random_bytes(4)).'.tmp';

        if (@file_put_contents($tempPath, $expectedContent, LOCK_EX) === false) {
            throw new RuntimeException('Could not write the run-worker.bat script.');
        }

        // Atomic on the same filesystem — a concurrent reader (or the
        // Scheduled Task itself firing at the wrong instant) always sees
        // either the previous complete file or the new complete file,
        // never a partial write. This is what actually replaces a
        // previous broken copy (e.g. one pointing at httpd.exe).
        if (! @rename($tempPath, $finalPath)) {
            @unlink($tempPath);

            throw new RuntimeException('Could not finalize the run-worker.bat script.');
        }

        return $finalPath;
    }

    /**
     * Returns the exact command used by both direct detached starts and
     * run-worker.bat. The artisan path is absolute so a Windows process can
     * always be attributed to this application from its CommandLine.
     *
     * @return list<string>
     */
    public function workerCommand(): array
    {
        $projectPath = $this->projectPath();
        $arguments = $this->validatedQueueArguments();

        array_shift($arguments);

        return [
            $this->validatedPhpBinary(),
            $projectPath.DIRECTORY_SEPARATOR.'artisan',
            ...$arguments,
        ];
    }

    public function projectPath(): string
    {
        return $this->validatedProjectPath();
    }

    /**
     * project_path is config/env-driven (defaults to base_path()) but is
     * always re-checked against the application's own real base_path()
     * before use — an env override that does not resolve to the exact
     * same real directory is treated as a misconfiguration rather than
     * trusted blindly.
     */
    private function validatedProjectPath(): string
    {
        $configured = (string) config('queue_worker_ui.project_path', base_path());

        $real = realpath($configured);
        $expected = realpath(base_path());

        if ($real === false || $expected === false || $real !== $expected) {
            throw new RuntimeException('The configured Queue Worker project_path does not match the running application.');
        }

        return $real;
    }

    /**
     * Never PHP_BINARY directly — see App\Services\QueueWorkerPhpCliDetector
     * for the full config -> Laragon convention -> PATH search order, and
     * why PHP_BINARY itself is untrustworthy here (it resolves to
     * httpd.exe when Laravel runs under Apache/Laragon).
     */
    private function validatedPhpBinary(): string
    {
        $binary = $this->phpCliDetector->detect();

        if ($binary === null) {
            throw new QueueWorkerPhpCliNotFoundException(
                'Could not find a valid PHP CLI executable for the Queue Worker.'
            );
        }

        return $binary;
    }

    /** @return list<string> */
    private function validatedQueueArguments(): array
    {
        $command = trim((string) config(
            'queue_worker_ui.queue_command',
            'artisan queue:work database --sleep=3 --tries=3 --timeout=3600'
        ));

        if ($command === '') {
            throw new RuntimeException('The configured Queue Worker queue_command is empty.');
        }

        $arguments = array_values(array_filter(
            str_getcsv($command, ' ', '"', '\\'),
            static fn (?string $argument): bool => $argument !== null && $argument !== ''
        ));

        if (
            count($arguments) < 2
            || strtolower(str_replace('\\', '/', $arguments[0])) !== 'artisan'
            || strtolower($arguments[1]) !== 'queue:work'
        ) {
            throw new RuntimeException('The configured Queue Worker command must start with artisan queue:work.');
        }

        return $arguments;
    }

    /** @param list<string> $arguments */
    private function batchCommandLine(array $arguments): string
    {
        return implode(' ', array_map(
            static fn (string $argument): string => '"'.str_replace('"', '""', $argument).'"',
            $arguments
        ));
    }
}
