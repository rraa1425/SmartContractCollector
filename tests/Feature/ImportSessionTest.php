<?php

namespace Tests\Feature;

use App\Jobs\ImportDatasetBatchJob;
use App\Jobs\PreviewDatasetImportJob;
use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Models\User;
use App\Support\ImportSessionStoragePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers the batched ZIP import-session feature: ImportSession, Preview,
 * batched imports, resumability, and the unified reports. Every ZIP is
 * built on the fly inside this file (buildZipFile()) — nothing is read
 * from a real user's machine. QUEUE_CONNECTION=sync in phpunit.xml means
 * PreviewDatasetImportJob/ImportDatasetBatchJob run synchronously inline
 * with each request in these tests, so results can be asserted directly
 * after each HTTP call without polling. No test here ever runs Python or
 * collector/collect_etherscan.py, and none references the real Dataset #7
 * or any other real data — every dataset row lives on the in-memory
 * SQLite database (RefreshDatabase), and every on-disk folder a test
 * creates is removed in tearDown().
 */
class ImportSessionTest extends TestCase
{
    use RefreshDatabase;

    private array $createdSessionIds = [];

    private array $createdDatasetIds = [];

    protected function tearDown(): void
    {
        foreach ($this->createdSessionIds as $id) {
            File::deleteDirectory(ImportSessionStoragePath::forId($id));
        }

        foreach ($this->createdDatasetIds as $id) {
            File::deleteDirectory(storage_path('app/datasets/'.sprintf('dataset_%03d', $id)));
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // 1-2. Upload creates only a session; preview works
    // -----------------------------------------------------------------

    public function test_uploading_a_zip_creates_only_an_import_session(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(2), 'Only Session');

        $this->assertDatabaseCount('datasets', 0);
        $this->assertSame(ImportSession::STATUS_READY, $session->status);
    }

    public function test_preview_computes_the_expected_counts(): void
    {
        $files = $this->validContractsFiles(2);
        $files['dataset.json'] = json_encode([
            ['address' => $this->addressFromIndex(1), 'contract_name' => 'One'],
            ['address' => $this->addressFromIndex(1), 'contract_name' => 'DuplicateOfOne'],
            ['address' => 'not-an-address', 'contract_name' => 'Invalid'],
            ['address' => $this->addressFromIndex(2), 'contract_name' => 'Two'],
        ]);

        $session = $this->uploadZip($files, 'Preview Counts');

        // 4 raw records: address 1 (valid, first occurrence), address 1
        // again (duplicate), an invalid address (rejected), address 2
        // (valid) — so 2 of the 4 are genuinely valid/pending, not 1.
        $this->assertSame(4, $session->candidate_contracts_count);
        $this->assertSame(2, $session->valid_contracts_count);
        $this->assertSame(1, $session->duplicate_count);
        $this->assertSame(1, $session->rejected_count);
        $this->assertSame(2, $session->pending_count);
    }

    // -----------------------------------------------------------------
    // 3-4. Entry count vs contract count are genuinely different limits
    // -----------------------------------------------------------------

    public function test_more_than_5000_entries_is_accepted_within_safety_limits(): void
    {
        $files = ['dataset.json' => json_encode([])];

        for ($i = 1; $i <= 5001; $i++) {
            $files["padding/note_{$i}.txt"] = 'x';
        }

        $session = $this->uploadZip($files, 'Many Entries');

        $this->assertSame(ImportSession::STATUS_READY, $session->status);
        $this->assertGreaterThan(5000, $session->total_entries);
    }

    public function test_entry_count_does_not_equal_contract_count(): void
    {
        $files = $this->validContractsFiles(3); // 3 contracts x 3 files + dataset.json = 10 entries

        $session = $this->uploadZip($files, 'Entries Vs Contracts');

        $this->assertSame(3, $session->valid_contracts_count);
        $this->assertNotEquals($session->valid_contracts_count, $session->total_entries);
        $this->assertSame(10, $session->total_entries);
    }

    // -----------------------------------------------------------------
    // 5. 1000 contracts, each with several files, is accepted
    // -----------------------------------------------------------------

    public function test_1000_contracts_each_with_multiple_files_is_accepted(): void
    {
        $files = $this->validContractsFiles(1000);

        $session = $this->uploadZip($files, 'Thousand Contracts');

        $this->assertSame(ImportSession::STATUS_READY, $session->status);
        $this->assertSame(1000, $session->valid_contracts_count);
        // 1000 x (abi.json + bytecode.hex + one .sol) + dataset.json.
        $this->assertSame(3001, $session->total_entries);
    }

    // -----------------------------------------------------------------
    // 6-8. Safety limits actually reject
    // -----------------------------------------------------------------

    public function test_a_zip_with_a_large_total_uncompressed_size_is_rejected(): void
    {
        config(['imports.max_uncompressed_size_bytes' => 1000]);

        $files = $this->validContractsFiles(1);
        $files['contracts/'.$this->addressFromIndex(1).'/sources/Big.sol'] = str_repeat('x', 5000);

        $session = $this->uploadZip($files, 'Too Much Uncompressed');

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    /**
     * A session whose ZIP file vanished from disk (e.g. moved/deleted out
     * from under it) must fail with a distinct "file missing" message —
     * not the misleading "too large" message a naive `! is_file() ||
     * filesize() > max` check would produce for both cases alike. See
     * docs/PROGRESS_LOG.md for the real incident this was found from.
     */
    public function test_a_missing_zip_file_fails_with_a_distinct_message_not_too_large(): void
    {
        $session = ImportSession::create([
            'name' => 'Missing Zip File',
            'original_filename' => 'ghost.zip',
            'zip_sha256' => str_repeat('c', 64),
            'stored_zip_path' => storage_path('app/imports/sessions/session_00999/source.zip'),
            'status' => ImportSession::STATUS_UPLOADED,
        ]);
        $this->createdSessionIds[] = $session->id;

        app(\App\Services\Imports\ImportSessionPreviewService::class)->preview($session);
        $session->refresh();

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertSame(__('app.import_zip_missing'), $session->failure_message);
        $this->assertNotSame(__('app.import_zip_too_large'), $session->failure_message);
    }

    public function test_entry_count_above_the_safety_limit_is_rejected(): void
    {
        config(['imports.max_zip_entries' => 10]);

        $files = $this->validContractsFiles(5); // 16 entries, above the limit of 10

        $session = $this->uploadZip($files, 'Too Many Entries');

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    public function test_a_single_entry_above_the_size_limit_is_rejected(): void
    {
        config(['imports.max_entry_size_bytes' => 100]);

        $files = $this->validContractsFiles(1);
        $files['contracts/'.$this->addressFromIndex(1).'/sources/Big.sol'] = str_repeat('x', 500);

        $session = $this->uploadZip($files, 'Single Entry Too Big');

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    // -----------------------------------------------------------------
    // 9-10. Zip Slip / symlink rejected
    // -----------------------------------------------------------------

    public function test_zip_slip_is_rejected(): void
    {
        $path = $this->buildZipFile([
            'dataset.json' => json_encode([['address' => $this->addressFromIndex(1)]]),
            '../evil.txt' => 'nope',
        ]);
        $upload = new UploadedFile($path, 'slip.zip', 'application/zip', null, true);

        $response = $this->post(route('import-sessions.store'), ['import_name' => 'Slip', 'dataset_zip' => $upload]);
        $response->assertSessionDoesntHaveErrors(); // upload itself always succeeds — failure shows on the session
        $session = ImportSession::query()->where('name', 'Slip')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    public function test_symlink_is_rejected(): void
    {
        $path = $this->buildZipFile(['dataset.json' => json_encode([['address' => $this->addressFromIndex(1)]])]);

        $zip = new ZipArchive();
        $zip->open($path);
        $zip->addFromString('link.txt', '/etc/passwd');
        // S_IFLNK (0120000) | mode 0777, shifted into the high 16 bits of
        // the external attributes field — a real Unix symlink entry.
        $zip->setExternalAttributesName('link.txt', ZipArchive::OPSYS_UNIX, (0120777) << 16);
        $zip->close();

        $upload = new UploadedFile($path, 'symlink.zip', 'application/zip', null, true);
        $this->post(route('import-sessions.store'), ['import_name' => 'Symlink', 'dataset_zip' => $upload]);

        $session = ImportSession::query()->where('name', 'Symlink')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    // -----------------------------------------------------------------
    // 11-13. Deterministic ordering
    // -----------------------------------------------------------------

    public function test_dataset_json_order_is_preserved(): void
    {
        $addressB = $this->addressFromIndex(2);
        $addressA = $this->addressFromIndex(1);
        $addressC = $this->addressFromIndex(3);

        $files = array_merge(
            $this->contractFiles($addressB),
            $this->contractFiles($addressA),
            $this->contractFiles($addressC)
        );
        $files['dataset.json'] = json_encode([
            ['address' => $addressB],
            ['address' => $addressA],
            ['address' => $addressC],
        ]);

        $session = $this->uploadZip($files, 'JSON Order');

        $rows = ImportSessionContract::query()->where('import_session_id', $session->id)->orderBy('sequence_index')->pluck('address');
        $this->assertSame([$addressB, $addressA, $addressC], $rows->all());
    }

    public function test_falls_back_to_csv_when_json_absent(): void
    {
        $addressB = $this->addressFromIndex(2);
        $addressA = $this->addressFromIndex(1);

        $files = array_merge($this->contractFiles($addressB), $this->contractFiles($addressA));
        $files['dataset.csv'] = "address,contract_name\n{$addressB},B\n{$addressA},A\n";

        $session = $this->uploadZip($files, 'CSV Order');

        $rows = ImportSessionContract::query()->where('import_session_id', $session->id)->orderBy('sequence_index')->pluck('address');
        $this->assertSame([$addressB, $addressA], $rows->all());
    }

    public function test_falls_back_to_address_order_when_no_manifest_exists(): void
    {
        $addressB = $this->addressFromIndex(2);
        $addressA = $this->addressFromIndex(1);

        // No dataset.json / dataset.csv at all — only contracts/ folders,
        // added out of address order.
        $files = array_merge($this->contractFiles($addressB), $this->contractFiles($addressA));

        $session = $this->uploadZip($files, 'Address Fallback Order');

        $rows = ImportSessionContract::query()->where('import_session_id', $session->id)->orderBy('sequence_index')->pluck('address');
        $this->assertSame([$addressA, $addressB], $rows->all());
    }

    // -----------------------------------------------------------------
    // 14-15. Duplicates / invalid contracts do not consume batch slots
    // -----------------------------------------------------------------

    public function test_duplicates_do_not_count_toward_the_batch_limit(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $address = $this->addressFromIndex(1);
        $addressTwo = $this->addressFromIndex(2);

        $files = array_merge($this->contractFiles($address), $this->contractFiles($addressTwo));
        $files['dataset.json'] = json_encode([
            ['address' => $address],
            ['address' => $address], // duplicate — must not eat into the 2-slot batch
            ['address' => $addressTwo],
        ]);

        $session = $this->uploadZip($files, 'Duplicate Not Counted');
        $this->startBatch($session);
        $session->refresh();

        // Both real contracts fit in a single batch of size 2, even though
        // 3 rows were classified.
        $this->assertSame(0, $session->pending_count);
        $this->assertSame(2, $session->imported_count);
    }

    public function test_invalid_contracts_do_not_count_toward_the_batch_limit(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $address = $this->addressFromIndex(1);
        $addressTwo = $this->addressFromIndex(2);

        $files = array_merge($this->contractFiles($address), $this->contractFiles($addressTwo));
        $files['dataset.json'] = json_encode([
            ['address' => $address],
            ['address' => 'not-a-real-address'],
            ['address' => $addressTwo],
        ]);

        $session = $this->uploadZip($files, 'Invalid Not Counted');
        $this->startBatch($session);
        $session->refresh();

        $this->assertSame(0, $session->pending_count);
        $this->assertSame(2, $session->imported_count);
    }

    // -----------------------------------------------------------------
    // 16. 1001 valid contracts: 1000 in batch 1, 1 pending
    // -----------------------------------------------------------------

    public function test_1001_valid_contracts_splits_into_batch_of_1000_and_1_pending(): void
    {
        $files = $this->validContractsFiles(1001);

        $session = $this->uploadZip($files, 'Split Batch');
        $this->startBatch($session);
        $session->refresh();

        $this->assertSame(1, $session->pending_count);
        $this->assertSame(1000, $session->imported_count);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->where('import_batch_number', 1)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;
        $this->assertSame(1000, $dataset->contracts_count);
    }

    // -----------------------------------------------------------------
    // 17-18. removed_contracts.json / pending_contracts.json
    // -----------------------------------------------------------------

    public function test_pending_contracts_are_not_in_removed_contracts_json(): void
    {
        config(['imports.max_import_contracts_per_batch' => 1]);

        $files = $this->validContractsFiles(2);
        $session = $this->uploadZip($files, 'Removed Vs Pending');

        $removedPath = ImportSessionStoragePath::forId($session->id).'/removed_contracts.json';
        $removed = json_decode((string) file_get_contents($removedPath), true);

        $this->assertSame([], $removed);
    }

    public function test_pending_contracts_json_is_created(): void
    {
        $files = $this->validContractsFiles(2);
        $session = $this->uploadZip($files, 'Pending File');

        $pendingPath = ImportSessionStoragePath::forId($session->id).'/pending_contracts.json';
        $this->assertFileExists($pendingPath);

        $pending = json_decode((string) file_get_contents($pendingPath), true);
        $this->assertCount(2, $pending);
    }

    // -----------------------------------------------------------------
    // 19-20. Batch 2 creates a second dataset and never repeats batch 1
    // -----------------------------------------------------------------

    public function test_importing_the_next_batch_creates_a_second_dataset(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $files = $this->validContractsFiles(3);
        $session = $this->uploadZip($files, 'Second Batch');

        $this->startBatch($session);
        $this->startBatch($session);
        $session->refresh();

        $this->assertSame(2, $session->batches_count);
        $datasets = Dataset::query()->where('import_session_id', $session->id)->orderBy('import_batch_number')->get();
        $this->createdDatasetIds = array_merge($this->createdDatasetIds, $datasets->pluck('id')->all());

        $this->assertSame(2, $datasets->count());
        $this->assertSame(2, $datasets[0]->contracts_count);
        $this->assertSame(1, $datasets[1]->contracts_count);
    }

    public function test_batch_two_does_not_reimport_batch_one_contracts(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $files = $this->validContractsFiles(3);
        $session = $this->uploadZip($files, 'No Reimport');

        $this->startBatch($session);
        $firstBatchDataset = Dataset::query()->where('import_session_id', $session->id)->where('import_batch_number', 1)->firstOrFail();
        $firstBatchAddresses = $firstBatchDataset->contracts()->pluck('address')->all();

        $this->startBatch($session);
        $secondBatchDataset = Dataset::query()->where('import_session_id', $session->id)->where('import_batch_number', 2)->firstOrFail();
        $secondBatchAddresses = $secondBatchDataset->contracts()->pluck('address')->all();

        $this->createdDatasetIds[] = $firstBatchDataset->id;
        $this->createdDatasetIds[] = $secondBatchDataset->id;

        $this->assertEmpty(array_intersect($firstBatchAddresses, $secondBatchAddresses));
    }

    // -----------------------------------------------------------------
    // 21. Import-all works
    // -----------------------------------------------------------------

    public function test_import_all_batches_works(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $files = $this->validContractsFiles(5);
        $session = $this->uploadZip($files, 'Import All');

        $this->post(route('import-sessions.batches.all', $session));
        $session->refresh();

        $this->assertSame(0, $session->pending_count);
        $this->assertSame(5, $session->imported_count);
        $this->assertSame(ImportSession::STATUS_COMPLETED, $session->status);

        $datasets = Dataset::query()->where('import_session_id', $session->id)->get();
        $this->createdDatasetIds = array_merge($this->createdDatasetIds, $datasets->pluck('id')->all());
        $this->assertSame(3, $datasets->count()); // 2 + 2 + 1
    }

    // -----------------------------------------------------------------
    // 22. A failed/crashed batch can be resumed
    // -----------------------------------------------------------------

    public function test_a_failed_batch_can_be_resumed(): void
    {
        config(['imports.max_import_contracts_per_batch' => 3]);

        $files = $this->validContractsFiles(3);
        $session = $this->uploadZip($files, 'Resume Batch');

        // Simulate a batch that crashed after importing only 1 of its 3
        // contracts: a dataset left in "collecting" (in-progress) with one
        // ImportSessionContract row already marked imported against it, and
        // the other two still pending_next_batch.
        $rows = ImportSessionContract::query()->where('import_session_id', $session->id)->orderBy('sequence_index')->get();

        $inProgressDataset = Dataset::create([
            'name' => $session->name.' - Batch 1',
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'status' => Dataset::STATUS_COLLECTING,
            'import_session_id' => $session->id,
            'import_batch_number' => 1,
            'target_count' => 3,
            'started_at' => now(),
        ]);
        $this->createdDatasetIds[] = $inProgressDataset->id;

        $rows[0]->update([
            'status' => ImportSessionContract::STATUS_IMPORTED,
            'imported_dataset_id' => $inProgressDataset->id,
            'imported_at' => now(),
        ]);
        // Mirror this one contract into the DB/disk as a real prior partial
        // success would have left it.
        \App\Models\Contract::create([
            'dataset_id' => $inProgressDataset->id,
            'address' => $rows[0]->address,
            'contract_name' => 'PartiallyImported',
        ]);

        $this->startBatch($session);

        $inProgressDataset->refresh();
        $this->assertSame(Dataset::STATUS_COMPLETED, $inProgressDataset->status);
        $this->assertSame(3, $inProgressDataset->contracts_count);

        // Still only ONE dataset for batch 1 — the resume did not create a
        // second one.
        $this->assertSame(1, Dataset::query()->where('import_session_id', $session->id)->count());
    }

    // -----------------------------------------------------------------
    // 23. No empty dataset is ever created
    // -----------------------------------------------------------------

    public function test_no_empty_dataset_is_created(): void
    {
        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'No Empty Dataset');

        $this->startBatch($session); // consumes the only pending contract
        $this->startBatch($session); // nothing left — must not create dataset #2

        $datasets = Dataset::query()->where('import_session_id', $session->id)->get();
        $this->createdDatasetIds = array_merge($this->createdDatasetIds, $datasets->pluck('id')->all());

        $this->assertSame(1, $datasets->count());
    }

    // -----------------------------------------------------------------
    // 24. Same address allowed in a different session
    // -----------------------------------------------------------------

    /**
     * Superseded by the global duplicate detection bug fix (see
     * docs/PROGRESS_LOG.md — "duplicate detection is global, not
     * session-local"): an address already imported into a real Dataset by
     * an earlier, unrelated session is now correctly treated as a
     * duplicate the moment a second session's preview reaches it, instead
     * of being re-imported into a second Dataset. This test used to assert
     * the opposite (the bug itself) — it now asserts the fixed behaviour.
     */
    public function test_the_same_address_in_a_different_session_is_now_detected_as_a_global_duplicate(): void
    {
        $address = $this->addressFromIndex(1);
        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'First']]);

        $sessionOne = $this->uploadZip($files, 'Session Alpha');
        $this->startBatch($sessionOne);

        $datasetOne = Dataset::query()->where('import_session_id', $sessionOne->id)->firstOrFail();
        $this->createdDatasetIds[] = $datasetOne->id;
        $this->assertDatabaseHas('contracts', ['dataset_id' => $datasetOne->id, 'address' => $address]);

        $filesTwo = $this->contractFiles($address);
        $filesTwo['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'Second']]);
        $sessionTwo = $this->uploadZip($filesTwo, 'Session Beta');

        // Detected as a duplicate during preview itself — no batch needed.
        $sessionTwo->refresh();
        $this->assertSame(0, $sessionTwo->valid_contracts_count);
        $this->assertSame(1, $sessionTwo->duplicate_count);

        $candidateRow = ImportSessionContract::query()->where('import_session_id', $sessionTwo->id)->firstOrFail();
        $this->assertSame(ImportSessionContract::STATUS_DUPLICATE_ADDRESS, $candidateRow->status);
        $this->assertSame('duplicate_address_in_database', $candidateRow->reason);
        $this->assertNotNull($candidateRow->details);

        // Starting a batch on an all-duplicate session creates nothing —
        // never a second Contract row for the same address, never an
        // empty Dataset.
        $this->startBatch($sessionTwo);
        $this->assertDatabaseCount('datasets', 1);
        $this->assertSame(1, \App\Models\Contract::query()->where('address', $address)->count());
    }

    // -----------------------------------------------------------------
    // 25. The session report is accurate
    // -----------------------------------------------------------------

    public function test_the_session_report_is_accurate(): void
    {
        config(['imports.max_import_contracts_per_batch' => 2]);

        $files = $this->validContractsFiles(3);
        $session = $this->uploadZip($files, 'Report Accuracy');
        $this->startBatch($session);
        $session->refresh();

        $reportPath = ImportSessionStoragePath::forId($session->id).'/import_session_report.json';
        $report = json_decode((string) file_get_contents($reportPath), true);

        $this->assertSame($session->zip_sha256, $report['zip_sha256']);
        $this->assertSame(3, $report['candidate_contracts_count']);
        $this->assertSame(2, $report['imported_count']);
        $this->assertSame(1, $report['pending_count']);
        $this->assertSame(1, $report['batches_count']);
        $this->assertCount(1, $report['datasets']);

        $this->createdDatasetIds[] = Dataset::query()->where('import_session_id', $session->id)->firstOrFail()->id;
    }

    // -----------------------------------------------------------------
    // 26-27. Resulting datasets work with Verify and Export
    // -----------------------------------------------------------------

    public function test_resulting_datasets_work_with_verify(): void
    {
        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'Works With Verify');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->get(route('verify.index'))->assertOk()->assertSee($dataset->name);
        $this->get(route('verify.show', $dataset))->assertOk();
    }

    public function test_resulting_datasets_work_with_export(): void
    {
        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'Works With Export');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->get(route('export.csv', $dataset))->assertOk();
        $this->get(route('export.json', $dataset))->assertOk();
        $this->get(route('export.zip', $dataset))->assertOk();
    }

    // -----------------------------------------------------------------
    // 28-29. Session deletion
    // -----------------------------------------------------------------

    public function test_deleting_a_completed_session_does_not_delete_its_datasets(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'Delete Keeps Datasets');
        $this->startBatch($session);
        $session->refresh();

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->actingAs($admin)->delete(route('admin.import-sessions.destroy', $session))->assertRedirect(route('logs.index'));

        $this->assertDatabaseMissing('import_sessions', ['id' => $session->id]);
        $this->assertDatabaseHas('datasets', ['id' => $dataset->id]);
        $this->assertNull($dataset->fresh()->import_session_id);
    }

