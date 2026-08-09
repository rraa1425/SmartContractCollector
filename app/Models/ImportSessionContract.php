<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One candidate contract discovered while previewing an ImportSession's
 * ZIP — see the migration for the full lifecycle explanation.
 */
class ImportSessionContract extends Model
{
    public const STATUS_PENDING_NEXT_BATCH = 'pending_next_batch';

    public const STATUS_DUPLICATE_ADDRESS = 'duplicate_address';

    public const STATUS_DUPLICATE_SOURCE_HASH = 'duplicate_source_hash';

    public const STATUS_DUPLICATE_BYTECODE_HASH = 'duplicate_bytecode_hash';

    public const STATUS_INVALID_ADDRESS = 'invalid_address';

    public const STATUS_MISSING_SOLIDITY = 'missing_solidity';

    public const STATUS_INVALID_OR_MISSING_ABI = 'invalid_or_missing_abi';

    public const STATUS_INVALID_OR_MISSING_BYTECODE = 'invalid_or_missing_bytecode';

    public const STATUS_IMPORTED = 'imported';

    public const STATUS_FAILED_DURING_IMPORT = 'failed_during_import';

    /**
     * Statuses that count as "rejected or duplicate" for removed_contracts.json.
     *
     * @var list<string>
     */
    public const REMOVED_STATUSES = [
        self::STATUS_DUPLICATE_ADDRESS,
        self::STATUS_DUPLICATE_SOURCE_HASH,
        self::STATUS_DUPLICATE_BYTECODE_HASH,
        self::STATUS_INVALID_ADDRESS,
        self::STATUS_MISSING_SOLIDITY,
        self::STATUS_INVALID_OR_MISSING_ABI,
        self::STATUS_INVALID_OR_MISSING_BYTECODE,
    ];

    protected $fillable = [
        'import_session_id',
        'sequence_index',
        'address',
        'source_hash',
        'bytecode_hash',
        'status',
        'reason',
        'details',
        'imported_dataset_id',
        'imported_at',
    ];

    protected function casts(): array
    {
        return [
            'sequence_index' => 'integer',
            'imported_at' => 'datetime',
        ];
    }

    public function importSession(): BelongsTo
    {
        return $this->belongsTo(ImportSession::class);
    }

    public function importedDataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class, 'imported_dataset_id');
    }
}
