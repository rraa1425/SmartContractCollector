<?php

namespace App\Services\Analysis;

use App\Models\AnalysisTool;
use Illuminate\Support\Collection;
use RuntimeException;

/**
 * The single place that knows about analysis tools: the known catalogue
 * (seeded, disabled by default), safe command building, version/
 * availability detection, and driver selection. No Controller or Job
 * builds a tool command directly — everything goes through here, so tool
 * definitions are never scattered.
 *
 * Availability is always detected live (via version_command / a docker
 * image inspect), never assumed — a tool missing from this machine is a
 * normal, expected state (status "missing"), not a platform failure.
 */
class AnalysisToolRegistry
{
    public function __construct(private readonly AnalysisCommandRunnerContract $runner)
    {
    }

    /**
     * The known tool catalogue this project ships definitions for.
     * Disabled by default until an admin sets a real executable_path/
     * docker_image and enables it explicitly — this list never assumes any
     * of them are actually installed.
     *
     * @return list<array<string, mixed>>
     */
    public static function knownTools(): array
    {
        return [
            [
                'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
                'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
                'version_command' => '--version', 'default_timeout_seconds' => 120,
            ],
            [
                'key' => 'smartcheck', 'name' => 'SmartCheck', 'group_key' => AnalysisTool::GROUP_A,
                'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
                'version_command' => '--version', 'default_timeout_seconds' => 120,
            ],
            [
                'key' => 'solhint', 'name' => 'Solhint', 'group_key' => AnalysisTool::GROUP_A,
                'tool_type' => AnalysisTool::TYPE_LINTER, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
                'version_command' => '--version', 'default_timeout_seconds' => 60,
            ],
            [
                'key' => 'mythril', 'name' => 'Mythril', 'group_key' => AnalysisTool::GROUP_B,
                'tool_type' => AnalysisTool::TYPE_SYMBOLIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
                'version_command' => 'version', 'default_timeout_seconds' => 300,
            ],
            [
                'key' => 'securify', 'name' => 'Securify 2.0', 'group_key' => AnalysisTool::GROUP_B,
                'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_DOCKER,
                'version_command' => null, 'default_timeout_seconds' => 300,
            ],
            [
                'key' => 'confuzzius', 'name' => 'ConFuzzius', 'group_key' => AnalysisTool::GROUP_B,
                'tool_type' => AnalysisTool::TYPE_FUZZER, 'execution_driver' => AnalysisTool::DRIVER_DOCKER,
                'version_command' => null, 'default_timeout_seconds' => 600,
            ],
        ];
    }

    /**
     * Idempotent: inserts any known tool not already present by `key`.
     * Never touches an existing row's config/executable_path/is_enabled —
     * an admin's configuration is never silently overwritten by re-seeding.
     */
    public function ensureSeeded(): void
    {
        foreach (self::knownTools() as $definition) {
            AnalysisTool::query()->firstOrCreate(
                ['key' => $definition['key']],
                array_merge($definition, ['is_enabled' => false])
            );
        }
    }

    /**
     * @return Collection<int, AnalysisTool>
     */
    public function enabled(): Collection
    {
        return AnalysisTool::query()->where('is_enabled', true)->orderBy('name')->get();
    }

    /**
     * @return Collection<int, AnalysisTool>
     */
    public function enabledInGroup(string $groupKey): Collection
    {
        return AnalysisTool::query()
            ->where('group_key', $groupKey)
            ->where('is_enabled', true)
            ->orderBy('name')
            ->get();
    }

    /**
     * The array-only invocation prefix for this tool (before any
     * contract-specific arguments are appended by the caller — see Phase 2
     * batch 3's AnalyzeContractWithToolJob). Never a shell string.
     *
     * @return list<string>
     */
    public function baseCommand(AnalysisTool $tool): array
    {
        if ($tool->execution_driver === AnalysisTool::DRIVER_DOCKER) {
            if ($tool->docker_image === null) {
                throw new RuntimeException("Analysis tool [{$tool->key}] uses the docker driver but has no docker_image configured.");
            }

            return ['docker', 'run', '--rm', $tool->docker_image];
        }

        if ($tool->executable_path === null) {
            throw new RuntimeException("Analysis tool [{$tool->key}] has no executable_path configured.");
        }

        return [$tool->executable_path];
    }

