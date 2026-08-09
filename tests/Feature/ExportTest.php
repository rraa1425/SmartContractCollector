<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\DatasetExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers the real /export feature: CSV/JSON built from the `contracts`
 * table, ZIP built from an explicit allow-list of on-disk files (see
 * App\Services\ExportService). Every dataset used here is a throwaway row
 * created against the in-memory SQLite database (RefreshDatabase), and any
 * on-disk fixture folder a test writes under storage/app/datasets/ is
 * always removed in tearDown().
 *
 * This suite never creates, names, or reads a Dataset with id 7 — the real
 * Dataset #7 ("DANNY") lives on disk at storage/app/datasets/dataset_007
 * and must never be touched by tests. createDataset() below defensively
 * skips id 7 if the autoincrement sequence ever lands on it (see its
 * docblock), and test_this_suite_never_uses_the_real_dataset_7() makes the
 * guarantee explicit and self-checking.
 */
class ExportTest extends TestCase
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
    // /export index page
    // ---------------------------------------------------------------

    public function test_the_export_page_loads_successfully(): void
    {
        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee(__('app.page_export_title'));
    }

    public function test_a_ready_completed_dataset_appears_exportable_on_the_index_page(): void
    {
        $dataset = $this->createExportableDataset(name: 'ReadyExportable');

        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee('ReadyExportable');
        $response->assertSee(route('export.csv', $dataset), false);
        $response->assertSee(route('export.json', $dataset), false);
        $response->assertSee(route('export.zip', $dataset), false);
    }

    public function test_a_needs_review_dataset_appears_but_is_not_exportable_on_the_index_page(): void
    {
        $dataset = $this->createExportableDataset(name: 'NeedsReviewRun', reportOverrides: [
            'status' => 'Needs Review',
            'passed' => false,
        ]);

        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee('NeedsReviewRun');
        $response->assertSee(__('app.export_not_available'));
        $response->assertDontSee(route('export.csv', $dataset), false);
    }

    // ---------------------------------------------------------------
    // CSV
    // ---------------------------------------------------------------

    public function test_csv_download_succeeds_for_a_ready_dataset(): void
    {
        $dataset = $this->createExportableDataset(name: 'CsvRun');
        $this->createContract($dataset, address: '0x'.str_repeat('a', 40), name: 'CsvContract');

        $response = $this->get(route('export.csv', $dataset));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
        $response->assertDownload();

        $content = $response->getContent();
        $this->assertStringStartsWith("\xEF\xBB\xBF", $content);
        $this->assertStringContainsString('address,contract_name,category', $content);
        $this->assertStringContainsString('0x'.str_repeat('a', 40), $content);
        $this->assertStringContainsString('CsvContract', $content);
    }

    // ---------------------------------------------------------------
    // JSON
    // ---------------------------------------------------------------

    public function test_json_download_succeeds_for_a_ready_dataset(): void
    {
        $dataset = $this->createExportableDataset(name: 'JsonRun');
        $this->createContract($dataset, address: '0x'.str_repeat('b', 40), name: 'JsonContract');

        $response = $this->get(route('export.json', $dataset));

        $response->assertOk();
        $response->assertHeader('Content-Type', 'application/json');

        $payload = json_decode($response->getContent(), true);

        $this->assertSame($dataset->id, $payload['dataset']['id']);
        $this->assertSame('JsonRun', $payload['dataset']['name']);
        $this->assertCount(1, $payload['contracts']);
        $this->assertSame('0x'.str_repeat('b', 40), $payload['contracts'][0]['address']);
        $this->assertSame('JsonContract', $payload['contracts'][0]['contract_name']);
    }

    // ---------------------------------------------------------------
    // ZIP
    // ---------------------------------------------------------------

    public function test_zip_download_succeeds_for_a_ready_dataset(): void
    {
        $dataset = $this->createExportableDataset(name: 'ZipRun');
        $this->createContract($dataset, address: '0x'.str_repeat('c', 40), name: 'ZipContract');

        $response = $this->get(route('export.zip', $dataset));

        $response->assertOk();
        $response->assertDownload(sprintf('dataset_%03d.zip', $dataset->id));

        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);

        $this->assertNotFalse($zip->locateName('dataset.json'));
        $this->assertNotFalse($zip->locateName('quality_report.json'));
        $this->assertNotFalse($zip->locateName('verification_report.json'));
        $this->assertNotFalse($zip->locateName('contracts.csv'));
        $this->assertNotFalse($zip->locateName('contracts/'.strtolower('0x'.str_repeat('c', 40)).'/sources/Fixture.sol'));

        $csv = $zip->getFromName('contracts.csv');
        $this->assertStringContainsString('ZipContract', $csv);

        $zip->close();
        @unlink($zipPath);
    }

    public function test_zip_does_not_contain_cache_or_state_json(): void
    {
        $dataset = $this->createExportableDataset(name: 'NoLeakZipRun');

        $response = $this->get(route('export.zip', $dataset));
        $response->assertOk();

        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $zip->open($zipPath);

        $names = [];
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $names[] = $zip->getNameIndex($i);
        }

        foreach ($names as $name) {
            $this->assertStringNotContainsString('cache/', $name);
            $this->assertNotSame('state.json', $name);
            $this->assertStringNotContainsString('.env', $name);
        }

        $zip->close();
        @unlink($zipPath);
    }

    public function test_missing_dataset_files_on_disk_returns_a_clear_error_not_a_500(): void
    {
        $dataset = $this->createExportableDataset(name: 'FilesGoneRun');

        // Remove the on-disk output folder entirely after the dataset was
        // already marked completed/Ready — simulates a report that exists
        // in the database's memory of "Ready" but whose files are gone.
        File::deleteDirectory($this->outputPathFor($dataset));

        $response = $this->get(route('export.zip', $dataset));

        $response->assertStatus(403);
    }

    /**
     * CSV/JSON are built entirely from the `contracts` table (see
     * App\Services\ExportService), never from the contracts/ folder on
     * disk — so even if that folder disappears after the dataset was
     * marked Ready, both downloads must still succeed using what is in the
     * database. (Eligibility itself is re-checked from
     * verification_report.json on every request — see the ZIP-specific
     * "files missing" test above for the case where that check itself
     * fails — but the report files here are left intact; only the
     * contracts/ subfolder is removed.)
     */
    public function test_missing_dataset_files_on_disk_does_not_break_csv_or_json(): void
    {
        $dataset = $this->createExportableDataset(name: 'FilesGoneButDbOkRun');
        $this->createContract($dataset, address: '0x'.str_repeat('d', 40), name: 'StillInDb');

        File::deleteDirectory($this->outputPathFor($dataset).'/contracts');

        $csvResponse = $this->get(route('export.csv', $dataset));
        $jsonResponse = $this->get(route('export.json', $dataset));

        $csvResponse->assertOk();
        $csvResponse->assertSee('StillInDb', false);
        $jsonResponse->assertOk();
        $jsonResponse->assertSee('StillInDb', false);
    }

    // ---------------------------------------------------------------
    // Export conditions
    // ---------------------------------------------------------------

    public function test_a_draft_dataset_cannot_be_exported(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $csv = $this->get(route('export.csv', $dataset));
        $json = $this->get(route('export.json', $dataset));
        $zip = $this->get(route('export.zip', $dataset));

        $csv->assertStatus(403);
        $json->assertStatus(403);
        $zip->assertStatus(403);
    }

    public function test_a_collecting_dataset_cannot_be_exported(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COLLECTING, 'started_at' => now()]);

        $response = $this->get(route('export.csv', $dataset));

        $response->assertStatus(403);
    }

    public function test_a_needs_review_dataset_cannot_be_exported_via_direct_download(): void
    {
        $dataset = $this->createExportableDataset(name: 'BlockedReview', reportOverrides: [
            'status' => 'Needs Review',
            'passed' => false,
        ]);

        $csv = $this->get(route('export.csv', $dataset));
        $json = $this->get(route('export.json', $dataset));
        $zip = $this->get(route('export.zip', $dataset));

        $csv->assertStatus(403);
        $json->assertStatus(403);
        $zip->assertStatus(403);
        $this->assertDatabaseCount('dataset_exports', 0);
    }

    public function test_a_dataset_with_no_verification_report_cannot_be_exported(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'completed_at' => now()]);
        // Deliberately no verification_report.json written for this dataset.

        $response = $this->get(route('export.csv', $dataset));

        $response->assertStatus(403);
    }

    // ---------------------------------------------------------------
    // Export log (dataset_exports)
    // ---------------------------------------------------------------

    public function test_a_successful_export_is_recorded_in_the_export_log(): void
    {
        $dataset = $this->createExportableDataset(name: 'LoggedRun');

        $this->get(route('export.csv', $dataset))->assertOk();

        $this->assertDatabaseHas('dataset_exports', [
            'dataset_id' => $dataset->id,
            'format' => 'csv',
            'exported_by' => null,
        ]);
    }

    public function test_a_blocked_export_attempt_is_not_recorded_in_the_export_log(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_DRAFT]);

        $this->get(route('export.csv', $dataset))->assertStatus(403);

        $this->assertDatabaseCount('dataset_exports', 0);
    }

    public function test_an_authenticated_export_records_who_exported_it(): void
    {
        $dataset = $this->createExportableDataset(name: 'AttributedRun');
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);

        $this->actingAs($member)->get(route('export.json', $dataset))->assertOk();

        $this->assertDatabaseHas('dataset_exports', [
            'dataset_id' => $dataset->id,
            'format' => 'json',
            'exported_by' => $member->id,
        ]);
    }

    // ---------------------------------------------------------------
    // Isolation between datasets
    // ---------------------------------------------------------------

    public function test_downloading_one_dataset_does_not_affect_another(): void
    {
        $target = $this->createExportableDataset(name: 'TargetRun');
        $other = $this->createExportableDataset(name: 'OtherRun');
        $this->createContract($target, address: '0x'.str_repeat('1', 40), name: 'TargetContract');
        $this->createContract($other, address: '0x'.str_repeat('2', 40), name: 'OtherContract');

        $response = $this->get(route('export.json', $target));
        $response->assertOk();

        $payload = json_decode($response->getContent(), true);
        $this->assertCount(1, $payload['contracts']);
        $this->assertSame('TargetContract', $payload['contracts'][0]['contract_name']);

        // The other dataset's own files and DB row are untouched.
        $this->assertDirectoryExists($this->outputPathFor($other));
        $this->assertDatabaseHas('datasets', ['id' => $other->id, 'name' => 'OtherRun']);
        $this->assertDatabaseHas('contracts', ['dataset_id' => $other->id, 'contract_name' => 'OtherContract']);
    }

    // ---------------------------------------------------------------
    // Access — current documented role policy (no auth required, same
    // level as /verify and /logs; see App\Http\Controllers\ExportController
    // docblock and docs/PROGRESS_LOG.md entry #44 point 8)
    // ---------------------------------------------------------------

    public function test_guest_can_access_the_export_page_and_download(): void
    {
        $dataset = $this->createExportableDataset(name: 'GuestAccessible');

        $this->get(route('export.index'))->assertOk();
        $this->get(route('export.csv', $dataset))->assertOk();
    }

    public function test_member_can_download_a_csv_export(): void
    {
        $member = User::factory()->create(['role' => User::ROLE_MEMBER]);
        $dataset = $this->createExportableDataset(name: 'MemberRun');

        $this->actingAs($member)->get(route('export.csv', $dataset))->assertOk();
    }

    public function test_viewer_can_download_a_json_export(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER]);
        $dataset = $this->createExportableDataset(name: 'ViewerRun');

        $this->actingAs($viewer)->get(route('export.json', $dataset))->assertOk();
    }

    // ---------------------------------------------------------------
    // Path safety
    // ---------------------------------------------------------------

    /**
     * /export/{dataset}/* uses implicit route-model binding on the numeric
     * primary key only — there is no user-supplied path segment at all, so
     * an id that doesn't correspond to any row must 404 at the routing
     * layer rather than ever reaching file logic.
     */
    public function test_a_nonexistent_dataset_id_returns_404(): void
    {
        $this->get(route('export.csv', ['dataset' => 999999]))->assertStatus(404);
        $this->get(route('export.json', ['dataset' => 999999]))->assertStatus(404);
        $this->get(route('export.zip', ['dataset' => 999999]))->assertStatus(404);
    }

    public function test_export_zip_entries_never_contain_traversal_segments(): void
    {
        $dataset = $this->createExportableDataset(name: 'PathSafeRun');
        $this->createContract($dataset, address: '0x'.str_repeat('e', 40), name: 'PathSafeContract');

        $response = $this->get(route('export.zip', $dataset));
        $response->assertOk();

        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $zip->open($zipPath);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringNotContainsString('..', $zip->getNameIndex($i));
        }

        $zip->close();
        @unlink($zipPath);
    }

    // ---------------------------------------------------------------
    // Explicit safety net around the real Dataset #7
    // ---------------------------------------------------------------

    public function test_this_suite_never_uses_the_real_dataset_7(): void
    {
        $this->assertDatabaseMissing('datasets', ['id' => 7]);

        $dataset = $this->createDataset(['name' => 'not-dataset-7-'.uniqid()]);

        $this->assertNotSame(7, $dataset->id);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Creates a throwaway Dataset row. If the in-memory database's
     * autoincrement ever happens to land on id 7 (it won't in practice,
     * since each test only creates a handful of rows against a freshly
     * reset :memory: database), a filler row is inserted to advance past
     * it — this suite must never write to storage/app/datasets/dataset_007,
     * which is the real Dataset #7 ("DANNY") on disk.
     */
    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Export Test '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 1,
        ], $attributes));

        if ($dataset->id === 7) {
            Dataset::create(['name' => 'filler-'.uniqid(), 'status' => Dataset::STATUS_DRAFT, 'target_count' => 1]);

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

    private function createContract(Dataset $dataset, string $address, string $name): Contract
    {
        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => $name,
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => str_repeat('1', 64),
            'bytecode_hash' => str_repeat('2', 64),
            'verification_status' => 'Ready',
            'source_files' => ['contracts/'.$address.'/sources/Fixture.sol'],
            'bytecode_file' => 'contracts/'.$address.'/bytecode.hex',
            'abi_file' => 'contracts/'.$address.'/abi.json',
            'creation_block' => 12345,
            'creation_tx_hash' => '0x'.str_repeat('3', 64),
            'creator_address' => '0x'.str_repeat('4', 40),
            'collected_at_utc' => now(),
        ]);
    }

    /**
     * Creates a completed Dataset with a full, real on-disk fixture:
     * dataset.json, quality_report.json, verification_report.json (Ready
     * by default), a contracts/ folder with a real dummy .sol/abi/bytecode
     * file (only written when a contract address is supplied via
     * withContractAddress), a cache/ folder, and a state.json — matching
     * exactly what collect_etherscan.py produces for a real run, so the ZIP
     * exclusion rules (no cache/, no state.json) are meaningfully tested.
     */
    private function createExportableDataset(
        string $name,
        array $reportOverrides = [],
        ?string $withContractAddress = null,
    ): Dataset {
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COMPLETED,
            'name' => $name,
            'completed_at' => now(),
            'contracts_count' => 1,
        ]);

        $address = $withContractAddress ?? ('0x'.str_repeat('c', 40));
        $outputPath = $this->outputPathFor($dataset);

        File::ensureDirectoryExists($outputPath.'/contracts/'.$address.'/sources');
        File::put($outputPath.'/contracts/'.$address.'/sources/Fixture.sol', '// fixture contract source');
        File::put($outputPath.'/contracts/'.$address.'/abi.json', '[]');
        File::put($outputPath.'/contracts/'.$address.'/bytecode.hex', '0x00');

        File::ensureDirectoryExists($outputPath.'/cache');
        File::put($outputPath.'/cache/fake-cache-entry.json', '{"cached":true}');
        File::put($outputPath.'/state.json', '{"processed":["'.$address.'"]}');

        File::put($outputPath.'/dataset.json', json_encode([[
            'address' => $address,
            'contract_name' => $name.'Contract',
        ]], JSON_PRETTY_PRINT));

        File::put($outputPath.'/quality_report.json', json_encode([
            'target' => 1,
            'record_count' => 1,
            'passed' => true,
        ], JSON_PRETTY_PRINT));

        $report = array_merge([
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
        ], $reportOverrides);

        File::put($outputPath.'/verification_report.json', json_encode($report, JSON_PRETTY_PRINT));

        return $dataset;
    }
}
