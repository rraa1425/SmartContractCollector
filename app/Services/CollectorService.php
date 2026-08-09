<?php

namespace App\Services;

use App\Support\DetectedPython;
use Illuminate\Contracts\Process\InvokedProcess;
use Illuminate\Contracts\Process\ProcessResult;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Process;
use RuntimeException;
use Throwable;

class CollectorService
{
    /**
     * Safe, generic message shown to the UI/logs when configuration is
     * incomplete — never includes which specific path or key is missing,
     * so it cannot leak information about server file layout.
     */
    public const MISSING_CONFIGURATION_MESSAGE = 'إعدادات Collector غير مكتملة. راجع لوحة الإدارة.';

    /**
     * Same Etherscan API V2 endpoint and chain id collect_etherscan.py
     * itself calls for EtherscanClient.latest_block() (module=proxy,
     * action=eth_blockNumber) — see collector/collect_etherscan.py. Kept
     * here only for the one server-side check that must happen before a
     * process is even started (validating a "custom" start block against
     * the real current chain tip); the collector script remains the only
     * thing that does the actual scanning/collecting.
     */
    private const ETHERSCAN_API_URL = 'https://api.etherscan.io/v2/api';

    private const ETHERSCAN_CHAIN_ID = '1';

    public function __construct(
        private readonly SystemSettingsService $settings,
        private readonly PythonInterpreterDetector $detector = new PythonInterpreterDetector(),
    ) {
    }

    /**
     * Absolute path to the Python interpreter. Resolution order:
     *   1. The admin-panel value (system_settings.collector_python), if set.
     *   2. COLLECTOR_PYTHON in .env, if set.
     *   3. Auto-detected at runtime (see PythonInterpreterDetector) — never
     *      persisted anywhere, so moving the project to a different
     *      machine (e.g. Windows dev → Ubuntu production) never requires
     *      editing a stored path by hand.
     */
    public function pythonExecutable(): string
    {
        return $this->explicitPythonPath() ?? $this->autoDetectedPython()?->path ?? '';
    }

    /**
     * Fixed arguments that must always precede the script path — empty for
     * a directly-invoked interpreter, or e.g. ["-3"] when auto-detection
     * fell back to the Windows "py" launcher (see PythonInterpreterDetector).
     * Never applies to an explicit admin-panel/env value: an operator who
     * configured a path explicitly is always invoking it directly.
     *
     * @return list<string>
     */
    public function pythonExtraArgs(): array
    {
        if ($this->explicitPythonPath() !== null) {
            return [];
        }

        return $this->autoDetectedPython()?->args ?? [];
    }

    /**
     * Absolute path to the collector script. Resolution order:
     *   1. The admin-panel value (system_settings.collector_path), if set.
     *   2. COLLECTOR_SCRIPT (or the legacy COLLECTOR_PATH alias) in .env,
     *      if set.
     *   3. base_path('collector/collect_etherscan.py') — the script always
     *      lives at a fixed location relative to the project itself, so
     *      this default needs no per-machine configuration at all.
     */
    public function scriptPath(): string
    {
        return $this->explicitScriptPath() ?? base_path('collector/collect_etherscan.py');
    }

    private function explicitPythonPath(): ?string
    {
        $configured = $this->settings->get('collector_python');

        if ($configured !== null && $configured !== '') {
            return $configured;
        }

        $env = (string) config('services.collector.python');

        return $env !== '' ? $env : null;
    }

    private function explicitScriptPath(): ?string
    {
        $configured = $this->settings->get('collector_path');

        if ($configured !== null && $configured !== '') {
            return $configured;
        }

        $env = (string) config('services.collector.path');

        return $env !== '' ? $env : null;
    }

    private function autoDetectedPython(): ?DetectedPython
    {
        return $this->detector->detect();
    }

    /**
     * Etherscan API key. Read order: SystemSettingsService (encrypted at
     * rest), then the legacy ETHERSCAN_API_KEY environment variable as a
     * fallback. Never returned to a view — only used internally to decide
     * isConfigured() and to build the child process environment.
     */
    public function apiKey(): ?string
    {
        $key = $this->settings->get('etherscan_api_key');

        if ($key !== null && $key !== '') {
            return $key;
        }

        $envKey = env('ETHERSCAN_API_KEY');

        return ($envKey !== null && $envKey !== '') ? (string) $envKey : null;
    }

    /**
     * Whether Python actually exists on disk, the collector script actually
     * exists on disk, and an Etherscan API key is available. This is a real
     * readiness check (unlike a simple "is a string configured" check) —
     * it is safe to call before dispatching a job.
     */
    public function isConfigured(): bool
    {
        return is_file($this->pythonExecutable())
            && is_file($this->scriptPath())
            && $this->apiKey() !== null;
    }

    public function missingConfigurationMessage(): string
    {
        return self::MISSING_CONFIGURATION_MESSAGE;
    }

