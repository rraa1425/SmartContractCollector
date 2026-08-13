<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use Closure;
use Illuminate\Support\Facades\Log;

/**
 * D2's real, automatic "one-click install" — Slither only for now (see
 * self::INSTALL_SPECS). This class never accepts a command, package name,
 * or executable from the request or the database: every value it uses to
 * build a command comes from self::INSTALL_SPECS, a fixed array literal in
 * this file. Adding a future tool/strategy means adding a new
 * self::INSTALL_SPECS entry (+ a new strategy method if the install
 * mechanism differs from "pip install --user") — never a growing
 * if/switch over tool keys.
 *
 * Every process invocation goes through App\Services\Analysis\
 * AnalysisCommandRunnerContract — the same array-arguments-only, no-shell
 * seam Phase 2's AnalysisToolRegistry already uses (see that class's
 * docblock) — so this class never spawns a process itself and is fully
 * fakeable in tests via tests/Support/FakeAnalysisCommandRunner.php.
 *
 * Never elevates privileges (no sudo/administrator), never modifies the
 * system PATH, and only ever installs into the current user's own Python
 * environment via `pip install --user` — never a system-wide location.
 */
class AnalysisToolInstaller implements AnalysisToolInstallerContract
{
    private const PROBE_TIMEOUT_SECONDS = 15.0;

    private const INSTALL_TIMEOUT_SECONDS = 300.0;

    /**
     * Fixed, one-line Python snippets that ask the *just-selected*
     * interpreter itself for its real per-user scripts directory via the
     * standard library (`sysconfig`), run through the same array-arguments
     * runner as every other probe here (`<python> -c '<code>'` — never a
     * shell string). Deliberately not `python -m site --user-base`: on a
     * per-user Windows install, `--user-base` reports the base directory
     * only (e.g. `...\AppData\Roaming\Python`), omitting the
     * Python-version-specific segment (e.g. `Python313`) that pip actually
     * installs `Scripts\` under — `sysconfig.get_path('scripts', ...)` is
     * the only interpreter-reported value that already includes it, so no
     * version segment is ever guessed or hardcoded here. The two fixed
     * `scheme` names (`nt_user` / `posix_user`) are Python's own standard
     * per-user install scheme identifiers, not machine-specific data.
     */
    private const SCRIPTS_DIR_PROBE_CODE_WINDOWS = "import sysconfig; print(sysconfig.get_path('scripts', scheme='nt_user'))";

    private const SCRIPTS_DIR_PROBE_CODE_POSIX = "import sysconfig; print(sysconfig.get_path('scripts', scheme='posix_user'))";

    /**
     * Fixed, trusted per-tool install definitions. The only place in this
     * class (or anywhere else) that names a pip package or an expected
     * executable — never sourced from the request or the analysis_tools
     * table.
     *
     * @var array<string, array{type: string, package: string, executable: string}>
     */
    private const INSTALL_SPECS = [
        'slither' => [
            'type' => 'python',
            'package' => 'slither-analyzer',
            'executable' => 'slither',
        ],
    ];

    /**
     * Maps an install spec's `type` to the strategy method that handles
     * it — a small dispatch table instead of a switch, so a second type
     * (e.g. a future Docker-based tool) is a new map entry + a new private
     * method, not a growing conditional.
     *
     * @var array<string, string>
     */
    private const STRATEGIES = [
        'python' => 'installViaPython',
    ];

    public function __construct(
        private readonly AnalysisCommandRunnerContract $runner,
        private readonly AnalysisProcessHomeResolver $homeResolver,
    ) {
    }

    public function supports(AnalysisTool $tool): bool
    {
        return isset(self::INSTALL_SPECS[$tool->key])
            && in_array(PHP_OS_FAMILY, ['Windows', 'Linux'], true);
    }

