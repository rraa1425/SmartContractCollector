<?php

namespace Tests\Feature;

use App\Exceptions\Analysis\BenchmarkImportException;
use App\Models\BenchmarkDataset;
use App\Models\User;
use App\Services\Analysis\BenchmarkImportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers Phase 2 batch 2: App\Services\Analysis\BenchmarkImportService —
 * importing a locally-provided benchmark ZIP (manifest + labels + Solidity
 * sources) into benchmark_datasets/benchmark_contracts/benchmark_labels.
 */
class BenchmarkImportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $filesToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->filesToCleanUp as $path) {
            if (is_file($path)) {
                @unlink($path);
            }
        }

        // BenchmarkImportService writes permanent per-benchmark contract
        // copies under storage/app/analysis/benchmarks/{id}/ — clean up
        // every benchmark this test run created, not just the tmp ZIPs.
        foreach (BenchmarkDataset::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/benchmarks/'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_a_valid_benchmark_zip_is_imported(): void
    {
        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([
                ['external_id' => 'c1', 'path' => 'contracts/c1'],
                ['external_id' => 'c2', 'path' => 'contracts/c2'],
            ]),
            'labels' => [
                $this->label('c1', 'SWC-107', true),
                $this->label('c2', 'SWC-107', false),
            ],
            'contracts' => ['c1' => 'contract C1 {}', 'c2' => 'contract C2 {}'],
        ]);

        $dataset = app(BenchmarkImportService::class)->importFromZip($zipPath);

        $this->assertSame('test-bench', $dataset->key);
        $this->assertSame(2, $dataset->contracts_count);
        $this->assertSame(BenchmarkDataset::STATUS_READY, $dataset->status);
        $this->assertDatabaseCount('benchmark_contracts', 2);
        $this->assertDatabaseCount('benchmark_labels', 2);
    }

    public function test_path_traversal_in_a_zip_entry_is_rejected(): void
    {
        $zipPath = storage_path('app/analysis/benchmarks/tmp/traversal-test.zip');
        File::ensureDirectoryExists(dirname($zipPath));
        $this->filesToCleanUp[] = $zipPath;

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('../outside.txt', 'escape attempt');
        $zip->close();

        $this->expectException(BenchmarkImportException::class);
        app(BenchmarkImportService::class)->importFromZip($zipPath);
    }

    public function test_duplicate_external_ids_in_the_manifest_are_rejected(): void
    {
        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([
                ['external_id' => 'dup', 'path' => 'contracts/dup'],
                ['external_id' => 'dup', 'path' => 'contracts/dup2'],
            ]),
            'labels' => [],
            'contracts' => ['dup' => 'contract A {}', 'dup2' => 'contract B {}'],
        ]);

        $this->expectException(BenchmarkImportException::class);
        app(BenchmarkImportService::class)->importFromZip($zipPath);
    }

    public function test_an_invalid_taxonomy_is_rejected(): void
    {
        $manifest = $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]);
        $manifest['taxonomy'] = 'not-a-real-taxonomy';

        $zipPath = $this->buildZip(['manifest' => $manifest, 'labels' => [], 'contracts' => ['c1' => 'contract C1 {}']]);

        $this->expectException(BenchmarkImportException::class);
        app(BenchmarkImportService::class)->importFromZip($zipPath);
    }

    public function test_missing_source_files_are_rejected(): void
    {
        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c1', 'path' => 'contracts/does-not-exist']]),
            'labels' => [],
            'contracts' => [],
        ]);

        $this->expectException(BenchmarkImportException::class);
        app(BenchmarkImportService::class)->importFromZip($zipPath);
    }

    public function test_an_invalid_label_is_skipped_without_failing_the_whole_import(): void
    {
        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]),
            'labels' => [
                ['external_id' => 'c1', 'taxonomy' => 'swc'], // missing category_code/category_name/is_positive
            ],
            'contracts' => ['c1' => 'contract C1 {}'],
        ]);

        $dataset = app(BenchmarkImportService::class)->importFromZip($zipPath);

        $this->assertSame(1, $dataset->contracts_count);
        $this->assertDatabaseCount('benchmark_labels', 0);
    }

    public function test_a_duplicate_key_is_rejected(): void
    {
        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]),
            'labels' => [],
            'contracts' => ['c1' => 'contract C1 {}'],
        ]);

        app(BenchmarkImportService::class)->importFromZip($zipPath);

        $secondZipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c2', 'path' => 'contracts/c2']]),
            'labels' => [],
            'contracts' => ['c2' => 'contract C2 {}'],
        ]);

        $this->expectException(BenchmarkImportException::class);
        app(BenchmarkImportService::class)->importFromZip($secondZipPath);
    }

    public function test_license_metadata_is_stored_as_provided(): void
    {
        $manifest = $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]);
        $manifest['license'] = 'CC-BY-4.0';

        $zipPath = $this->buildZip(['manifest' => $manifest, 'labels' => [], 'contracts' => ['c1' => 'contract C1 {}']]);

        $dataset = app(BenchmarkImportService::class)->importFromZip($zipPath);

        $this->assertSame('CC-BY-4.0', $dataset->license);
    }

    public function test_an_admin_can_upload_a_benchmark_via_the_ui(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);

        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]),
            'labels' => [],
            'contracts' => ['c1' => 'contract C1 {}'],
        ]);

        $upload = new UploadedFile($zipPath, 'benchmark.zip', 'application/zip', null, true);

        $response = $this->actingAs($admin)->post(route('admin.benchmarks.store'), ['benchmark_zip' => $upload]);

        $response->assertRedirect(route('admin.benchmarks.index'));
        $response->assertSessionHas('status', 'benchmark-imported');
        $this->assertDatabaseHas('benchmark_datasets', ['key' => 'test-bench']);
    }

    public function test_a_member_cannot_upload_a_benchmark(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);

        $zipPath = $this->buildZip([
            'manifest' => $this->manifest([['external_id' => 'c1', 'path' => 'contracts/c1']]),
            'labels' => [],
            'contracts' => ['c1' => 'contract C1 {}'],
        ]);

        $upload = new UploadedFile($zipPath, 'benchmark.zip', 'application/zip', null, true);

        $response = $this->actingAs($member)->post(route('admin.benchmarks.store'), ['benchmark_zip' => $upload]);

        $response->assertForbidden();
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function manifest(array $contracts): array
    {
        return [
            'key' => 'test-bench',
            'name' => 'Test Benchmark',
            'source_name' => 'Unit Test Fixture',
            'taxonomy' => 'swc',
            'contracts' => $contracts,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function label(string $externalId, string $categoryCode, bool $isPositive): array
    {
        return [
            'external_id' => $externalId,
            'taxonomy' => 'swc',
            'category_code' => $categoryCode,
            'category_name' => 'Reentrancy',
            'severity' => 'high',
            'is_positive' => $isPositive,
        ];
    }

    /**
     * @param  array{manifest: array<string, mixed>, labels: list<array<string, mixed>>, contracts: array<string, string>}  $spec
     */
    private function buildZip(array $spec): string
    {
        $zipPath = storage_path('app/analysis/benchmarks/tmp/fixture-'.uniqid().'.zip');
        File::ensureDirectoryExists(dirname($zipPath));
        $this->filesToCleanUp[] = $zipPath;

        $zip = new ZipArchive();
        $zip->open($zipPath, ZipArchive::CREATE | ZipArchive::OVERWRITE);
        $zip->addFromString('benchmark_manifest.json', json_encode($spec['manifest'], JSON_PRETTY_PRINT));
        $zip->addFromString('labels.json', json_encode($spec['labels'], JSON_PRETTY_PRINT));

        foreach ($spec['contracts'] as $externalId => $source) {
            $zip->addFromString("contracts/{$externalId}/Source.sol", $source);
        }

        $zip->close();

        return $zipPath;
    }
}
