<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetRelease;
use App\Models\User;
use App\Services\DatasetFingerprintService;
use App\Services\DatasetSchemaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers Phase 1 batch 4: dataset_releases + App\Services\
 * DatasetReleaseService — creating, building (QUEUE_CONNECTION=sync in
 * tests, so the dispatched App\Jobs\BuildDatasetReleaseJob runs inline),
 * downloading, and the delete-lock on a `released` dataset.
 *
 * Every dataset here is a throwaway in-memory row (RefreshDatabase); any
 * on-disk fixture folder is tracked and removed in tearDown(). See
 * ContractMetadataPersistenceTest's docblock for why createDataset() below
 * skips any id already used by a real on-disk dataset folder — releases
 * additionally write under storage/app/releases/, tracked and cleaned up
 * the same way.
 */
class DatasetReleaseTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $pathsToCleanUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        // The test suite runs with CACHE_STORE=array (see phpunit.xml) — an
        // in-process store that persists across every test in this run,
        // unlike RefreshDatabase's per-test transaction rollback. Since
        // App\Jobs\BuildDatasetReleaseJob's WithoutOverlapping lock key is
        // keyed by release id, and this in-memory SQLite database's
        // autoincrement ids restart from 1 each test, a stale lock left
        // over from an earlier test's release with the same id would make
        // this test's build silently no-op. Flushing here (not a
        // production concern — WithoutOverlapping itself is correct)
        // guarantees each test starts with no leftover lock.
        Cache::flush();
    }

    protected function tearDown(): void
    {
        foreach ($this->pathsToCleanUp as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            } elseif (is_file($path)) {
                @unlink($path);
            }
        }

        parent::tearDown();
    }

    public function test_an_admin_can_create_and_build_a_release(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $response = $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), [
            'version' => '1.0.0',
        ]);

        $response->assertRedirect(route('collect.show', $dataset));
        $response->assertSessionHas('status', 'release-build-started');

        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->where('version', '1.0.0')->firstOrFail();
        $this->trackReleasePackage($release);

        $this->assertSame(DatasetRelease::STATUS_RELEASED, $release->status);
        $this->assertNotNull($release->package_path);
        $this->assertNotNull($release->package_sha256);
    }

    public function test_a_member_cannot_create_a_release(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER, 'is_active' => true]);
        $dataset = $this->createReadyDataset();

        $response = $this->actingAs($member)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);

        $response->assertForbidden();
        $this->assertDatabaseMissing('dataset_releases', ['dataset_id' => $dataset->id]);
    }

    public function test_a_viewer_cannot_create_a_release(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true]);
        $dataset = $this->createReadyDataset();

        $response = $this->actingAs($viewer)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);

        $response->assertForbidden();
        $this->assertDatabaseMissing('dataset_releases', ['dataset_id' => $dataset->id]);
    }

    public function test_invalid_semver_is_rejected(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $response = $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0']);

        $response->assertSessionHasErrors('release');
        $this->assertDatabaseMissing('dataset_releases', ['dataset_id' => $dataset->id]);
    }

    public function test_a_duplicate_version_is_rejected(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $first = $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $second = $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);

        $second->assertSessionHasErrors('release');
        $this->assertSame(1, DatasetRelease::query()->where('dataset_id', $dataset->id)->count());
    }

    public function test_the_fingerprint_is_stored_and_matches_the_service(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);

        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $expected = app(DatasetFingerprintService::class)->calculate($dataset);
        $this->assertSame($expected, $release->fingerprint_sha256);
    }

    public function test_the_schema_version_is_stored(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);

        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $this->assertSame(app(DatasetSchemaService::class)->version(), $release->schema_version);
    }

    public function test_the_package_contains_every_required_file(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $zip = new ZipArchive();
        $zip->open(storage_path('app/'.$release->package_path));

        $folder = 'dataset-release-v1.0.0/';
        foreach (['contracts.csv', 'contracts.json', 'datasheet.md', 'quality_report.json', 'verification_report.json', 'release_manifest.json', 'schema.json', 'README.md', 'LICENSE'] as $expectedFile) {
            $this->assertNotFalse($zip->locateName($folder.$expectedFile), "Missing {$expectedFile} in release package.");
        }

        $zip->close();
    }

    public function test_csv_and_json_in_the_package_contain_the_new_metadata_fields(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $zip = new ZipArchive();
        $zip->open(storage_path('app/'.$release->package_path));
        $folder = 'dataset-release-v1.0.0/';

        $csv = $zip->getFromName($folder.'contracts.csv');
        $this->assertStringContainsString('balance_wei', $csv);

        $json = json_decode($zip->getFromName($folder.'contracts.json'), true);
        $this->assertSame('123456789', $json['contracts'][0]['balance_wei']);

        $zip->close();
    }

    public function test_checksums_in_the_manifest_are_correct(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $zip = new ZipArchive();
        $zip->open(storage_path('app/'.$release->package_path));
        $folder = 'dataset-release-v1.0.0/';

        $manifest = json_decode($zip->getFromName($folder.'release_manifest.json'), true);
        $this->assertSame('1.0', $manifest['manifest_version']);
        $this->assertSame($release->fingerprint_sha256, $manifest['fingerprint_sha256']);

        foreach ($manifest['files'] as $fileEntry) {
            $content = $zip->getFromName($folder.$fileEntry['relative_path']);
            $this->assertSame(hash('sha256', $content), $fileEntry['sha256']);
            $this->assertSame(strlen($content), $fileEntry['size_bytes']);
        }

        // The manifest never lists itself (see the write-order note in
        // DatasetReleaseService::writePackageFiles()).
        $this->assertFalse(collect($manifest['files'])->pluck('relative_path')->contains('release_manifest.json'));

        $zip->close();
    }

    public function test_the_package_sha256_matches_the_zip_file(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $this->assertSame(hash_file('sha256', storage_path('app/'.$release->package_path)), $release->package_sha256);
    }

    public function test_zip_entries_never_contain_traversal_segments(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $zip = new ZipArchive();
        $zip->open(storage_path('app/'.$release->package_path));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            $this->assertStringNotContainsString('..', $entry);
            $this->assertStringStartsWith('dataset-release-v1.0.0/', $entry);
        }

        $zip->close();
    }

    public function test_the_package_never_contains_cache_state_or_secrets(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath.'/cache');
        File::put($outputPath.'/cache/entry.json', '{}');
        File::put($outputPath.'/state.json', '{}');

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $zip = new ZipArchive();
        $zip->open(storage_path('app/'.$release->package_path));

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            $this->assertStringNotContainsString('cache/', $entry);
            $this->assertStringNotContainsString('state.json', $entry);
            $this->assertStringNotContainsString('.env', $entry);
        }

        $zip->close();
    }

    public function test_a_released_release_cannot_be_rebuilt_via_retry(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $response = $this->actingAs($admin)->post(route('dataset-releases.retry', $release));

        $response->assertSessionHasErrors('release');
        $this->assertSame(DatasetRelease::STATUS_RELEASED, $release->fresh()->status);
    }

    public function test_a_failed_release_can_be_retried_and_succeeds(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $release = DatasetRelease::create([
            'dataset_id' => $dataset->id,
            'version' => '1.0.0',
            'schema_version' => app(DatasetSchemaService::class)->version(),
            'fingerprint_sha256' => str_repeat('0', 64),
            'status' => DatasetRelease::STATUS_FAILED,
            'contracts_count' => 1,
            'failure_message' => 'simulated failure',
        ]);
        $this->trackReleasePackage($release);

        $response = $this->actingAs($admin)->post(route('dataset-releases.retry', $release));

        $response->assertRedirect(route('collect.show', $dataset));
        $this->assertSame(DatasetRelease::STATUS_RELEASED, $release->fresh()->status);
    }

    public function test_temp_files_are_cleaned_up_after_a_build(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $this->assertDirectoryDoesNotExist(storage_path('app/releases/tmp/release_'.$release->id.'_'.'placeholder'));
        $tmpFiles = glob(storage_path('app/releases/.tmp-*'));
        $this->assertEmpty($tmpFiles);
    }

    public function test_download_works_for_a_released_release(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $response = $this->get(route('dataset-releases.download', $release));

        $response->assertOk();
    }

    public function test_download_404s_for_a_draft_release(): void
    {
        $dataset = $this->createReadyDataset();
        $release = DatasetRelease::create([
            'dataset_id' => $dataset->id,
            'version' => '1.0.0',
            'schema_version' => '1.0.0',
            'fingerprint_sha256' => str_repeat('0', 64),
            'status' => DatasetRelease::STATUS_DRAFT,
            'contracts_count' => 0,
        ]);

        $this->get(route('dataset-releases.download', $release))->assertNotFound();
    }

    public function test_a_dataset_with_a_released_release_cannot_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $this->actingAs($admin)->post(route('dataset-releases.store', $dataset), ['version' => '1.0.0']);
        $release = DatasetRelease::query()->where('dataset_id', $dataset->id)->firstOrFail();
        $this->trackReleasePackage($release);

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
    }

    public function test_a_dataset_without_a_released_release_can_still_be_deleted(): void
    {
        $admin = $this->makeAdmin();
        $dataset = $this->createReadyDataset();

        $response = $this->actingAs($admin)->delete(route('admin.datasets.destroy', $dataset));

        $response->assertSessionHas('status', 'dataset-deleted');
        $this->assertDatabaseMissing('datasets', ['id' => $dataset->id]);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Release Test '.uniqid(),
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

    private function outputPathFor(Dataset $dataset): string
    {
        $path = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $this->pathsToCleanUp[] = $path;

        return $path;
    }

    private function trackReleasePackage(DatasetRelease $release): void
    {
        if ($release->package_path !== null) {
            $this->pathsToCleanUp[] = storage_path('app/'.$release->package_path);
        }
    }

    /**
     * A completed dataset that passes ExportService::isExportable() (a
     * "Ready" verification_report.json on disk) with one contract carrying
     * the Phase-1-batch-1 metadata fields, so package content tests can
     * assert on them.
     */
    private function createReadyDataset(): Dataset
    {
        $dataset = $this->createDataset();
        $address = '0x'.str_repeat('a', 40);
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath.'/contracts/'.$address.'/sources');
        File::put($outputPath.'/contracts/'.$address.'/sources/Fixture.sol', '// fixture');
        File::put($outputPath.'/contracts/'.$address.'/abi.json', '[]');
        File::put($outputPath.'/contracts/'.$address.'/bytecode.hex', '0x00');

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

        Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'category' => 'token',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => str_repeat('1', 64),
            'bytecode_hash' => str_repeat('2', 64),
            'verification_status' => 'Ready',
            'source_files' => ['contracts/'.$address.'/sources/Fixture.sol'],
            'abi_file' => 'contracts/'.$address.'/abi.json',
            'bytecode_file' => 'contracts/'.$address.'/bytecode.hex',
            'creation_block' => 100,
            'creation_tx_hash' => '0x'.str_repeat('3', 64),
            'creator_address' => '0x'.str_repeat('4', 40),
            'collected_at_utc' => now(),
            'balance_wei' => '123456789',
            'transaction_count' => 5,
            'creation_date_utc' => now(),
        ]);

        return $dataset;
    }
}