    public function test_an_active_session_cannot_be_deleted(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        $session = ImportSession::create([
            'name' => 'Active Session',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('a', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_IMPORTING,
        ]);
        $this->createdSessionIds[] = $session->id;

        $response = $this->actingAs($admin)->delete(route('admin.import-sessions.destroy', $session));

        $response->assertSessionHasErrors('delete');
        $this->assertDatabaseHas('import_sessions', ['id' => $session->id]);
    }

    // -----------------------------------------------------------------
    // 30. Cleanup never escapes storage/app/imports
    // -----------------------------------------------------------------

    public function test_cleanup_never_touches_files_outside_storage_app_imports(): void
    {
        config(['imports.temporary_zip_retention_hours' => 0]);

        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'Cleanup Test');
        $this->startBatch($session);
        $session->update(['completed_at' => now()->subDays(2)]);

        $canary = storage_path('app/canary_outside_imports.txt');
        file_put_contents($canary, 'do-not-delete');

        $this->artisan('imports:cleanup')->assertSuccessful();

        $this->assertFileExists($canary);
        @unlink($canary);

        $this->assertDirectoryDoesNotExist(ImportSessionStoragePath::forId($session->id));

        $dataset = Dataset::query()->where('import_session_id', $session->id)->first();
        if ($dataset) {
            $this->createdDatasetIds[] = $dataset->id;
        }
    }

