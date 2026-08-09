<?php

namespace Tests\Feature;

use App\Jobs\RunCollectorJob;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\CollectorService;
use App\Services\ContractImportService;
use App\Services\SystemSettingsService;
use App\Services\VerificationReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Process;
use Mockery;
use Tests\TestCase;

/**
 * Covers the root cause behind the results page staying empty even for a
 * genuinely completed dataset: collect_etherscan.py writes every accepted
 * contract to dataset.json, but nothing ever inserted those records into
 * the `contracts` table — RunCollectorJob only mirrored aggregate counters
 * (contracts_count/accepted_count) from quality_report.json onto the
 * dataset row. ContractImportService::import() closes that gap, and
 * RunCollectorJob calls it once the collector process exits successfully
 * (see app/Jobs/RunCollectorJob.php).
 */
class ContractImportTest extends TestCase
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

    public function test_a_successful_run_imports_its_accepted_contracts_into_the_contracts_table(): void
    {
        Process::fake(['*' => Process::result(output: 'done', exitCode: 0)]);

        $dataset = $this->runJobWithFakeOutput([
            $this->sampleRecord('0xAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA'),
        ]);

        $this->assertDatabaseCount('contracts', 1);

        $contract = Contract::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->assertSame('0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa', $contract->address);
        $this->assertSame('DANNY', $contract->contract_name);
        $this->assertSame('token', $contract->category);
        $this->assertSame('Ethereum Mainnet', $contract->network);
        $this->assertSame('Ready', $contract->verification_status);
    }

    public function test_the_results_page_lists_a_contract_from_a_completed_dataset(): void
    {
        Process::fake(['*' => Process::result(output: 'done', exitCode: 0)]);

        $this->runJobWithFakeOutput([
            $this->sampleRecord('0xBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBBB', name: 'ResultsPageContract'),
        ]);

        $response = $this->get(route('results.index'));

        $response->assertOk();
        $response->assertSee('ResultsPageContract');
        $response->assertSee('0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
    }

    /**
     * An address verification_report.json flags (duplicate/missing file) is
     * imported as "Needs Review" instead of "Ready" — the same vocabulary
     * collect_etherscan.py itself uses for the dataset-level status.
     */
    public function test_a_flagged_address_is_imported_as_needs_review(): void
    {
        $flaggedAddress = '0xcccccccccccccccccccccccccccccccccccccc';

        Process::fake(['*' => Process::result(output: 'done', exitCode: 0)]);

        $this->runJobWithFakeOutput(
            [$this->sampleRecord($flaggedAddress)],
            verificationOverrides: ['duplicate_contract_addresses' => [$flaggedAddress]]
        );

        $contract = Contract::query()->where('address', $flaggedAddress)->firstOrFail();
        $this->assertSame('Needs Review', $contract->verification_status);
    }

    /**
     * Re-importing the same dataset.json (e.g. a retried collection run
     * re-using the same output folder) must update the existing row rather
     * than create a duplicate — enforced both by ContractImportService's
     * updateOrCreate() keyed on (dataset_id, address) and by the unique
     * database index added alongside it.
     */
    public function test_importing_the_same_dataset_twice_does_not_duplicate_rows(): void
    {
        $dataset = Dataset::create([
            'name' => 'Import Idempotency Test '.uniqid(),
            'status' => Dataset::STATUS_COLLECTING,
            'target_count' => 1,
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $this->pathsToCleanUp[] = $outputPath;
        $this->writeFakeOutput($outputPath, [$this->sampleRecord('0xdddddddddddddddddddddddddddddddddddddd')]);

        $importer = app(ContractImportService::class);
        $importer->import($dataset, $outputPath);
        $importer->import($dataset, $outputPath);

        $this->assertDatabaseCount('contracts', 1);
    }

    private function sampleRecord(string $address, string $name = 'DANNY'): array
    {
        return [
            'address' => $address,
            'network' => 'Ethereum Mainnet',
            'chain_id' => 1,
            'contract_name' => $name,
            'category' => 'token',
            'category_label' => 'Token',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'compiler_type' => 'solc',
            'license' => 'None',
            'source_hash' => hash('sha256', $address.'source'),
            'bytecode_hash' => hash('sha256', $address.'bytecode'),
            'source_file_count' => 1,
            'source_files' => ['contracts/'.strtolower($address).'/sources/Sample.sol'],
            'bytecode_file' => 'contracts/'.strtolower($address).'/bytecode.hex',
            'abi_file' => 'contracts/'.strtolower($address).'/abi.json',
            'creation_block' => 25656247,
            'creation_tx_hash' => '0x'.hash('sha256', $address.'tx'),
            'creator_address' => '0x744e9e82e2a6465f6f0a7f1efba3dd5072de2494',
            'collected_at_utc' => now()->toIso8601String(),
        ];
    }

    /**
     * Writes a minimal-but-real dataset.json + verification_report.json
     * into $outputPath, matching exactly what collect_etherscan.py
     * produces on a successful run (see collector/collect_etherscan.py:
     * write_dataset() / build_verification_report()).
     */
    private function writeFakeOutput(string $outputPath, array $records, array $verificationOverrides = []): void
    {
        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/dataset.json', json_encode($records, JSON_PRETTY_PRINT));

        $verification = array_merge([
            'target' => count($records),
            'record_count' => count($records),
            'checks' => ['target_count_reached' => true],
            'duplicate_contract_addresses' => [],
            'duplicate_source_hashes' => [],
            'duplicate_bytecode_hashes' => [],
            'missing_solidity_files' => [],
            'missing_or_invalid_abi' => [],
            'missing_bytecode_files' => [],
            'passed' => true,
            'status' => 'Ready',
        ], $verificationOverrides);

        File::put($outputPath.'/verification_report.json', json_encode($verification, JSON_PRETTY_PRINT));
        File::put($outputPath.'/quality_report.json', json_encode([
            'record_count' => count($records),
            'passed' => true,
        ], JSON_PRETTY_PRINT));
    }

    /**
     * Runs RunCollectorJob::handle() directly (bypassing the real queue,
     * same pattern as CollectorFailureDiagnosticsTest), but first seeds the
     * dataset's output folder with real dataset.json/verification_report
     * .json/quality_report.json files — since Process::fake() intercepts
     * the actual Python process, nothing else would produce them.
     */
    private function runJobWithFakeOutput(array $records, array $verificationOverrides = []): Dataset
    {
        $mock = Mockery::mock(
            CollectorService::class.'[isConfigured]',
            [app(SystemSettingsService::class)]
        );
        $mock->shouldReceive('isConfigured')->andReturn(true);
        $this->app->instance(CollectorService::class, $mock);

        $dataset = Dataset::create([
            'name' => 'Contract Import Test '.uniqid(),
            'status' => Dataset::STATUS_QUEUED,
            'target_count' => count($records),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $this->pathsToCleanUp[] = $outputPath;
        $this->writeFakeOutput($outputPath, $records, $verificationOverrides);

        $job = new RunCollectorJob($dataset->id);
        $job->handle(app(CollectorService::class), app(ContractImportService::class), app(VerificationReportService::class));

        return $dataset->fresh();
    }
}
