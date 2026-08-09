<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Services\ContractImportService;
use App\Services\Imports\DatasetBatchPopulator;
use App\Services\QualityReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers Phase 1 batch 2: the unified quality_report.json (schema v1.0)
 * built from the `contracts` table — replacing the two previously
 * competing shapes (collect_etherscan.py's raw statistics, and
 * DatasetBatchPopulator's old simplified counts).
 *
 * Every dataset here is a throwaway in-memory row (RefreshDatabase); any
 * on-disk fixture folder is tracked and removed in tearDown(). See
 * ContractMetadataPersistenceTest's docblock for why createDataset() below
 * skips any id already used by a real on-disk dataset folder.
 */
class QualityReportTest extends TestCase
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

    public function test_collector_and_zip_paths_produce_the_same_schema(): void
    {
        // Collector-shaped path: ContractImportService::import() + write().
        $collectorDataset = $this->createDataset();
        $collectorOutputPath = $this->outputPathFor($collectorDataset);
        $address = '0x'.str_repeat('a', 40);

        File::ensureDirectoryExists($collectorOutputPath);
        File::put($collectorOutputPath.'/dataset.json', json_encode([[
            'address' => $address,
            'contract_name' => 'CollectorFixture',
            'category' => 'token',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($collectorDataset, $collectorOutputPath);
        app(QualityReportService::class)->write($collectorDataset);
        $collectorReport = json_decode(File::get($collectorOutputPath.'/quality_report.json'), true);

        // ZIP-batch-shaped path: DatasetBatchPopulator::populate().
        $zipDataset = $this->createDataset();
        $zipOutputPath = $this->outputPathFor($zipDataset);
        $zipAddress = '0x'.str_repeat('b', 40);

        $session = ImportSession::create([
            'name' => 'Session '.uniqid(),
            'original_filename' => 'fixture.zip',
            'zip_sha256' => str_repeat('9', 64),
            'stored_zip_path' => 'imports/fixture.zip',
            'status' => ImportSession::STATUS_READY,
        ]);

        $stagingRoot = $this->outputPathFor($zipDataset).'-staging';
        $this->pathsToCleanUp[] = $stagingRoot;

        $row = ImportSessionContract::create([
            'import_session_id' => $session->id,
            'sequence_index' => 0,
            'address' => $zipAddress,
            'status' => ImportSessionContract::STATUS_PENDING_NEXT_BATCH,
            'details' => json_encode(['contract_name' => 'ZipFixture', 'category' => 'nft']),
        ]);

        app(DatasetBatchPopulator::class)->populate($zipDataset, $zipOutputPath, $stagingRoot, collect([$row]));
        $zipReport = json_decode(File::get($zipOutputPath.'/quality_report.json'), true);

        $this->assertSame($collectorReport['schema_version'], $zipReport['schema_version']);
        $this->assertSame(array_keys($collectorReport), array_keys($zipReport));
        $this->assertSame(array_keys($collectorReport['contracts']), array_keys($zipReport['contracts']));
        $this->assertSame(array_keys($collectorReport['missing_values']), array_keys($zipReport['missing_values']));
    }

    public function test_totals_are_correct(): void
    {
        $dataset = $this->createDataset(['duplicate_count' => 2, 'rejected_count' => 1]);
        $this->makeContract($dataset, '0x'.str_repeat('1', 40), ['verification_status' => 'Ready']);
        $this->makeContract($dataset, '0x'.str_repeat('2', 40), ['verification_status' => 'Ready']);
        $this->makeContract($dataset, '0x'.str_repeat('3', 40), ['verification_status' => 'Needs Review']);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(3, $report['contracts']['total']);
        $this->assertSame(2, $report['contracts']['ready']);
        $this->assertSame(1, $report['contracts']['needs_review']);
        $this->assertSame(1, $report['contracts']['rejected']);
        $this->assertSame(2, $report['contracts']['duplicates_removed']);
    }

    public function test_missing_values_are_correct(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40), ['license' => null, 'balance_wei' => '100']);
        $this->makeContract($dataset, '0x'.str_repeat('2', 40), ['license' => 'MIT', 'balance_wei' => null]);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(1, $report['missing_values']['license']);
        $this->assertSame(1, $report['missing_values']['balance_wei']);
        $this->assertSame(0, $report['missing_values']['category']);
    }

    public function test_missing_values_include_the_batch_one_addendum_fields(): void
    {
        // Batch-1 addendum (docs/PROGRESS_LOG.md entry #73):
        // optimization_used/proxy_status/implementation_address.
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40), [
            'optimization_used' => true,
            'proxy_status' => false,
            'implementation_address' => '0x'.str_repeat('9', 40),
        ]);
        $this->makeContract($dataset, '0x'.str_repeat('2', 40), [
            'optimization_used' => null,
            'proxy_status' => null,
            'implementation_address' => null,
        ]);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(1, $report['missing_values']['optimization_used']);
        // proxy_status = false is a real value, not missing.
        $this->assertSame(1, $report['missing_values']['proxy_status']);
        $this->assertSame(1, $report['missing_values']['implementation_address']);
    }

    public function test_distributions_are_correct(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40), ['category' => 'token']);
        $this->makeContract($dataset, '0x'.str_repeat('2', 40), ['category' => 'token']);
        $this->makeContract($dataset, '0x'.str_repeat('3', 40), ['category' => 'nft']);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(['nft' => 1, 'token' => 2], $report['distributions']['category']);
    }

    public function test_integrity_counts_are_correct(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);
        $address = '0x'.str_repeat('1', 40);

        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/abi.json', '[]');
        // bytecode.hex deliberately not written — this contract's registered
        // bytecode_file must count as "missing", not "present".

        $this->makeContract($dataset, $address, [
            'abi_file' => 'contracts/'.$address.'/abi.json',
            'bytecode_file' => 'contracts/'.$address.'/bytecode.hex',
            'source_files' => [],
        ]);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(['registered' => 1, 'present' => 1, 'missing' => 0], $report['integrity']['abi_files']);
        $this->assertSame(['registered' => 1, 'present' => 0, 'missing' => 1], $report['integrity']['bytecode_files']);
        $this->assertSame(['registered' => 0, 'present' => 0, 'missing' => 0], $report['integrity']['source_files']);
    }

    public function test_distribution_key_order_is_deterministic(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40), ['category' => 'zzz']);
        $this->makeContract($dataset, '0x'.str_repeat('2', 40), ['category' => 'aaa']);
        $this->makeContract($dataset, '0x'.str_repeat('3', 40), ['category' => 'mmm']);

        $report = app(QualityReportService::class)->build($dataset);

        $this->assertSame(['aaa', 'mmm', 'zzz'], array_keys($report['distributions']['category']));
    }

    public function test_a_legacy_collector_report_is_normalized(): void
    {
        $legacy = [
            'generated_at_utc' => '2026-01-01T00:00:00+00:00',
            'target' => 5,
            'record_count' => 5,
            'category_counts' => ['token' => 3, 'nft' => 2],
            'passed' => true,
        ];

        $normalized = app(QualityReportService::class)->normalizeLegacy($legacy);

        $this->assertSame(QualityReportService::SCHEMA_VERSION, $normalized['schema_version']);
        $this->assertSame(5, $normalized['contracts']['total']);
        $this->assertSame(['nft' => 2, 'token' => 3], $normalized['distributions']['category']);
    }

    public function test_a_missing_report_is_rebuilt_from_the_database(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        // No dataset.json/quality_report.json ever written for this dataset.
        $report = app(QualityReportService::class)->read($dataset);

        $this->assertSame(QualityReportService::SCHEMA_VERSION, $report['schema_version']);
        $this->assertSame(1, $report['contracts']['total']);
    }

    public function test_a_corrupt_report_does_not_cause_an_error_and_is_rebuilt(): void
    {
        $dataset = $this->createDataset();
        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/quality_report.json', '{not valid json');

        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $report = app(QualityReportService::class)->read($dataset);

        $this->assertSame(QualityReportService::SCHEMA_VERSION, $report['schema_version']);
        $this->assertSame(1, $report['contracts']['total']);
    }

    public function test_read_never_leaks_paths_or_secrets(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $report = app(QualityReportService::class)->read($dataset);
        $encoded = json_encode($report);

        $this->assertStringNotContainsString(storage_path(), $encoded);
        $this->assertStringNotContainsString('.env', $encoded);
    }

    public function test_write_is_atomic_and_leaves_no_temp_file_behind(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));
        $outputPath = $this->outputPathFor($dataset);

        $path = app(QualityReportService::class)->write($dataset);

        $this->assertFileExists($path);
        $tmpFiles = array_filter(scandir($outputPath), fn ($f) => str_contains($f, '.tmp-'));
        $this->assertEmpty($tmpFiles);
    }

    public function test_the_collector_success_path_writes_the_unified_schema(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'duplicate_count' => 0]);
        $outputPath = $this->outputPathFor($dataset);
        $address = '0x'.str_repeat('a', 40);

        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
        ]], JSON_PRETTY_PRINT));

        app(ContractImportService::class)->import($dataset, $outputPath);
        app(QualityReportService::class)->write($dataset);

        $written = json_decode(File::get($outputPath.'/quality_report.json'), true);
        $this->assertSame(QualityReportService::SCHEMA_VERSION, $written['schema_version']);
        $this->assertSame(1, $written['contracts']['total']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Quality Test '.uniqid(),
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

    private function makeContract(Dataset $dataset, string $address, array $overrides = []): Contract
    {
        return Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => str_repeat('1', 64),
            'bytecode_hash' => str_repeat('2', 64),
            'verification_status' => 'Ready',
            'source_files' => [],
            'collected_at_utc' => now(),
        ], $overrides));
    }

}