    public function install(AnalysisTool $tool, ?Closure $onStageChange = null): AnalysisToolInstallOutcome
    {
        $spec = self::INSTALL_SPECS[$tool->key] ?? null;

        if ($spec === null || ! $this->supports($tool)) {
            return AnalysisToolInstallOutcome::failure('unsupported_tool');
        }

        $strategyMethod = self::STRATEGIES[$spec['type']] ?? null;

        if ($strategyMethod === null) {
            return AnalysisToolInstallOutcome::failure('unsupported_tool');
        }

        return $this->{$strategyMethod}($tool, $spec, $onStageChange);
    }

    /**
     * @param  array{type: string, package: string, executable: string}  $spec
     */
    private function installViaPython(AnalysisTool $tool, array $spec, ?Closure $onStageChange): AnalysisToolInstallOutcome
    {
        $onStageChange?->__invoke(AnalysisTool::INSTALL_STATUS_INSTALLING);

        $detection = $this->detectPythonEnvironment($tool);

        if ($detection['command'] === null) {
            return AnalysisToolInstallOutcome::failure($detection['reason'], $this->manualCommandFor($spec));
        }

        $python = $detection['command'];

        $installResult = $this->runner->run(
            array_merge($python, ['-m', 'pip', 'install', '--user', $spec['package']]),
            base_path(),
            $this->homeResolver->environmentOverrides([]),
            self::INSTALL_TIMEOUT_SECONDS
        );

        if (! $installResult->ok) {
            Log::warning('Analysis tool install: pip install failed', [
                'tool_key' => $tool->key,
                'exit_code' => $installResult->exitCode,
            ]);

            return AnalysisToolInstallOutcome::failure('pip_install_failed', $this->manualCommandFor($spec, $python));
        }

        $onStageChange?->__invoke(AnalysisTool::INSTALL_STATUS_VERIFYING);

        $executablePath = $this->discoverExecutablePath($python, $spec['executable']);

        if ($executablePath === null) {
            Log::warning('Analysis tool install: executable discovery failed', ['tool_key' => $tool->key]);

            return AnalysisToolInstallOutcome::failure('executable_discovery_failed', $this->manualCommandFor($spec, $python));
        }

        // The task is not successful until this actually succeeds — pip
        // reporting success is never, by itself, treated as install
        // success.
        $verifyResult = $this->runner->run(
            [$executablePath, '--version'],
            base_path(),
            $this->homeResolver->environmentOverrides([], $executablePath),
            self::PROBE_TIMEOUT_SECONDS
        );

        if (! $verifyResult->ok) {
            Log::warning('Analysis tool install: post-install version check failed', [
                'tool_key' => $tool->key,
                'exit_code' => $verifyResult->exitCode,
            ]);

            return AnalysisToolInstallOutcome::failure('verification_failed', $this->manualCommandFor($spec, $python));
        }

        $version = $this->firstNonEmptyLine($verifyResult->output) ?? $this->firstNonEmptyLine($verifyResult->errorOutput);

        return AnalysisToolInstallOutcome::success($version, $executablePath);
    }