    /**
     * Runs only the tool's version-check command (docker: `docker image
     * inspect`; local process: `<executable> <version_command>`) — never
     * analyzes a contract. Never throws; a missing/misconfigured tool is a
     * normal result, not an exception. Persists the outcome onto the tool
     * row (last_checked_status/last_checked_version/last_checked_at) so
     * the admin UI reflects the last real check, not a live-only value.
     *
     * @return array{status: string, version: ?string}
     */
    public function checkAvailability(AnalysisTool $tool): array
    {
        $result = $tool->execution_driver === AnalysisTool::DRIVER_DOCKER
            ? $this->checkDockerAvailability($tool)
            : $this->checkLocalProcessAvailability($tool);

        $tool->update([
            'last_checked_status' => $result['status'],
            'last_checked_version' => $result['version'],
            'last_checked_at' => now(),
        ]);

        return $result;
    }

    /**
     * @return array{status: string, version: ?string}
     */
    private function checkDockerAvailability(AnalysisTool $tool): array
    {
        if ($tool->docker_image === null) {
            return ['status' => AnalysisTool::STATUS_MISCONFIGURED, 'version' => null];
        }

        $result = $this->runner->run(['docker', 'image', 'inspect', $tool->docker_image], base_path(), [], 10.0);

        if ($result->commandNotFound) {
            // docker itself is not installed/on PATH — a platform gap, not
            // something this tool can fix.
            return ['status' => AnalysisTool::STATUS_UNSUPPORTED, 'version' => null];
        }

        return ['status' => $result->ok ? AnalysisTool::STATUS_AVAILABLE : AnalysisTool::STATUS_MISSING, 'version' => null];
    }

    /**
     * @return array{status: string, version: ?string}
     */
    private function checkLocalProcessAvailability(AnalysisTool $tool): array
    {
        if ($tool->executable_path === null) {
            return ['status' => AnalysisTool::STATUS_MISCONFIGURED, 'version' => null];
        }

        if ($tool->version_command === null) {
            // No documented way to check this tool's version — a plain
            // on-disk existence check is the most this registry will ever
            // assert without actually running the tool.
            $status = is_file($tool->executable_path) ? AnalysisTool::STATUS_AVAILABLE : AnalysisTool::STATUS_UNKNOWN;

            return ['status' => $status, 'version' => null];
        }

        $result = $this->runner->run([$tool->executable_path, $tool->version_command], base_path(), [], 10.0);

        if ($result->commandNotFound) {
            return ['status' => AnalysisTool::STATUS_MISSING, 'version' => null];
        }

        if (! $result->ok) {
            return ['status' => AnalysisTool::STATUS_MISCONFIGURED, 'version' => null];
        }

        return ['status' => AnalysisTool::STATUS_AVAILABLE, 'version' => $this->firstNonEmptyLine($result->output)];
    }

    /**
     * Whether $tool declares support for $compilerVersion, per its own
     * `config.supported_solc_min`/`supported_solc_max` (set by an admin —
     * see the "الإدارة → أدوات التحليل" page). A tool with no configured
     * range is treated as supporting every version (never blocks by
     * default); a contract with no parseable compiler_version is likewise
     * never blocked — an unknown version is never treated as
     * "incompatible", only a version genuinely outside a *configured*
     * range is. This never rewrites the contract's source or the
     * compiler_version itself — see App\Jobs\Analysis\
     * AnalyzeContractWithToolJob, the only caller.
     */
    public function isCompilerSupported(AnalysisTool $tool, ?string $compilerVersion): bool
    {
        $config = $tool->config ?? [];
        $min = $config['supported_solc_min'] ?? null;
        $max = $config['supported_solc_max'] ?? null;

        if ($min === null && $max === null) {
            return true;
        }

        $version = $this->normalizedSemver($compilerVersion);

        if ($version === null) {
            return true;
        }

        if ($min !== null && $this->normalizedSemver($min) !== null && version_compare($version, $this->normalizedSemver($min), '<')) {
            return false;
        }

        if ($max !== null && $this->normalizedSemver($max) !== null && version_compare($version, $this->normalizedSemver($max), '>')) {
            return false;
        }

        return true;
    }

    /**
     * Extracts a bare "major.minor.patch" from a raw compiler_version
     * string (which may look like "v0.8.20+commit.a1b79de6") — returns
     * null when no such pattern is present, rather than guessing.
     */
    private function normalizedSemver(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }

        return preg_match('/(\d+\.\d+\.\d+)/', $raw, $matches) === 1 ? $matches[1] : null;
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
