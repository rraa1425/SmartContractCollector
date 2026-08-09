<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\ImportSession;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers the end-to-end "ZIP -> working Dataset" outcome of importing a
 * previously-collected Dataset from a ZIP upload, now exclusively through
 * the ImportSession + batch flow (App\Services\Imports\*,
 * App\Http\Controllers\ImportSessionController) — the single official path
 * since the batched-import migration (see docs/PROGRESS_LOG.md). The old
 * synchronous single-shot DatasetZipImportService/DatasetZipImportController
 * no longer exist; there is no other way to import a ZIP. See
 * tests/Feature/ImportSessionTest.php for the deep mechanics (preview
 * classification, batching, resumability, reports) — this file focuses on
 * "does an uploaded ZIP end up as a real, working Dataset". Every ZIP is
 * built on the fly (buildZipFile()) — nothing is read from a real user's
 * machine — and every row lives on the in-memory SQLite database
 * (RefreshDatabase), so no test here can touch the real Dataset #7 or any
 * other real data.
 */
class ImportDatasetZipTest extends TestCase
{
    use RefreshDatabase;

    private array $createdSessionIds = [];

    private array $createdDatasetIds = [];

    protected function tearDown(): void
    {
        foreach ($this->createdSessionIds as $id) {
            File::deleteDirectory(\App\Support\ImportSessionStoragePath::forId($id));
        }

        foreach ($this->createdDatasetIds as $id) {
            File::deleteDirectory(storage_path('app/datasets/'.sprintf('dataset_%03d', $id)));
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // 1. A valid ZIP is imported (upload -> preview -> batch import)
    // -----------------------------------------------------------------

    public function test_a_valid_zip_is_imported(): void
    {
        $session = $this->uploadZip($this->validDatasetFiles(), 'Imported Dataset One');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertSame(Dataset::STATUS_COMPLETED, $dataset->status);
        $this->assertSame(2, $dataset->contracts_count);
        $this->assertSame(2, $dataset->accepted_count);
        $this->assertSame('Ready', $dataset->verification_status);
        $this->assertDatabaseCount('contracts', 2);
    }

    // -----------------------------------------------------------------
    // 2. A corrupt ZIP is rejected — surfaces on the session, not the
    // upload HTTP response, since preview runs as a background job.
    // -----------------------------------------------------------------

    public function test_a_corrupt_zip_is_rejected(): void
    {
        $file = UploadedFile::fake()->create('corrupt.zip', 5);

        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Should Not Exist',
            'dataset_zip' => $file,
        ]);

        $response->assertSessionDoesntHaveErrors();
        $session = ImportSession::query()->where('name', 'Should Not Exist')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertDatabaseCount('datasets', 0);
    }

    // -----------------------------------------------------------------
    // 3. Zip Slip is rejected
    // -----------------------------------------------------------------

    public function test_zip_slip_traversal_entry_is_rejected(): void
    {
        $path = $this->buildZipFile([
            'dataset.json' => json_encode([
                ['address' => '0x'.str_repeat('c3', 20), 'contract_name' => 'Evil'],
            ]),
            '../evil_outside.txt' => 'should never be extracted',
        ]);
        $file = new UploadedFile($path, 'traversal.zip', 'application/zip', null, true);

        $this->post(route('import-sessions.store'), [
            'import_name' => 'Traversal Attempt',
            'dataset_zip' => $file,
        ]);

        $session = ImportSession::query()->where('name', 'Traversal Attempt')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertDatabaseCount('datasets', 0);
        $this->assertFileDoesNotExist(storage_path('app/evil_outside.txt'));
        $this->assertFileDoesNotExist(dirname(storage_path('app')).'/evil_outside.txt');
    }

    // -----------------------------------------------------------------
    // 4. dataset.json is used (and preferred over dataset.csv)
    // -----------------------------------------------------------------

    public function test_dataset_json_is_used_and_preferred_over_csv(): void
    {
        $addressJson = '0x'.str_repeat('d4', 20);
        $addressCsv = '0x'.str_repeat('e5', 20);

        $files = array_merge($this->contractFiles($addressJson), $this->contractFiles($addressCsv));
        $files['dataset.json'] = json_encode([['address' => $addressJson, 'contract_name' => 'FromJson']]);
        $files['dataset.csv'] = "address,contract_name\n{$addressCsv},FromCsv\n";

        $session = $this->uploadZip($files, 'JSON Preferred');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertDatabaseHas('contracts', ['dataset_id' => $dataset->id, 'address' => $addressJson]);
        $this->assertDatabaseMissing('contracts', ['dataset_id' => $dataset->id, 'address' => $addressCsv]);
    }

