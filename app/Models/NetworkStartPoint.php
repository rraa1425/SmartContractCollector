<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * One row per network: the block that network's very first real collection
 * run actually started scanning from. Written exactly once (see
 * App\Services\CollectorStartPointService) and never updated afterwards —
 * "restart" always reads this back instead of asking the chain for a fresh
 * latest block.
 */
class NetworkStartPoint extends Model
{
    protected $fillable = [
        'network',
        'initial_start_block',
    ];

    protected function casts(): array
    {
        return [
            'initial_start_block' => 'integer',
        ];
    }
}
