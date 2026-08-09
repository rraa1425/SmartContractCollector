<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Services\DatasetFingerprintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * Covers Phase 1 batch 3: App\Services\DatasetFingerprintService —
 * deterministic content-only SHA-256 hashing of a dataset's contracts.
 */
class DatasetFingerprintTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_same_dataset_produces_the_same_fingerprint(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));
        $this->makeContract($dataset, '0x'.str_repeat('2', 40));

        $service = app(DatasetFingerprintService::class);

        $this->assertSame($service->calculate($dataset), $service->calculate($dataset));
    }

    public function test_insertion_order_does_not_change_the_fingerprint(): void
    {
        $service = app(DatasetFingerprintService::class);

        $datasetA = $this->createDataset();
        $this->makeContract($datasetA, '0x'.str_repeat('1', 40));
        $this->makeContract($datasetA, '0x'.str_repeat('2', 40));
        $fingerprintA = $service->calculate($datasetA);

        $datasetB = $this->createDataset();
        $this->makeContract($datasetB, '0x'.str_repeat('2', 40));
        $this->makeContract($datasetB, '0x'.str_repeat('1', 40));
        $fingerprintB = $service->calculate($datasetB);

        $this->assertSame($fingerprintA, $fingerprintB);
    }

    public function test_a_later_recalculation_produces_the_same_fingerprint(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $service = app(DatasetFingerprintService::class);
        $first = $service->calculate($dataset);

        $this->travel(2)->days();

        $this->assertSame($first, $service->calculate($dataset));
    }

    public function test_changing_source_hash_changes_the_fingerprint(): void
    {
        $service = app(DatasetFingerprintService::class);

        $dataset = $this->createDataset();
        $contract = $this->makeContract($dataset, '0x'.str_repeat('1', 40));
        $before = $service->calculate($dataset);

        $contract->update(['source_hash' => str_repeat('9', 64)]);

        $this->assertNotSame($before, $service->calculate($dataset));
    }

    public function test_changing_address_changes_the_fingerprint(): void
    {
        $service = app(DatasetFingerprintService::class);

        $dataset = $this->createDataset();
        $contract = $this->makeContract($dataset, '0x'.str_repeat('1', 40));
        $before = $service->calculate($dataset);

        $contract->update(['address' => '0x'.str_repeat('7', 40)]);

        $this->assertNotSame($before, $service->calculate($dataset));
    }

    public function test_two_different_datasets_with_the_same_content_produce_the_same_fingerprint(): void
    {
        $service = app(DatasetFingerprintService::class);

        $datasetA = $this->createDataset();
        $this->makeContract($datasetA, '0x'.str_repeat('1', 40));

        $datasetB = $this->createDataset();
        $this->makeContract($datasetB, '0x'.str_repeat('1', 40));

        $this->assertSame($service->calculate($datasetA), $service->calculate($datasetB));
    }

    public function test_calculation_uses_a_bounded_number_of_queries(): void
    {
        $dataset = $this->createDataset();

        for ($i = 0; $i < 30; $i++) {
            $this->makeContract($dataset, '0x'.str_pad(dechex($i + 1), 40, '0', STR_PAD_LEFT));
        }

        $service = app(DatasetFingerprintService::class);

        DB::enableQueryLog();
        $service->calculate($dataset);
        $queryCount = count(DB::getQueryLog());
        DB::disableQueryLog();

        // 30 contracts in one chunk of 500 — a small, fixed number of
        // queries, never one per contract.
        $this->assertLessThan(5, $queryCount);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Fingerprint Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
        ], $attributes));

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->createDataset($attributes);
        }

        return $dataset;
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
            'creation_block' => 100,
            'creation_tx_hash' => '0x'.str_repeat('3', 64),
            'creator_address' => '0x'.str_repeat('4', 40),
            'collected_at_utc' => now(),
        ], $overrides));
    }
}