    // -----------------------------------------------------------------
    // 5. dataset.csv is used when dataset.json is absent
    // -----------------------------------------------------------------

    public function test_dataset_csv_is_used_when_json_is_absent(): void
    {
        $address = '0x'.str_repeat('f6', 20);

        $files = $this->contractFiles($address);
        $files['dataset.csv'] = "address,contract_name,category\n{$address},CsvOnly,token\n";

        $session = $this->uploadZip($files, 'CSV Only');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertDatabaseHas('contracts', [
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'CsvOnly',
        ]);
    }

    // -----------------------------------------------------------------
    // 6. Neither dataset.json nor dataset.csv, and no contracts/ folder
    // either — rejected
    // -----------------------------------------------------------------

    public function test_missing_dataset_json_and_csv_is_rejected(): void
    {
        $session = $this->uploadZip(['quality_report.json' => json_encode(['record_count' => 0])], 'No Dataset File');

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertDatabaseCount('datasets', 0);
    }

    // -----------------------------------------------------------------
    // 7. quality_report.json present — irrelevant: App\Services\
    // QualityReportService is the single writer of the *final*
    // quality_report.json (Phase 1 batch 2 — see docs/PROGRESS_LOG.md),
    // so any pre-existing report shipped inside the ZIP is always
    // overwritten with the real, DB-derived, schema-versioned report once
    // the batch import completes — never read as a "hint".
    // -----------------------------------------------------------------