    // -----------------------------------------------------------------
    // 31-33. Safety / scope
    // -----------------------------------------------------------------

    public function test_no_internal_paths_are_leaked(): void
    {
        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'No Path Leak');

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $response->assertDontSee(storage_path(''), false);
        $response->assertDontSee('C:\\', false);
    }

    public function test_no_python_or_collector_is_used(): void
    {
        // No CollectorService mock, no system_settings, no
        // ETHERSCAN_API_KEY anywhere in this test — if any part of the
        // import-session flow touched CollectorService/Process/Python,
        // this would fail.
        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'No Collector');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->first();
        if ($dataset) {
            $this->createdDatasetIds[] = $dataset->id;
        }

        $this->assertSame(ImportSession::STATUS_COMPLETED, $session->fresh()->status);
    }

    public function test_this_suite_never_references_the_real_dataset_seven(): void
    {
        $this->assertDatabaseCount('datasets', 0);
        $this->assertDatabaseCount('import_sessions', 0);

        $files = $this->validContractsFiles(1);
        $session = $this->uploadZip($files, 'Never Dataset Seven');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertNotSame(7, $dataset->id);
    }

    // -----------------------------------------------------------------
    // Queue-dispatch / stuck-on-uploaded coverage (docs/PROGRESS_LOG.md:
    // a real ZIP upload got stuck on status=uploaded forever because the
    // queue worker had silently stopped — see the fix in
    // App\Console\Commands\CollectorWindowsWorker, the preview_dispatched_at
    // / preview_started_at columns, and Admin\ImportSessionsController::
    // resendPreview()).
    // -----------------------------------------------------------------

    public function test_upload_creates_a_session_with_status_uploaded_before_the_job_runs(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Fake Queue Upload', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Fake Queue Upload')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_UPLOADED, $session->status);
        $this->assertDatabaseCount('datasets', 0);
    }

    public function test_preview_job_is_dispatched_exactly_once(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Dispatch Once', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Dispatch Once')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PreviewDatasetImportJob::class, 1);
        \Illuminate\Support\Facades\Queue::assertPushed(function (\App\Jobs\PreviewDatasetImportJob $job) use ($session) {
            return $job->importSessionId === $session->id;
        });
    }

    public function test_preview_dispatched_at_is_recorded(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Dispatched At', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Dispatched At')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertNotNull($session->preview_dispatched_at);
    }

    public function test_entering_the_job_moves_the_session_past_uploaded_and_records_preview_started_at(): void
    {
        // Real (sync) execution this time — no Queue::fake() — so the job
        // actually runs and preview_started_at gets set as its very first
        // action, before the session can end up anywhere but "uploaded".
        $session = $this->uploadZip($this->validContractsFiles(1), 'Job Entry Moves Status');

        $this->assertNotNull($session->preview_started_at);
        $this->assertNotSame(ImportSession::STATUS_UPLOADED, $session->status);
    }

    public function test_successful_preview_changes_status_to_ready(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(1), 'Preview Success Status');

        $this->assertSame(ImportSession::STATUS_READY, $session->status);
    }

    public function test_failed_preview_changes_status_to_failed(): void
    {
        $session = $this->uploadZip(['quality_report.json' => json_encode(['x' => 1])], 'Preview Failure Status');

        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    /**
     * Real incident (docs/PROGRESS_LOG.md): PreviewDatasetImportJob's very
     * first write (preview_started_at) can itself fail — e.g. a transient
     * "database is locked" — before ImportSessionPreviewService::preview()
     * ever runs its own status=previewing update. When that happens the
     * job still permanently fails (tries=1), but the session's status was
     * still STATUS_UPLOADED at that moment. failed()'s guard used to only
     * match STATUS_PREVIEWING, so the session was left showing "waiting for
     * queue" forever even though the job had already died for good. This
     * proves the widened guard now catches that exact case.
     */
    public function test_preview_job_failed_callback_marks_a_session_still_uploaded_as_failed(): void
    {
        $session = ImportSession::create([
            'name' => 'Crashed Before Previewing',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('a', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_UPLOADED,
        ]);
        $this->createdSessionIds[] = $session->id;

        (new PreviewDatasetImportJob($session->id))->failed(new \RuntimeException('simulated database is locked'));

        $session->refresh();
        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertNotNull($session->failed_at);
        $this->assertSame(__('app.import_session_preview_failed'), $session->failure_message);
    }

    /**
     * Same class of bug as above, on the batch-import job: ImportDatasetBatchJob's
     * own try/catch inside handle() already covers a throw from
     * importNextBatch() unconditionally, so failed() only ever runs for a
     * failure Laravel catches *outside* that try/catch (e.g. a lock error
     * during job reservation, before handle() even starts) — at which point
     * the session's status is still whatever BATCH_STARTABLE_STATUSES value
     * it had before this attempt, not necessarily STATUS_IMPORTING.
     */
    public function test_batch_job_failed_callback_marks_a_ready_session_as_failed(): void
    {
        $session = ImportSession::create([
            'name' => 'Crashed Before Importing (ready)',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('b', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_READY,
        ]);
        $this->createdSessionIds[] = $session->id;

        (new ImportDatasetBatchJob($session->id))->failed(new \RuntimeException('simulated database is locked'));

        $session->refresh();
        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
        $this->assertNotNull($session->failed_at);
        $this->assertSame(__('app.import_batch_failed_generic'), $session->failure_message);
    }

    public function test_batch_job_failed_callback_marks_a_paused_session_as_failed(): void
    {
        $session = ImportSession::create([
            'name' => 'Crashed Before Importing (paused)',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('c', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_PAUSED,
        ]);
        $this->createdSessionIds[] = $session->id;

        (new ImportDatasetBatchJob($session->id))->failed(new \RuntimeException('simulated database is locked'));

        $session->refresh();
        $this->assertSame(ImportSession::STATUS_FAILED, $session->status);
    }

    /**
     * The real root cause behind the incident above: PDO/SQLite's own
     * default busy_timeout is 0, so any second connection writing at the
     * same moment as the queue worker fails immediately instead of
     * waiting briefly for the lock to clear. See config/database.php.
     */
    public function test_sqlite_busy_timeout_is_configured_to_avoid_immediate_lock_errors(): void
    {
        $this->assertGreaterThan(0, (int) config('database.connections.sqlite.busy_timeout'));
    }

    public function test_uploaded_status_shows_as_waiting_for_queue(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Waiting For Queue', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Waiting For Queue')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $response->assertSee(__('app.import_session_phase_queued'));
        // The misleading "preview already started" message must never
        // appear while the job has not actually run yet.
        $response->assertDontSee(__('app.import_session_phase_previewing'));
    }

    public function test_polling_is_enabled_while_uploaded(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Polling Uploaded', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Polling Uploaded')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $response->assertSee("data-session-status=\"uploaded\"", false);
        $response->assertSee("var runningStatuses = ['uploaded', 'previewing', 'importing'];", false);
    }

    public function test_polling_is_enabled_while_previewing(): void
    {
        // A session mid-preview (simulated directly, since real preview
        // resolves synchronously under the testing queue driver).
        $session = ImportSession::create([
            'name' => 'Polling Previewing',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('a', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_PREVIEWING,
        ]);
        $this->createdSessionIds[] = $session->id;

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $response->assertSee("data-session-status=\"previewing\"", false);
    }

    public function test_status_endpoint_never_exposes_the_stored_zip_path(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(1), 'No Path In Status');

        $response = $this->get(route('import-sessions.status', $session));

        $response->assertOk();
        $response->assertJsonMissingPath('stored_zip_path');
        $content = $response->getContent();
        $this->assertStringNotContainsString(storage_path(''), $content);
        $this->assertStringNotContainsString('\\\\', $content);
    }

    public function test_status_endpoint_shows_last_updated(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(1), 'Status Updated At');

        $response = $this->get(route('import-sessions.status', $session));

        $response->assertOk();
        $response->assertJsonStructure(['updated_at']);
        $this->assertNotNull($response->json('updated_at'));
    }

    public function test_import_session_appears_on_the_logs_page_as_soon_as_it_is_uploaded(): void
    {
        \Illuminate\Support\Facades\Queue::fake();

        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Visible In Logs Immediately', 'dataset_zip' => $file]);

        $session = ImportSession::query()->where('name', 'Visible In Logs Immediately')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $response = $this->get(route('logs.index'));

        $response->assertOk();
        $response->assertSee('Visible In Logs Immediately');
        $response->assertSee(__('app.logs_import_sessions_title'));
    }

    public function test_session_does_not_appear_on_verify_before_a_dataset_exists(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(1), 'Not Yet In Verify');

        $response = $this->get(route('verify.index'));

        $response->assertOk();
        $response->assertDontSee('Not Yet In Verify');
    }

    public function test_resulting_dataset_appears_in_verify_with_a_persisted_verification_status_after_batch(): void
    {
        $session = $this->uploadZip($this->validContractsFiles(1), 'In Verify After Batch');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $dataset->id;

        $this->assertNotNull($dataset->fresh()->verification_status);

        $response = $this->get(route('verify.index'));
        $response->assertOk();
        $response->assertSee($dataset->name);
    }

    public function test_admin_can_resend_preview_for_a_stuck_uploaded_session(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        \Illuminate\Support\Facades\Queue::fake();
        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Stuck Session', 'dataset_zip' => $file]);
        $session = ImportSession::query()->where('name', 'Stuck Session')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        $this->assertSame(ImportSession::STATUS_UPLOADED, $session->status);
        \Illuminate\Support\Facades\Queue::fake(); // reset the dispatch counter

        $response = $this->actingAs($admin)->post(route('admin.import-sessions.resend-preview', $session));

        $response->assertRedirect(route('import-sessions.show', $session));
        \Illuminate\Support\Facades\Queue::assertPushed(\App\Jobs\PreviewDatasetImportJob::class, 1);
    }

    public function test_resend_preview_does_not_create_a_new_session_or_reupload(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        \Illuminate\Support\Facades\Queue::fake();
        $file = $this->zipUploadedFile($this->validContractsFiles(1));
        $this->post(route('import-sessions.store'), ['import_name' => 'Same Session Resend', 'dataset_zip' => $file]);
        $session = ImportSession::query()->where('name', 'Same Session Resend')->firstOrFail();
        $this->createdSessionIds[] = $session->id;
        $originalZipPath = $session->stored_zip_path;

        $this->actingAs($admin)->post(route('admin.import-sessions.resend-preview', $session));

        $this->assertDatabaseCount('import_sessions', 1);
        $this->assertSame($originalZipPath, $session->fresh()->stored_zip_path);
        $this->assertFileExists($originalZipPath);
    }

    public function test_a_session_with_already_classified_contracts_cannot_be_resent(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);

        // A real preview already ran (status is "ready", with real rows) —
        // force it back to "uploaded" to simulate a corrupted/unusual state
        // and prove the guard checks for existing rows, not just status.
        $session = $this->uploadZip($this->validContractsFiles(1), 'Already Classified');
        $session->update(['status' => ImportSession::STATUS_UPLOADED]);

        $response = $this->actingAs($admin)->post(route('admin.import-sessions.resend-preview', $session));

        $response->assertSessionHasErrors('resend');
    }

    public function test_both_import_jobs_declare_a_without_overlapping_guard_per_session(): void
    {
        $previewJob = new \App\Jobs\PreviewDatasetImportJob(999);
        $batchJob = new \App\Jobs\ImportDatasetBatchJob(999);

        foreach ([$previewJob, $batchJob] as $job) {
            $middleware = $job->middleware();
            $this->assertNotEmpty($middleware);
            $this->assertInstanceOf(\Illuminate\Queue\Middleware\WithoutOverlapping::class, $middleware[0]);
        }
    }

    public function test_new_log_entries_never_leak_paths_or_secrets(): void
    {
        $captured = [];
        \Illuminate\Support\Facades\Log::listen(function ($event) use (&$captured) {
            $captured[] = $event->message.' '.json_encode($event->context);
        });

        $session = $this->uploadZip($this->validContractsFiles(1), 'No Leaks In Logs');
        $this->startBatch($session);

        $dataset = Dataset::query()->where('import_session_id', $session->id)->first();
        if ($dataset) {
            $this->createdDatasetIds[] = $dataset->id;
        }

        $joined = implode("\n", $captured);
        $this->assertStringNotContainsString(storage_path(''), $joined);
        $this->assertStringNotContainsString('stored_zip_path', $joined);
        $this->assertStringNotContainsString($session->zip_sha256, $joined);
    }

    // -----------------------------------------------------------------
    // Helpers / fixtures
    // -----------------------------------------------------------------

    private function addressFromIndex(int $i): string
    {
        return '0x'.str_pad(dechex($i), 40, '0', STR_PAD_LEFT);
    }

    /**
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
    private function validContractsFiles(int $count): array
    {
        $records = [];
        $files = [];

        for ($i = 1; $i <= $count; $i++) {
            $address = $this->addressFromIndex($i);
            $records[] = ['address' => $address, 'contract_name' => 'Contract'.$i, 'category' => 'token'];
            $files = array_merge($files, $this->contractFiles($address));
        }

        $files['dataset.json'] = json_encode($records);

        return $files;
    }

    private function buildZipFile(array $files): string
    {
        $path = sys_get_temp_dir().'/import_session_test_'.uniqid('', true).'.zip';

        $zip = new ZipArchive();
        $zip->open($path, ZipArchive::CREATE | ZipArchive::OVERWRITE);

        foreach ($files as $entryName => $content) {
            $zip->addFromString($entryName, $content);
        }

        $zip->close();

        return $path;
    }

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
