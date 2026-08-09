<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Services\DatasetDatasheetGenerator;
use App\Services\DatasetFingerprintService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers Phase 1 batch 3: App\Services\DatasetDatasheetGenerator — the
 * Markdown "Datasheet for Dataset" generated fresh from the database on
 * every call.
 */
class DatasetDatasheetTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_nineteen_sections_are_present(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);

        for ($section = 1; $section <= 19; $section++) {
            $this->assertMatchesRegularExpression(
                '/^## '.$section.'\. /m',
                $markdown,
                "Section {$section} should be present."
            );
        }
    }

    public function test_numbers_come_from_the_database(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));
        $this->makeContract($dataset, '0x'.str_repeat('2', 40));

        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);

        $this->assertStringContainsString('Total contracts: 2', $markdown);
    }

    public function test_the_schema_is_embedded(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);

        $this->assertStringContainsString('`balance_wei`', $markdown);
        $this->assertStringContainsString('`transaction_count`', $markdown);
        $this->assertStringContainsString('`creation_date_utc`', $markdown);
    }

    public function test_the_fingerprint_is_embedded_and_matches_the_service(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $expected = app(DatasetFingerprintService::class)->calculate($dataset);
        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);

        $this->assertStringContainsString($expected, $markdown);
    }

    public function test_it_never_claims_phase_two_capabilities(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);
        $lower = mb_strtolower($markdown);

        foreach (['slither', 'mythril', 'securify', 'confuzzius', 'swc-', 'dasp', 'precision/recall', 'f1-score', 'f1 score', 'consensus label'] as $forbidden) {
            $this->assertStringNotContainsString($forbidden, $lower, "Datasheet must never mention '{$forbidden}'.");
        }
    }

    public function test_it_never_leaks_paths_or_secrets(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $markdown = app(DatasetDatasheetGenerator::class)->generate($dataset);

        $this->assertStringNotContainsString(storage_path(), $markdown);
        $this->assertStringNotContainsString('.env', $markdown);
    }

    public function test_it_is_downloadable_as_markdown(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $response = $this->get(route('dataset.datasheet.download', $dataset));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/markdown; charset=UTF-8');
        $this->assertStringContainsString('## 1. Dataset Summary', $response->getContent());
    }

    public function test_schema_json_is_also_downloadable(): void
    {
        $dataset = $this->createDataset();
        $this->makeContract($dataset, '0x'.str_repeat('1', 40));

        $response = $this->get(route('dataset.schema.download', $dataset));

        $response->assertOk();
        $payload = json_decode($response->getContent(), true);
        $this->assertSame('1.0.0', $payload['schema_version']);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Datasheet Test '.uniqid(),
            'status' => Dataset::STATUS_COMPLETED,
            'completed_at' => now(),
            'target_count' => 1,
        ], $attributes));

        if (is_dir(storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id)))) {
            $dataset->delete();

            return $this->createDataset($attributes);
        }

        return $dataset;
    }

    private function makeContract(Dataset $dataset, string $address): Contract
    {
        return Contract::create([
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
        ]);
    }
}