    /**
     * The real current chain tip, fetched live from Etherscan — used only
     * to validate a "custom" block-scan starting point server-side (see
     * App\Services\CollectorStartPointService) before a run is dispatched.
     * Returns null (never throws) on any network error, timeout, malformed
     * response, or missing API key, so a transient Etherscan/network issue
     * always shows the caller a clear "could not verify" message instead of
     * a 500 or — worse — silently skipping the check.
     */
    public function latestBlockNumber(): ?int
    {
        $apiKey = $this->apiKey();

        if ($apiKey === null) {
            return null;
        }

        try {
            $response = Http::timeout(10)->get(self::ETHERSCAN_API_URL, [
                'chainid' => self::ETHERSCAN_CHAIN_ID,
                'apikey' => $apiKey,
                'module' => 'proxy',
                'action' => 'eth_blockNumber',
            ]);

            if (! $response->successful()) {
                return null;
            }

            $hex = $response->json('result');

            if (! is_string($hex) || $hex === '') {
                return null;
            }

            $value = hexdec($hex);

            return is_int($value) && $value > 0 ? $value : null;
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * Assemble the command-line argument list that WOULD run the collector
     * for the given dataset. This method only builds the command array —
     * it never runs a process, queues a job, or touches the filesystem.
     * The Etherscan API key is deliberately never included here: it is
     * passed to the child process via an environment variable only (see
     * processEnvironment()), so it can never appear in a logged command
     * string or in a process list.
     *
     * $startBlock (--start-block) is only ever meaningful — and only ever
     * sent — when $resume is false: a resumed run always continues from its
     * own state.json (see collect_etherscan.py's `current_block =
     * state.get("next_block") or args.start_block or client.latest_block()`),
     * so the two are mutually exclusive by construction here rather than by
     * convention at each call site.
     *
     * @return array<int, string>
     */
    public function buildCommand(int $targetCount, string $outputPath, bool $resume = false, ?int $startBlock = null): array
    {
        $command = [
            $this->pythonExecutable(),
            ...$this->pythonExtraArgs(),
            $this->scriptPath(),
            '--count',
            (string) $targetCount,
            '--output',
            $outputPath,
        ];

        if ($resume) {
            $command[] = '--resume';
        } elseif ($startBlock !== null) {
            $command[] = '--start-block';
            $command[] = (string) $startBlock;
        }

        return $command;
    }

    /**
     * Actually run the collector script and wait for it to finish.
     *
     * The command is always assembled internally by buildCommand() from
     * server-side configuration plus a validated integer count and a
     * server-generated output path. No part of the executed command is
     * ever taken verbatim from user-supplied input — the process is
     * spawned via Laravel's Process component with an array of arguments
     * (no shell interpretation), so there is nothing for a user-controlled
     * string to inject into.
     */
    public function run(int $targetCount, string $outputPath, bool $resume = false, int $timeout = 3600, ?int $startBlock = null): ProcessResult
    {
        $this->assertConfigured();
        $this->prepareOutputDirectory($outputPath);

        return Process::path(base_path())
            ->env($this->processEnvironment())
            ->timeout($timeout)
            ->run($this->buildCommand($targetCount, $outputPath, $resume, $startBlock));
    }

    /**
     * Start the collector script in the background and return immediately
     * (does not block). Used by RunCollectorJob so it can poll state.json
     * for live progress while the process is still running. Same safety
     * guarantees as run().
     */
    public function start(int $targetCount, string $outputPath, bool $resume = false, int $timeout = 3600, ?int $startBlock = null): InvokedProcess
    {
        $this->assertConfigured();
        $this->prepareOutputDirectory($outputPath);

        return Process::path(base_path())
            ->env($this->processEnvironment())
            ->timeout($timeout)
            ->start($this->buildCommand($targetCount, $outputPath, $resume, $startBlock));
    }

    private function assertConfigured(): void
    {
        if (! $this->isConfigured()) {
            throw new RuntimeException($this->missingConfigurationMessage());
        }
    }

    private function prepareOutputDirectory(string $outputPath): void
    {
        if (! is_dir($outputPath) && ! mkdir($outputPath, 0755, true) && ! is_dir($outputPath)) {
            throw new RuntimeException("Unable to create output directory: {$outputPath}");
        }
    }

    /**
     * The Etherscan API key is passed to the child process exclusively via
     * an environment variable — never as a command-line argument — so it
     * never appears in the process list or in any logged command string.
     * collect_etherscan.py already reads ETHERSCAN_API_KEY from its own
     * environment as a fallback to --api-key, so no change to the Python
     * script is required.
     *
     * @return array<string, string>
     */
    private function processEnvironment(): array
    {
        return [
            'ETHERSCAN_API_KEY' => (string) $this->apiKey(),
        ];
    }
}
