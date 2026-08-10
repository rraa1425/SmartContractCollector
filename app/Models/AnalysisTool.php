<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One security-analysis tool definition — see App\Services\Analysis\
 * AnalysisToolRegistry, the single place that actually knows how to build
 * a safe command for one of these. This model is just the persisted
 * record; no command-building logic lives here.
 */
class AnalysisTool extends Model
{
    public const GROUP_A = 'group_a';

    public const GROUP_B = 'group_b';

    /**
     * @var list<string>
     */
    public const GROUPS = [self::GROUP_A, self::GROUP_B];

    public const TYPE_STATIC = 'static';

    public const TYPE_SYMBOLIC = 'symbolic';

    public const TYPE_DYNAMIC = 'dynamic';

    public const TYPE_LINTER = 'linter';

    public const TYPE_FUZZER = 'fuzzer';

    /**
     * @var list<string>
     */
    public const TYPES = [self::TYPE_STATIC, self::TYPE_SYMBOLIC, self::TYPE_DYNAMIC, self::TYPE_LINTER, self::TYPE_FUZZER];

    public const DRIVER_LOCAL_PROCESS = 'local_process';

    public const DRIVER_DOCKER = 'docker';

    /**
     * @var list<string>
     */
    public const DRIVERS = [self::DRIVER_LOCAL_PROCESS, self::DRIVER_DOCKER];

    public const STATUS_AVAILABLE = 'available';

    public const STATUS_MISSING = 'missing';

    public const STATUS_MISCONFIGURED = 'misconfigured';

    public const STATUS_UNSUPPORTED = 'unsupported';

    public const STATUS_UNKNOWN = 'unknown';

    // D2 — one-click install (Slither only for now; see App\Services\
    // Analysis\AnalysisToolInstaller). Stored under config['install'], not
    // a new column/migration — see recordInstallState() below.
    public const INSTALL_STATUS_PENDING = 'pending';

    public const INSTALL_STATUS_INSTALLING = 'installing';

    public const INSTALL_STATUS_VERIFYING = 'verifying';

    public const INSTALL_STATUS_INSTALLED = 'installed';

    public const INSTALL_STATUS_FAILED = 'failed';

    /**
     * @var list<string>
     */
    public const INSTALL_STATUSES = [
        self::INSTALL_STATUS_PENDING,
        self::INSTALL_STATUS_INSTALLING,
        self::INSTALL_STATUS_VERIFYING,
        self::INSTALL_STATUS_INSTALLED,
        self::INSTALL_STATUS_FAILED,
    ];

    /**
     * @var list<string>
     */
    public const INSTALL_ACTIVE_STATUSES = [
        self::INSTALL_STATUS_PENDING,
        self::INSTALL_STATUS_INSTALLING,
        self::INSTALL_STATUS_VERIFYING,
    ];

    /**
     * The complete, fixed allow-list of safe failure_reason codes the D2
     * lifecycle ever writes into config['install']. This is the single
     * source of truth the UI uses to decide whether a stored
     * failure_reason may be translated and shown, or must fall back to
     * the generic message — see resources/views/admin/analysis-tools/
     * index.blade.php. A value stored here always comes from trusted code
     * (App\Services\Analysis\AnalysisToolInstaller, App\Jobs\Analysis\
     * InstallAnalysisToolJob, App\Services\Analysis\
     * AnalysisToolInstallStateRecovery) — never from a request, and never
     * arbitrary free text (e.g. a value set by hand directly in the
     * database) is trusted for display, by design.
     *
     * @var list<string>
     */
    public const INSTALL_FAILURE_REASONS = [
        'python_not_found',
        'pip_not_found',
        'pip_install_failed',
        'executable_discovery_failed',
        'verification_failed',
        'unsupported_tool',
        'job_failed',
        'stale_no_active_job',
    ];

    protected $fillable = [
        'key',
        'name',
        'group_key',
        'tool_type',
        'execution_driver',
        'executable_path',
        'docker_image',
        'version_command',
        'default_timeout_seconds',
        'is_enabled',
        'config',
        'last_checked_status',
        'last_checked_version',
        'last_checked_at',
    ];

    protected function casts(): array
    {
        return [
            'default_timeout_seconds' => 'integer',
            'is_enabled' => 'boolean',
            'config' => 'array',
            'last_checked_at' => 'datetime',
        ];
    }

    public function runs(): HasMany
    {
        return $this->hasMany(AnalysisRun::class);
    }

    /**
     * D2's install-progress state, read from config['install'] — a
     * deliberately separated sub-key of the existing config JSON column
     * (no new migration; see docs/PROGRESS_LOG.md's D2 entry). Returns
     * null when this tool has never had an install attempt. Never holds
     * anything App\Jobs\Analysis\InstallAnalysisToolJob / App\Services\
     * Analysis\AnalysisToolInstaller didn't put there — no stack traces,
     * no raw process output, no secrets.
     *
     * @return array{status?: string, started_at?: ?string, ended_at?: ?string, version?: ?string, executable_path?: ?string, failure_reason?: ?string, manual_command?: ?string}|null
     */
    public function installState(): ?array
    {
        return $this->config['install'] ?? null;
    }

    /**
     * Merges $state into config['install'] only — every other config key
     * (e.g. supported_solc_min/max) is left untouched. Callers pass an
     * explicit null for any field that should be cleared for a fresh
     * attempt (e.g. a previous failure_reason when a new install starts).
     *
     * @param  array<string, mixed>  $state
     */
    public function recordInstallState(array $state): void
    {
        $config = $this->config ?? [];
        $config['install'] = array_merge($config['install'] ?? [], $state);

        $this->update(['config' => $config]);
    }
}
