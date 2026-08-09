<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Contract extends Model
{
    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'dataset_id',
        'address',
        'contract_name',
        'category',
        'network',
        'compiler_version',
        'license',
        'source_hash',
        'bytecode_hash',
        'verification_status',
        'source_files',
        'bytecode_file',
        'abi_file',
        'creation_block',
        'creation_tx_hash',
        'creator_address',
        'collected_at_utc',
        'balance_wei',
        'transaction_count',
        'creation_date_utc',
        'optimization_used',
        'proxy_status',
        'implementation_address',
    ];

    /**
     * The attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'dataset_id' => 'integer',
            'source_files' => 'array',
            'creation_block' => 'integer',
            'collected_at_utc' => 'datetime',
            // balance_wei is intentionally NOT cast to integer/decimal: a
            // uint256 balance can be up to 78 digits, far past PHP's/
            // MySQL's/SQLite's native integer range, and any numeric cast
            // here would risk silently losing precision. It stays a plain
            // validated digit string end to end — see
            // App\Support\ContractMetadataFields.
            'transaction_count' => 'integer',
            'creation_date_utc' => 'datetime',
            // Eloquent's boolean cast preserves null as null (never
            // coerces a missing value to false) — see
            // App\Support\ContractMetadataFields, the only place that
            // decides what a raw record's optimization/proxy value means.
            'optimization_used' => 'boolean',
            'proxy_status' => 'boolean',
        ];
    }

    /**
     * The dataset (collection run) this contract belongs to.
     */
    public function dataset(): BelongsTo
    {
        return $this->belongsTo(Dataset::class);
    }
}