    /**
     * Tries each OS-appropriate Python candidate, in the fixed order the
     * project requires (Windows: py -3, python, python3; Linux: python3,
     * python). A candidate is only accepted once it: runs at all, reports
     * itself as Python 3, and has a working `-m pip --version`. Never
     * relies on a candidate name resolving alone. Rejection reasons are
     * logged per-candidate as a short safe code only — never raw
     * stdout/stderr.
     *
     * @return array{command: ?list<string>, reason: ?string}
     */
    private function detectPythonEnvironment(AnalysisTool $tool): array
    {
        $anyPythonRan = false;

        foreach ($this->candidatesForOs() as [$bin, $args]) {
            $versionResult = $this->runner->run(
                array_merge([$bin], $args, ['--version']),
                base_path(),
                $this->homeResolver->environmentOverrides([]),
                self::PROBE_TIMEOUT_SECONDS
            );

            if ($versionResult->commandNotFound || ! $versionResult->ok) {
                $this->logRejectedCandidate($tool, $bin, $args, 'not_found');

                continue;
            }

            $versionText = trim($versionResult->output.' '.$versionResult->errorOutput);

            if (! str_contains($versionText, 'Python 3')) {
                $this->logRejectedCandidate($tool, $bin, $args, 'wrong_version');

                continue;
            }

            $anyPythonRan = true;

            $pipResult = $this->runner->run(
                array_merge([$bin], $args, ['-m', 'pip', '--version']),
                base_path(),
                $this->homeResolver->environmentOverrides([]),
                self::PROBE_TIMEOUT_SECONDS
            );

            if ($pipResult->commandNotFound || ! $pipResult->ok) {
                $this->logRejectedCandidate($tool, $bin, $args, 'no_pip');

                continue;
            }

            return ['command' => array_merge([$bin], $args), 'reason' => null];
        }

        return ['command' => null, 'reason' => $anyPythonRan ? 'pip_not_found' : 'python_not_found'];
    }

    /**
     * @return list<array{0: string, 1: list<string>}>
     */
    private function candidatesForOs(): array
    {
        return PHP_OS_FAMILY === 'Windows'
            ? [['py', ['-3']], ['python', []], ['python3', []]]
            : [['python3', []], ['python', []]];
    }

    /**
     * Discovers the real, just-installed executable path deterministically
     * from the chosen Python environment itself, via `sysconfig` (see
     * self::SCRIPTS_DIR_PROBE_CODE_WINDOWS/POSIX) — never a guessed or
     * searched path, never one taken from a request, and never a path this
     * class assembles from a hardcoded version folder or username. Only the
     * fixed, configured executable name (self::INSTALL_SPECS) is appended
     * to whatever directory the interpreter itself reports.
     *
     * @param  list<string>  $python
     */
    private function discoverExecutablePath(array $python, string $executable): ?string
    {
        $probeCode = PHP_OS_FAMILY === 'Windows'
            ? self::SCRIPTS_DIR_PROBE_CODE_WINDOWS
            : self::SCRIPTS_DIR_PROBE_CODE_POSIX;

        $scriptsResult = $this->runner->run(
            array_merge($python, ['-c', $probeCode]),
            base_path(),
            $this->homeResolver->environmentOverrides([]),
            self::PROBE_TIMEOUT_SECONDS
        );

        if (! $scriptsResult->ok) {
            return null;
        }

        $scriptsDir = trim($scriptsResult->output);

        if ($scriptsDir === '') {
            return null;
        }

        return PHP_OS_FAMILY === 'Windows'
            ? $scriptsDir.'\\'.$executable.'.exe'
            : $scriptsDir.'/'.$executable;
    }

    /**
     * A ready-to-copy, OS-appropriate manual command shown to the admin on
     * failure — display only, this application never executes it itself.
     *
     * @param  array{type: string, package: string, executable: string}  $spec
     * @param  list<string>|null  $python
     */
    private function manualCommandFor(array $spec, ?array $python = null): string
    {
        $pythonLabel = $python !== null
            ? implode(' ', $python)
            : (PHP_OS_FAMILY === 'Windows' ? 'py -3' : 'python3');

        return $pythonLabel.' -m pip install --user '.$spec['package'];
    }

    private function logRejectedCandidate(AnalysisTool $tool, string $bin, array $args, string $reason): void
    {
        Log::info('Analysis tool install: python candidate rejected', [
            'tool_key' => $tool->key,
            'candidate' => trim($bin.' '.implode(' ', $args)),
            'reason' => $reason,
        ]);
    }

    private function firstNonEmptyLine(string $text): ?string
    {
        foreach (preg_split('/\R/', $text) as $line) {
            $trimmed = trim($line);

            if ($trimmed !== '') {
                return mb_substr($trimmed, 0, 200);
            }
        }

        return null;
    }
}
