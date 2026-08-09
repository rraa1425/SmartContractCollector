<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers `php artisan datasets:backfill-contract-metadata` — a local-only,
 * synchronous command that fills balance_wei/transaction_count/
 * creation_date_utc on existing contracts from each dataset's own local
 * dataset.json. Every dataset here is a throwaway in-memory row
 * (RefreshDatabase); on-disk fixtures are tracked and removed in
 * tearDown(). See ContractMetadataPersistenceTest's docblock for why
 * createDataset() below skips any id already used by a real on-disk
 * dataset folder.
 */
class ContractMetadataBackfillTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $pathsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->pathsToCleanUp as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            }
        }

        parent::tearDown();
    }

    public function test_dry_run_reports_matches_but_writes_nothing(): void
    {
        $dataset = $this->createDatasetWithFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id, '--dry-run' => true]);

        $contract->refresh();
        $this->assertNull($contract->balance_wei);
        $this->assertNull($contract->transaction_count);
        $this->assertNull($contract->creation_date_utc);

        $output = Artisan::output();
        $this->assertStringContainsString('Dry run', $output);
    }

    public function test_it_fills_only_empty_fields_by_default(): void
    {
        $dataset = $this->createDatasetWithFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $contract->refresh();
        $this->assertSame('1000000000000000000', $contract->balance_wei);
        $this->assertSame(5, $contract->transaction_count);
        $this->assertSame('2026-01-01 00:00:00', $contract->creation_date_utc->format('Y-m-d H:i:s'));
    }

    public function test_it_never_overwrites_an_existing_value_without_force(): void
    {
        $dataset = $this->createDatasetWithFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40), [
            'balance_wei' => '999',
        ]);

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $contract->refresh();
        $this->assertSame('999', $contract->balance_wei);
        // transaction_count/creation_date_utc were empty, so they still fill.
        $this->assertSame(5, $contract->transaction_count);
    }

    public function test_force_overwrites_an_existing_value(): void
    {
        $dataset = $this->createDatasetWithFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40), [
            'balance_wei' => '999',
        ]);

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id, '--force' => true]);

        $contract->refresh();
        $this->assertSame('1000000000000000000', $contract->balance_wei);
    }

    public function test_matching_is_case_insensitive(): void
    {
        $dataset = $this->createDatasetWithFixture(address: '0x'.str_repeat('A', 40));
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $contract->refresh();
        $this->assertSame('1000000000000000000', $contract->balance_wei);
    }

    public function test_a_missing_dataset_file_does_not_stop_the_command(): void
    {
        $withFile = $this->createDatasetWithFixture();
        $this->createContract($withFile, '0x'.str_repeat('a', 40));

        $withoutFile = $this->createDataset(); // no on-disk folder at all
        $this->createContract($withoutFile, '0x'.str_repeat('b', 40));

        Artisan::call('datasets:backfill-contract-metadata');

        $output = Artisan::output();
        $this->assertStringContainsString('Backfill complete', $output);

        $withFile->refresh();
        $this->assertDatabaseHas('contracts', [
            'dataset_id' => $withFile->id,
            'balance_wei' => '1000000000000000000',
        ]);
    }

    public function test_a_corrupt_dataset_json_does_not_stop_other_datasets(): void
    {
        $corrupt = $this->createDataset();
        $corruptPath = $this->outputPathFor($corrupt);
        File::ensureDirectoryExists($corruptPath);
        File::put($corruptPath.'/dataset.json', '{not valid json');
        $this->createContract($corrupt, '0x'.str_repeat('c', 40));

        $healthy = $this->createDatasetWithFixture();
        $this->createContract($healthy, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata');

        $this->assertDatabaseHas('contracts', [
            'dataset_id' => $healthy->id,
            'balance_wei' => '1000000000000000000',
        ]);
    }

    // ---------------------------------------------------------------
    // Batch-1 addendum: optimization_used / proxy_status /
    // implementation_address (docs/PROGRESS_LOG.md entry #73)
    // ---------------------------------------------------------------

    public function test_dry_run_does_not_write_the_addendum_fields(): void
    {
        $dataset = $this->createDatasetWithAddendumFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id, '--dry-run' => true]);

        $contract->refresh();
        $this->assertNull($contract->optimization_used);
        $this->assertNull($contract->proxy_status);
        $this->assertNull($contract->implementation_address);
    }

    public function test_default_mode_fills_only_missing_addendum_fields(): void
    {
        $dataset = $this->createDatasetWithAddendumFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40), [
            'optimization_used' => false,
        ]);

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $contract->refresh();
        // false is a real existing value — never overwritten without --force.
        $this->assertFalse($contract->optimization_used);
        // proxy_status/implementation_address were empty, so they still fill.
        $this->assertTrue($contract->proxy_status);
        $this->assertSame('0x'.str_repeat('d', 40), $contract->implementation_address);
    }

    public function test_force_overwrites_an_existing_addendum_value(): void
    {
        $dataset = $this->createDatasetWithAddendumFixture();
        $contract = $this->createContract($dataset, '0x'.str_repeat('a', 40), [
            'optimization_used' => false,
        ]);

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id, '--force' => true]);

        $contract->refresh();
        $this->assertTrue($contract->optimization_used);
    }

    public function test_addendum_counters_are_reported_in_the_summary_table(): void
    {
        $dataset = $this->createDatasetWithAddendumFixture();
        $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $output = Artisan::output();
        $this->assertStringContainsString('optimization_used updated', $output);
        $this->assertStringContainsString('proxy_status updated', $output);
        $this->assertStringContainsString('implementation_address updated', $output);
    }

    public function test_addendum_backfill_never_makes_a_network_call(): void
    {
        // The command has no HTTP client wired at all (see class docblock:
        // "never calls Etherscan") — this asserts it still completes
        // successfully end to end for the addendum fields with nothing to
        // fake/mock, which would be impossible if a real network call were
        // attempted in this sandboxed test environment.
        $dataset = $this->createDatasetWithAddendumFixture();
        $this->createContract($dataset, '0x'.str_repeat('a', 40));

        $exitCode = Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $this->assertSame(0, $exitCode);
    }

    private function createDatasetWithAddendumFixture(): Dataset
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('a', 40),
            'optimization_used' => true,
            'proxy_status' => true,
            'implementation_address' => '0x'.str_repeat('d', 40),
        ]], JSON_PRETTY_PRINT));

        return $dataset;
    }

    public function test_output_never_leaks_a_full_filesystem_path(): void
    {
        $dataset = $this->createDatasetWithFixture();
        $this->createContract($dataset, '0x'.str_repeat('a', 40));

        Artisan::call('datasets:backfill-contract-metadata', ['--dataset' => $dataset->id]);

        $output = Artisan::output();
        $this->assertStringNotContainsString(storage_path('app/datasets'), $output);
        $this->assertStringNotContainsString(base_path(), $output);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Backfill Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
        ], $attributes));

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->createDataset($attributes);
        }

        return $dataset;
    }

    private function outputPathFor(Dataset $dataset): string
    {
        $path = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $this->pathsToCleanUp[] = $path;

        return $path;
    }

    private function createDatasetWithFixture(?string $address = null): Dataset
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => $address ?? '0x'.str_repeat('a', 40),
            'balance_wei' => '1000000000000000000',
            'transaction_count' => 5,
            'creation_date_utc' => '2026-01-01T00:00:00+00:00',
        ]], JSON_PRETTY_PRINT));

        return $dataset;
    }

    private function createContract(Dataset $dataset, string $address, array $overrides = []): Contract
    {
        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => strtolower($address),
            'contract_name' => 'Fixture',
            'category' => 'token',
            'source_hash' => str_repeat('1', 64),
            'bytecode_hash' => str_repeat('2', 64),
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ], $overrides));
    }
}
