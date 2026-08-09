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
}