    public function test_import_uses_an_existing_quality_report_as_a_hint(): void
    {
        $files = $this->validDatasetFiles();
        $files['quality_report.json'] = json_encode([
            'record_count' => 999, // deliberately stale — must be overwritten
            'generated_at_utc' => '2020-01-01T00:00:00Z',
        ]);

        $session = $this->uploadZip($files, 'With Quality Report');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $qualityPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id).'/quality_report.json');
        $this->assertFileExists($qualityPath);

        $quality = json_decode((string) file_get_contents($qualityPath), true);
        $this->assertSame('1.0', $quality['schema_version']);
        $this->assertSame(2, $quality['contracts']['total']);
    }

    // -----------------------------------------------------------------
    // 8. quality_report.json absent — the unified report is generated
    // regardless (App\Services\QualityReportService, built from the
    // `contracts` table — never dependent on a report shipped in the ZIP)
    // -----------------------------------------------------------------

    public function test_import_generates_a_quality_report_when_none_exists(): void
    {
        $session = $this->uploadZip($this->validDatasetFiles(), 'Without Quality Report');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $qualityPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id).'/quality_report.json');
        $this->assertFileExists($qualityPath);

        $quality = json_decode((string) file_get_contents($qualityPath), true);
        $this->assertSame('1.0', $quality['schema_version']);
        $this->assertSame(2, $quality['contracts']['total']);
    }

    // -----------------------------------------------------------------
    // 9. Duplicate contracts within the same ZIP are not duplicated
    // -----------------------------------------------------------------

    public function test_duplicate_contracts_in_the_same_zip_are_not_duplicated(): void
    {
        $address = '0x'.str_repeat('a7', 20);

        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([
            ['address' => $address, 'contract_name' => 'First'],
            ['address' => strtoupper($address), 'contract_name' => 'SecondSameAddressDifferentCase'],
        ]);

        $session = $this->uploadZip($files, 'Duplicate Within Zip');

        $this->assertSame(1, $session->duplicate_count);

        $this->startBatch($session);
        $session->refresh();

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertDatabaseCount('contracts', 1);
    }

    /**
     * The same address in a *different* session/dataset is allowed —
     * importing it again must not be blocked by the first import.
     */
    /**
     * Superseded by the global duplicate detection bug fix (see
     * docs/PROGRESS_LOG.md): a contract address already imported by an
     * earlier, unrelated ImportSession is now correctly detected as a
     * duplicate the moment a second session's preview reaches it, instead
     * of silently being imported a second time into a different Dataset.
     * This test used to assert the old (buggy) behaviour — it now asserts
     * the fixed one.
     */
    public function test_the_same_address_across_different_sessions_is_now_a_global_duplicate(): void
    {
        $address = '0x'.str_repeat('b8', 20);
        $recordFor = fn (string $name) => json_encode([['address' => $address, 'contract_name' => $name]]);
        $baseFiles = $this->contractFiles($address);

        $sessionAlpha = $this->uploadZip(array_merge($baseFiles, ['dataset.json' => $recordFor('Alpha')]), 'Import Alpha');
        $this->startBatch($sessionAlpha);

        $alpha = Dataset::query()->where('import_session_id', $sessionAlpha->id)->firstOrFail();
        $this->createdDatasetIds[] = $alpha->id;
        $this->assertDatabaseHas('contracts', ['dataset_id' => $alpha->id, 'address' => $address]);

        $sessionBeta = $this->uploadZip(array_merge($baseFiles, ['dataset.json' => $recordFor('Beta')]), 'Import Beta');
        $sessionBeta->refresh();

        $this->assertSame(0, $sessionBeta->valid_contracts_count);
        $this->assertSame(1, $sessionBeta->duplicate_count);

        $this->startBatch($sessionBeta);

        // No second Dataset, no second `contracts` row for the address.
        $this->assertDatabaseCount('datasets', 1);
        $this->assertSame(1, \App\Models\Contract::query()->where('address', $address)->count());
    }

    // -----------------------------------------------------------------
    // 10. An oversized ZIP is rejected
    // -----------------------------------------------------------------

    public function test_a_zip_larger_than_the_configured_limit_is_rejected(): void
    {
        // Small enough that the upload's own file-size validation rule
        // (max: KB, derived from this same config value) already rejects
        // it before an ImportSession row is even created — the archive
        // never reaches DatasetZipInspector at all in this case.
        config(['imports.max_zip_size_bytes' => 200]);

        $files = $this->validDatasetFiles();
        $files['contracts/'.'0x'.str_repeat('a1', 20).'/sources/Padding.sol'] = str_repeat('x', 5000);
        $file = $this->zipUploadedFile($files);

        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Too Big',
            'dataset_zip' => $file,
        ]);

        $response->assertSessionHasErrors('dataset_zip');
        $this->assertDatabaseCount('import_sessions', 0);
        $this->assertDatabaseCount('datasets', 0);
    }

    // -----------------------------------------------------------------
    // 11. An empty dataset.json (zero records) previews fine but never
    // produces an empty Dataset — the universal "no empty Dataset" rule.
    // -----------------------------------------------------------------

    public function test_an_empty_dataset_json_previews_with_zero_pending_and_creates_no_dataset(): void
    {
        $session = $this->uploadZip(['dataset.json' => json_encode([])], 'Empty Dataset');

        $this->assertSame(ImportSession::STATUS_READY, $session->status);
        $this->assertSame(0, $session->pending_count);

        $this->startBatch($session);

        $this->assertDatabaseCount('datasets', 0);
        $this->assertSame(ImportSession::STATUS_COMPLETED, $session->fresh()->status);
    }

    // -----------------------------------------------------------------
    // 12. Upload redirects to the session/Preview page — never straight
    // to results before a Preview has even happened.
    // -----------------------------------------------------------------

    public function test_a_successful_upload_redirects_to_the_session_preview_page_not_results(): void
    {
        $file = $this->zipUploadedFile($this->validDatasetFiles());

        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Redirect Check',
            'dataset_zip' => $file,
        ]);

        $session = ImportSession::query()->where('name', 'Redirect Check')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        // Must land on the session/Preview page — never straight to
        // results.index before a Preview has even happened.
        $response->assertRedirect(route('import-sessions.show', $session));
    }

    // -----------------------------------------------------------------
    // 13. Export works after import, exactly like a collected dataset
    // -----------------------------------------------------------------

    public function test_export_works_after_import(): void
    {
        $session = $this->uploadZip($this->validDatasetFiles(), 'Exportable Import');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->get(route('export.csv', $dataset))->assertOk();
        $this->get(route('export.json', $dataset))->assertOk();
        $this->get(route('export.zip', $dataset))->assertOk();
    }

    // -----------------------------------------------------------------
    // 14. The verification page works after import
    // -----------------------------------------------------------------

    public function test_verify_page_works_after_import(): void
    {
        $session = $this->uploadZip($this->validDatasetFiles(), 'Verifiable Import');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->get(route('verify.index'))->assertOk()->assertSee($dataset->name);
        $this->get(route('verify.show', $dataset))->assertOk();
    }

    // -----------------------------------------------------------------
    // No shell/exec/python/Collector is ever used — no CollectorService
    // mock exists anywhere in this file, and importing still succeeds.
    // -----------------------------------------------------------------

    public function test_import_never_requires_collector_to_be_configured(): void
    {
        $session = $this->uploadZip($this->validDatasetFiles(), 'No Collector Needed');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertSame(Dataset::STATUS_COMPLETED, $dataset->status);
    }

    // -----------------------------------------------------------------
    // Real Dataset #7 is never touched
    // -----------------------------------------------------------------

    public function test_this_suite_never_references_the_real_dataset_seven(): void
    {
        $this->assertDatabaseCount('datasets', 0);

        $session = $this->uploadZip($this->validDatasetFiles(), 'Never Dataset Seven');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertNotSame(7, $dataset->id);
    }

    // -----------------------------------------------------------------
    // Helpers / fixtures
    // -----------------------------------------------------------------

    /**
     * Minimal complete contract files (abi.json + bytecode.hex + one .sol
     * source) for a single address — the new preview classifier
     * (App\Services\Imports\ImportSessionClassifier) rejects a candidate
     * missing any of these as missing_solidity / invalid_or_missing_abi /
     * invalid_or_missing_bytecode, so any fixture that expects a contract
     * to actually be accepted needs these, not just a dataset.json/csv row.
     *
     * @return array<string, string>
     */
    private function contractFiles(string $address): array
    {
        return [
            "contracts/{$address}/abi.json" => json_encode([['type' => 'function', 'name' => 'x']]),
            "contracts/{$address}/bytecode.hex" => '0x600a',
            "contracts/{$address}/sources/Main.sol" => "contract Main {}\n",
        ];
    }

    /**
     * @return array<string, string>
     */
    private function validDatasetFiles(): array
    {
        $addressA = '0x'.str_repeat('a1', 20);
        $addressB = '0x'.str_repeat('b2', 20);

        $records = [
            [
                'address' => $addressA,
                'contract_name' => 'TokenA',
                'category' => 'token',
                'network' => 'Ethereum Mainnet',
                'compiler_version' => 'v0.8.20+commit.a1b79de6',
                'license' => 'MIT',
                'source_hash' => 'hash-a',
                'bytecode_hash' => 'bytecode-a',
            ],
            [
                'address' => $addressB,
                'contract_name' => 'TokenB',
                'category' => 'defi',
                'network' => 'Ethereum Mainnet',
                'compiler_version' => 'v0.8.20+commit.a1b79de6',
                'license' => 'MIT',
                'source_hash' => 'hash-b',
                'bytecode_hash' => 'bytecode-b',
            ],
        ];

        return [
            'dataset.json' => json_encode($records),
            "contracts/{$addressA}/abi.json" => json_encode([['type' => 'function', 'name' => 'transfer']]),
            "contracts/{$addressA}/bytecode.hex" => '0x6080604052',
            "contracts/{$addressA}/sources/TokenA.sol" => "// SPDX-License-Identifier: MIT\ncontract TokenA {}\n",
            "contracts/{$addressB}/abi.json" => json_encode([['type' => 'function', 'name' => 'swap']]),
            "contracts/{$addressB}/bytecode.hex" => '0x6081604052',
            "contracts/{$addressB}/sources/TokenB.sol" => "// SPDX-License-Identifier: MIT\ncontract TokenB {}\n",
        ];
    }

    /**
     * Builds a real ZIP file on disk from an entry-name => content map and
     * returns its path — including deliberately unsafe entries for the Zip
     * Slip test — entirely generated in-memory by this test file.
     *
     * @param  array<string, string>  $files
     */
    private function buildZipFile(array $files): string
    {
        $path = sys_get_temp_dir().'/import_test_'.uniqid('', true).'.zip';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $entryName => $content) {
            $zip->addFromString($entryName, $content);
        }

        $zip->close();

        return $path;
    }

    /**
     * @param  array<string, string>  $files
     */
    private function zipUploadedFile(array $files, string $displayName = 'dataset.zip'): UploadedFile
    {
        return new UploadedFile($this->buildZipFile($files), $displayName, 'application/zip', null, true);
    }

    private function uploadZip(array $files, string $name): ImportSession
    {
        $upload = $this->zipUploadedFile($files);

        $this->post(route('import-sessions.store'), ['import_name' => $name, 'dataset_zip' => $upload]);

        $session = ImportSession::query()->where('name', $name)->latest('id')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        return $session;
    }

    private function startBatch(ImportSession $session): void
    {
        $this->post(route('import-sessions.batches.next', $session));
    }
}
