<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Services\ContractImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers Phase 1 batch 1: balance_wei/transaction_count/creation_date_utc
 * persistence end to end — Collector JSON import, legacy field-name
 * aliases, an old dataset.json that predates these fields, precision-safe
 * Wei storage, and every read surface (CSV/JSON export, merged export,
 * contract details page).
 *
 * Every dataset this suite creates is a throwaway in-memory row
 * (RefreshDatabase); any on-disk fixture folder it writes is tracked and
 * removed in tearDown(). createDataset() below defensively skips any id
 * that already has a real on-disk folder under storage/app/datasets — this
 * project has real, non-test datasets on disk (ids 7-16 at the time this
 * suite was written; see docs/AUDIT_REPORT_2026-07-31.md and
 * ExportTest::createDataset()) and this suite must never read or write any
 * of them.
 */
class ContractMetadataPersistenceTest extends TestCase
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

    // ---------------------------------------------------------------
    // Import from Collector-shaped dataset.json
    // ---------------------------------------------------------------

    public function test_the_three_fields_are_imported_from_collector_json(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('a', 40),
            'balance_wei' => '123456789012345678',
            'transaction_count' => 42,
            'creation_date_utc' => '2026-01-15T10:30:00+00:00',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertSame('123456789012345678', $contract->balance_wei);
        $this->assertSame(42, $contract->transaction_count);
        $this->assertSame('2026-01-15 10:30:00', $contract->creation_date_utc->format('Y-m-d H:i:s'));
    }

    public function test_legacy_field_name_aliases_are_accepted(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('b', 40),
            'Balance Wei' => '9000',
            'Transaction Count' => 7,
            'Creation Date UTC' => '2025-06-01 00:00:00',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertSame('9000', $contract->balance_wei);
        $this->assertSame(7, $contract->transaction_count);
        $this->assertSame('2025-06-01 00:00:00', $contract->creation_date_utc->format('Y-m-d H:i:s'));
    }

    public function test_an_old_dataset_json_without_the_new_fields_still_imports_successfully(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('c', 40),
            'contract_name' => 'LegacyContract',
        ]], JSON_PRETTY_PRINT));

        $imported = app(ContractImportService::class)->import($dataset, $outputPath);

        $this->assertSame(1, $imported);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertSame('LegacyContract', $contract->contract_name);
        $this->assertNull($contract->balance_wei);
        $this->assertNull($contract->transaction_count);
        $this->assertNull($contract->creation_date_utc);
    }

    public function test_a_very_large_wei_balance_does_not_lose_precision(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        // 78 digits — the maximum a uint256 can hold.
        $hugeWei = str_repeat('9', 78);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('d', 40),
            'balance_wei' => $hugeWei,
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertSame($hugeWei, $contract->balance_wei);
    }

    public function test_an_invalid_negative_balance_is_stored_as_null_not_fabricated(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('e', 40),
            'balance_wei' => '-5',
            'transaction_count' => -1,
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertNull($contract->balance_wei);
        $this->assertNull($contract->transaction_count);
    }

    // ---------------------------------------------------------------
    // Batch-1 addendum: optimization_used / proxy_status /
    // implementation_address (docs/PROGRESS_LOG.md entry #73)
    // ---------------------------------------------------------------

    public function test_the_addendum_fields_are_imported_from_collector_json(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('1', 40),
            'optimization_used' => true,
            'proxy' => false,
            'implementation' => '0X'.str_repeat('AB', 20),
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertTrue($contract->optimization_used);
        $this->assertFalse($contract->proxy_status);
        $this->assertSame('0x'.str_repeat('ab', 20), $contract->implementation_address);
    }

    public function test_the_addendum_field_aliases_are_accepted(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('2', 40),
            'Optimization Used' => 'yes',
            'is_proxy' => 'no',
            'Implementation Address' => '0x'.str_repeat('c', 40),
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertTrue($contract->optimization_used);
        $this->assertFalse($contract->proxy_status);
        $this->assertSame('0x'.str_repeat('c', 40), $contract->implementation_address);
    }

    public function test_boolean_fields_accept_every_documented_variant(): void
    {
        $variants = [
            ['optimization_used' => true, 'expected' => true],
            ['optimization_used' => false, 'expected' => false],
            ['optimization_used' => 1, 'expected' => true],
            ['optimization_used' => 0, 'expected' => false],
            ['optimization_used' => '1', 'expected' => true],
            ['optimization_used' => '0', 'expected' => false],
            ['optimization_used' => 'true', 'expected' => true],
            ['optimization_used' => 'false', 'expected' => false],
            ['optimization_used' => 'TRUE', 'expected' => true],
            ['optimization_used' => 'yes', 'expected' => true],
            ['optimization_used' => 'no', 'expected' => false],
            ['optimization_used' => 'YES', 'expected' => true],
        ];

        foreach ($variants as $index => $variant) {
            $dataset = $this->createDataset();
            $outputPath = $this->outputPathFor($dataset);
            $address = '0x'.str_pad(dechex($index + 100), 40, '0', STR_PAD_LEFT);

            File::ensureDirectoryExists($outputPath);
            File::put($outputPath.'/dataset.json', json_encode([[
                'address' => $address,
                'optimization_used' => $variant['optimization_used'],
            ]], JSON_PRETTY_PRINT));

            app(ContractImportService::class)->import($dataset, $outputPath);

            $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

            $this->assertSame(
                $variant['expected'],
                $contract->optimization_used,
                'Failed for input: '.var_export($variant['optimization_used'], true)
            );
        }
    }

    public function test_a_missing_boolean_value_is_never_stored_as_false(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('3', 40),
            'contract_name' => 'NoProxyDataAtAll',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertNull($contract->optimization_used);
        $this->assertNull($contract->proxy_status);
        $this->assertNotSame(false, $contract->optimization_used);
        $this->assertNotSame(false, $contract->proxy_status);
    }

    public function test_an_unrecognized_boolean_token_normalizes_to_null(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('4', 40),
            'optimization_used' => 'maybe',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertNull($contract->optimization_used);
    }

    public function test_an_invalid_implementation_address_is_stored_as_null_not_fabricated(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => '0x'.str_repeat('5', 40),
            'implementation_address' => 'not-an-address',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();

        $this->assertNull($contract->implementation_address);
    }

    // ---------------------------------------------------------------
    // Export surfaces
    // ---------------------------------------------------------------

    public function test_single_dataset_csv_export_contains_the_new_fields(): void
    {
        $dataset = $this->createExportableDatasetWithMetadata('CsvMetadataRun');

        $response = $this->get(route('export.csv', $dataset));

        $response->assertOk();
        $csv = $response->getContent();
        $this->assertStringContainsString('balance_wei', $csv);
        $this->assertStringContainsString('transaction_count', $csv);
        $this->assertStringContainsString('creation_date_utc', $csv);
        $this->assertStringContainsString('555000000000000000', $csv);
        $this->assertStringContainsString('optimization_used', $csv);
        $this->assertStringContainsString('proxy_status', $csv);
        $this->assertStringContainsString('implementation_address', $csv);
        $this->assertStringContainsString(str_repeat('9', 40), $csv);
    }

    public function test_single_dataset_json_export_contains_the_new_fields(): void
    {
        $dataset = $this->createExportableDatasetWithMetadata('JsonMetadataRun');

        $response = $this->get(route('export.json', $dataset));

        $response->assertOk();
        $payload = json_decode($response->getContent(), true);

        $this->assertSame('555000000000000000', $payload['contracts'][0]['balance_wei']);
        $this->assertSame(9, $payload['contracts'][0]['transaction_count']);
        $this->assertNotNull($payload['contracts'][0]['creation_date_utc']);
        $this->assertTrue($payload['contracts'][0]['optimization_used']);
        $this->assertFalse($payload['contracts'][0]['proxy_status']);
        $this->assertSame('0x'.str_repeat('9', 40), $payload['contracts'][0]['implementation_address']);
    }

    public function test_merged_export_contains_the_new_fields(): void
    {
        $dataset = $this->createExportableDatasetWithMetadata('MergedMetadataRun');

        $response = $this->post(route('export.merged.json'), [
            'dataset_ids' => [$dataset->id],
            'deduplication_policy' => 'address',
        ]);

        $response->assertOk();
        $payload = json_decode($response->streamedContent(), true);

        $this->assertSame('555000000000000000', $payload['contracts'][0]['balance_wei']);
        $this->assertSame(9, $payload['contracts'][0]['transaction_count']);
        // Merged CSV/JSON encode booleans as "1"/"0" (never bare true/false)
        // so the merged CSV/ZIP dataset.csv (which shares this exact same
        // row) can never render false the same as a missing value — see
        // MergedExportService::csvBoolean().
        $this->assertSame('1', $payload['contracts'][0]['optimization_used']);
        $this->assertSame('0', $payload['contracts'][0]['proxy_status']);
        $this->assertSame('0x'.str_repeat('9', 40), $payload['contracts'][0]['implementation_address']);
    }

    public function test_merged_export_csv_never_renders_false_the_same_as_missing(): void
    {
        $dataset = $this->createExportableDatasetWithMetadata('MergedCsvMetadataRun');

        $response = $this->post(route('export.merged.csv'), [
            'dataset_ids' => [$dataset->id],
            'deduplication_policy' => 'address',
        ]);

        $response->assertOk();
        $csv = $response->streamedContent();

        // proxy_status is false (a real value) for this fixture contract —
        // it must appear as the literal "0" column value, not an empty field.
        $lines = array_values(array_filter(explode("\n", $csv)));
        $dataRow = str_getcsv($lines[1]);
        $header = str_getcsv($lines[0]);
        $proxyIndex = array_search('proxy_status', $header, true);

        $this->assertNotFalse($proxyIndex);
        $this->assertSame('0', $dataRow[$proxyIndex]);
    }

    // ---------------------------------------------------------------
    // Contract details page
    // ---------------------------------------------------------------

    public function test_the_contract_details_page_shows_the_new_fields_and_computed_eth(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $contract = Contract::create($this->baseContractAttributes($dataset, '0x'.str_repeat('f', 40)) + [
            'balance_wei' => '1500000000000000000',
            'transaction_count' => 3,
            'creation_date_utc' => '2026-02-01 12:00:00',
        ]);

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee('1500000000000000000');
        // 1.5 ETH computed via bcmath, never a float cast.
        $response->assertSee('1.5');
        $response->assertSee('3');
    }

    public function test_the_contract_details_page_shows_not_available_for_null_metadata(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $contract = Contract::create($this->baseContractAttributes($dataset, '0x'.str_repeat('1', 40)));

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee(__('app.collect_value_not_available'));
        // A null balance must never render as the number 0.
        $response->assertDontSee('<span>0</span>', false);
    }

    public function test_the_contract_details_page_shows_yes_no_for_the_addendum_fields(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $contract = Contract::create($this->baseContractAttributes($dataset, '0x'.str_repeat('7', 40)) + [
            'optimization_used' => true,
            'proxy_status' => false,
            'implementation_address' => '0x'.str_repeat('8', 40),
        ]);

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        $response->assertSee(__('app.verify_report_yes'));
        $response->assertSee(__('app.verify_report_no'));
        $response->assertSee('0x'.str_repeat('8', 40));
    }

    public function test_the_contract_details_page_never_shows_no_for_a_null_addendum_field(): void
    {
        // proxy_status = null must render "Not available", never "No" — the
        // exact null-vs-false bug this batch's addendum exists to prevent.
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED]);
        $contract = Contract::create($this->baseContractAttributes($dataset, '0x'.str_repeat('6', 40)));

        $response = $this->get(route('contracts.show', $contract));

        $response->assertOk();
        // Both optimization_used and proxy_status are null here — the page
        // must never render the "No" label for either, only "Not available".
        // Checked as an exact rendered node ("لا" as the whole value), not a
        // bare substring: __('app.verify_report_no') is "لا", a two-letter
        // Arabic word that legitimately appears inside unrelated sentences
        // elsewhere on this page (e.g. "لا توجد ملفات Solidity مسجَّلة").
        $response->assertDontSee('>'.__('app.verify_report_no').'<', false);
        $response->assertSee(__('app.collect_value_not_available'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Creates a throwaway Dataset row, skipping any id that already has a
     * real on-disk folder under storage/app/datasets — see class docblock.
     */
    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Metadata Test '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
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

    private function baseContractAttributes(Dataset $dataset, string $address): array
    {
        return [
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => str_repeat('1', 64),
            'bytecode_hash' => str_repeat('2', 64),
            'verification_status' => 'Ready',
            'source_files' => [],
            'creation_block' => 12345,
            'creator_address' => '0x'.str_repeat('4', 40),
            'collected_at_utc' => now(),
        ];
    }

    private function createExportableDatasetWithMetadata(string $name): Dataset
    {
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COMPLETED,
            'name' => $name,
            'completed_at' => now(),
            'contracts_count' => 1,
        ]);

        $address = '0x'.str_repeat('9', 40);
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath.'/contracts/'.$address.'/sources');
        File::put($outputPath.'/contracts/'.$address.'/sources/Fixture.sol', '// fixture');
        File::put($outputPath.'/contracts/'.$address.'/abi.json', '[]');
        File::put($outputPath.'/contracts/'.$address.'/bytecode.hex', '0x00');

        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => $address,
            'contract_name' => $name.'Contract',
            'balance_wei' => '555000000000000000',
            'transaction_count' => 9,
            'creation_date_utc' => '2026-03-01T00:00:00+00:00',
            'optimization_used' => true,
            'proxy_status' => false,
            'implementation_address' => '0x'.str_repeat('9', 40),
        ]], JSON_PRETTY_PRINT));

        File::put($outputPath.'/quality_report.json', json_encode(['target' => 1, 'record_count' => 1, 'passed' => true]));

        File::put($outputPath.'/verification_report.json', json_encode([
            'generated_at_utc' => now()->toIso8601String(),
            'target' => 1,
            'record_count' => 1,
            'checks' => [
                'target_count_reached' => true,
                'no_duplicate_contract_address' => true,
                'no_duplicate_source_hash' => true,
                'no_duplicate_bytecode_hash' => true,
                'solidity_files_present' => true,
                'abi_present_and_valid' => true,
                'bytecode_present' => true,
            ],
            'duplicate_contract_addresses' => [],
            'duplicate_source_hashes' => [],
            'duplicate_bytecode_hashes' => [],
            'missing_solidity_files' => [],
            'missing_or_invalid_abi' => [],
            'missing_bytecode_files' => [],
            'passed' => true,
            'status' => 'Ready',
        ]));

        app(ContractImportService::class)->import($dataset, $outputPath);

        return $dataset;
    }
}
