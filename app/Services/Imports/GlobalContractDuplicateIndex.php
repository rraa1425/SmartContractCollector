<?php

namespace App\Services\Imports;

use Illuminate\Support\Facades\DB;

/**
 * Bulk-fetches every (address, source_hash, bytecode_hash) already present
 * in the `contracts` table — joined once with `datasets` for its display
 * info (id/name/batch number) — into three plain PHP hash maps, so
 * ImportSessionClassifier can look up "does this candidate already exist
 * anywhere in the system" with a single array lookup instead of a
 * per-contract database query.
 *
 * Built once per preview run (never once per candidate contract) — the
 * query count here is constant regardless of how many candidates a ZIP
 * contains, which is what keeps preview fast even with tens of thousands
 * of already-collected contracts in `contracts`. Rows are streamed via
 * chunk() rather than loaded with a single get() so memory stays bounded
 * as the `contracts` table grows.
 */
class GlobalContractDuplicateIndex
{
    private const CHUNK_SIZE = 2000;

    /**
     * @return array{
     *     by_address: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>,
     *     by_source_hash: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>,
     *     by_bytecode_hash: array<string, array{dataset_id:int,dataset_name:string,batch_number:?int}>,
     * }
     */
    public function build(): array
    {
        $byAddress = [];
        $bySourceHash = [];
        $byBytecodeHash = [];

        DB::table('contracts')
            ->join('datasets', 'datasets.id', '=', 'contracts.dataset_id')
            ->orderBy('contracts.id')
            ->select([
                'contracts.address',
                'contracts.source_hash',
                'contracts.bytecode_hash',
                'datasets.id as dataset_id',
                'datasets.name as dataset_name',
                'datasets.import_batch_number as batch_number',
            ])
            ->chunk(self::CHUNK_SIZE, function ($rows) use (&$byAddress, &$bySourceHash, &$byBytecodeHash) {
                foreach ($rows as $row) {
                    $info = [
                        'dataset_id' => (int) $row->dataset_id,
                        'dataset_name' => (string) $row->dataset_name,
                        'batch_number' => $row->batch_number !== null ? (int) $row->batch_number : null,
                    ];

                    $address = strtolower((string) $row->address);

                    // First dataset a given address/hash was ever seen in
                    // wins the displayed "source" — deterministic (join is
                    // ordered by contracts.id) and irrelevant to correctness
                    // (any prior existence at all is what disqualifies a
                    // candidate, not which one is reported).
                    if (! isset($byAddress[$address])) {
                        $byAddress[$address] = $info;
                    }

                    if ($row->source_hash !== null && ! isset($bySourceHash[$row->source_hash])) {
                        $bySourceHash[$row->source_hash] = $info;
                    }

                    if ($row->bytecode_hash !== null && ! isset($byBytecodeHash[$row->bytecode_hash])) {
                        $byBytecodeHash[$row->bytecode_hash] = $info;
                    }
                }
            });

        return [
            'by_address' => $byAddress,
            'by_source_hash' => $bySourceHash,
            'by_bytecode_hash' => $byBytecodeHash,
        ];
    }
}
