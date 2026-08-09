<?php

namespace App\Console\Commands;

use App\Models\Contract;
use App\Models\Dataset;
use App\Support\ContractMetadataFields;
use App\Support\DatasetStoragePath;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use RuntimeException;
use Throwable;

/**
 * Fills in balance_wei/transaction_count/creation_date_utc (batch 1) and
 * optimization_used/proxy_status/implementation_address (batch-1 addendum
 * — see docs/PROGRESS_LOG.md entry #73) on existing `contracts` rows that
 * predate the migration(s) adding those columns, by re-reading each
 * dataset's own local dataset.json (App\Support\ContractMetadataFields —
 * the same alias-handling/validation used at import time). Local-only:
 * never calls Etherscan, never touches the queue — every dataset is
 * processed synchronously, one at a time, and a single corrupt/missing
 * dataset.json never stops the rest of the run.
 */
class BackfillContractMetadata extends Command
{
    protected $signature = 'datasets:backfill-contract-metadata
        {--dataset= : Only process this dataset ID}
        {--dry-run : Report what would change without writing anything}
        {--force : Overwrite fields that already have a value}';

    protected $description = "Backfill balance_wei/transaction_count/creation_date_utc/optimization_used/proxy_status/implementation_address on existing contracts from each dataset's local dataset.json.";

    /**
     * @var array<string, int>
     */
    private array $stats = [
        'datasets_scanned' => 0,
        'dataset_files_missing' => 0,
        'invalid_records' => 0,
        'contracts_matched' => 0,
        'balance_wei_updated' => 0,
        'transaction_count_updated' => 0,
        'creation_date_utc_updated' => 0,
        'optimization_used_updated' => 0,
        'proxy_status_updated' => 0,
        'implementation_address_updated' => 0,
        'contracts_unmatched' => 0,
    ];

    public function handle(): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $force = (bool) $this->option('force');
        $datasetOption = $this->option('dataset');

        if ($dryRun) {
            $this->info('Dry run: no changes will be written.');
        }

        if ($force) {
            $this->warn('--force is enabled: existing balance_wei/transaction_count/creation_date_utc values on matched contracts will be overwritten.');
        }

        $query = Dataset::query()->orderBy('id');

        if ($datasetOption !== null && $datasetOption !== '') {
            $query->where('id', (int) $datasetOption);
        }

        $query->chunkById(50, function ($datasets) use ($dryRun, $force) {
            foreach ($datasets as $dataset) {
                $this->stats['datasets_scanned']++;

                try {
                    $this->processDataset($dataset, $dryRun, $force);
                } catch (Throwable) {
                    // A single dataset's on-disk state can never stop the
                    // rest of the run — see class docblock.
                    $this->stats['invalid_records']++;
                }
            }
        });

        $this->newLine();
        $this->info($dryRun ? 'Dry run complete.' : 'Backfill complete.');

        $this->table(['Metric', 'Count'], [
            ['Datasets scanned', $this->stats['datasets_scanned']],
            ['Dataset files missing', $this->stats['dataset_files_missing']],
            ['Invalid records', $this->stats['invalid_records']],
            ['Contracts matched', $this->stats['contracts_matched']],
            ['balance_wei updated', $this->stats['balance_wei_updated']],
            ['transaction_count updated', $this->stats['transaction_count_updated']],
            ['creation_date_utc updated', $this->stats['creation_date_utc_updated']],
            ['optimization_used updated', $this->stats['optimization_used_updated']],
            ['proxy_status updated', $this->stats['proxy_status_updated']],
            ['implementation_address updated', $this->stats['implementation_address_updated']],
            ['Contracts unmatched', $this->stats['contracts_unmatched']],
        ]);

        return self::SUCCESS;
    }

    private function processDataset(Dataset $dataset, bool $dryRun, bool $force): void
    {
        try {
            $path = DatasetStoragePath::forId($dataset->id).'/dataset.json';
        } catch (RuntimeException) {
            $this->stats['dataset_files_missing']++;

            return;
        }

        if (! is_file($path)) {
            $this->stats['dataset_files_missing']++;

            return;
        }

        $raw = @File::get($path);
        $records = $raw !== false ? json_decode($raw, true) : null;

        if (! is_array($records)) {
            $this->stats['invalid_records']++;

            return;
        }

        // Case-insensitive address matching; the last record for a given
        // address wins, matching ContractImportService's own
        // updateOrCreate() behaviour.
        $byAddress = [];

        foreach ($records as $record) {
            if (! is_array($record) || ! is_string($record['address'] ?? null)) {
                continue;
            }

            $byAddress[strtolower($record['address'])] = $record;
        }

        $contracts = Contract::query()->where('dataset_id', $dataset->id)->get();

        foreach ($contracts as $contract) {
            $record = $byAddress[strtolower($contract->address)] ?? null;

            if ($record === null) {
                $this->stats['contracts_unmatched']++;

                continue;
            }

            $this->stats['contracts_matched']++;

            $fields = ContractMetadataFields::extract($record);
            $updates = [];

            foreach (['balance_wei', 'transaction_count', 'creation_date_utc', 'optimization_used', 'proxy_status', 'implementation_address'] as $field) {
                $new = $fields[$field];

                if ($new === null) {
                    continue;
                }

                $current = $contract->getRawOriginal($field);

                if ($current !== null && ! $force) {
                    continue;
                }

                if ($current !== null && (string) $current === (string) $new) {
                    continue;
                }

                $updates[$field] = $new;
                $this->stats[$field.'_updated']++;
            }

            if ($updates !== [] && ! $dryRun) {
                $contract->update($updates);
            }
        }
    }
}
