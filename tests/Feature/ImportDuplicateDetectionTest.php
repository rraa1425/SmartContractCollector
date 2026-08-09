<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionContract;
use App\Services\Imports\GlobalContractDuplicateIndex;
use App\Support\ImportSessionStoragePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Bug fix (not a new feature — see docs/PROGRESS_LOG.md): re-uploading a
 * ZIP that was already fully imported used to silently create a brand new
 * ImportSession and re-scan/re-classify every contract as if it were new,
 * and duplicate detection only ever compared candidates against each other
 * *within the same ZIP*, never against contracts already collected by any
 * earlier session or a real Etherscan run. This file covers both fixes:
 *
 * Level 1 — whole-file duplicate: a second upload of a ZIP whose SHA-256
 * matches an already-COMPLETED ImportSession must never create a new
 * session/dispatch the Queue/run Preview/run Import.
 *
 * Level 2 — contract-level duplicate: classification must check every
 * candidate's address/source_hash/bytecode_hash against the *entire*
 * `contracts` table, not just the current ZIP, and must do so with a
 * bounded number of bulk queries (never one query per candidate).
 *
 * No real Dataset/ZIP is ever touched — every ZIP here is built on the fly
 * with ZipArchive, same convention as tests/Feature/ImportSessionTest.php.
 */
class ImportDuplicateDetectionTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<int> */
    private array $createdSessionIds = [];

    /** @var list<int> */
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
    // helpers — mirror tests/Feature/ImportSessionTest.php's conventions
    // -----------------------------------------------------------------

    private function addressFromIndex(int $i): string
    {
        return '0x'.str_pad(dechex($i), 40, '0', STR_PAD_LEFT);
    }

    /** @return array<string, string> */
    private function contractFiles(string $address): array
    {
        return [
            "contracts/{$address}/abi.json" => json_encode([['type' => 'function', 'name' => 'x']]),
            "contracts/{$address}/bytecode.hex" => '0x600a',
            "contracts/{$address}/sources/Main.sol" => "contract Main {}\n",
        ];
    }

    private function buildZipFile(array $files): string
    {
        $path = sys_get_temp_dir().'/dup_detect_test_'.uniqid('', true).'.zip';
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
        $this->post(route('import-sessions.store'), [
            'import_name' => $name,
            'dataset_zip' => $upload,
        ]);

        $session = ImportSession::query()->where('name', $name)->latest('id')->firstOrFail();
        $this->createdSessionIds[] = $session->id;

        return $session;
    }

    private function startBatch(ImportSession $session): void
    {
        $this->post(route('import-sessions.batches.next', $session));
    }

    private function importAll(ImportSession $session): void
    {
        $this->post(route('import-sessions.batches.all', $session));
    }

    private function makeExistingCompletedDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Pre-Existing Dataset '.uniqid('', true),
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1,
            'contracts_count' => 1,
        ], $attributes));

        $this->createdDatasetIds[] = $dataset->id;

        return $dataset;
    }

    // -----------------------------------------------------------------
    // Level 1: whole-file duplicate detection
    // -----------------------------------------------------------------

    public function test_uploading_the_same_zip_twice_does_not_create_a_second_session(): void
    {
        $address = $this->addressFromIndex(1);
        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'One']]);

        $sessionOne = $this->uploadZip($files, 'First Upload');
        $this->importAll($sessionOne);
        $sessionOne->refresh();
        $this->assertSame(ImportSession::STATUS_COMPLETED, $sessionOne->status);

        $countBefore = ImportSession::query()->count();

        // Exact same bytes, uploaded again under a different session name —
        // it is the ZIP's own content (its SHA-256), not the chosen name,
        // that must be recognised as already fully imported.
        $upload = $this->zipUploadedFile($files);
        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Second Upload Attempt',
            'dataset_zip' => $upload,
        ]);

        $this->assertSame($countBefore, ImportSession::query()->count());
        $response->assertRedirect(route('collect.index'));
        $response->assertSessionHas('status', 'zip-already-imported');
    }

    public function test_the_already_imported_message_shows_previous_session_details(): void
    {
        $address = $this->addressFromIndex(2);
        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'Two']]);

        $sessionOne = $this->uploadZip($files, 'Original Import');
        $this->importAll($sessionOne);
        $sessionOne->refresh();

        $upload = $this->zipUploadedFile($files);
        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Retry Same File',
            'dataset_zip' => $upload,
        ]);

        $response->assertSessionHas('duplicateSession', function ($payload) use ($sessionOne) {
            return $payload['id'] === $sessionOne->id
                && $payload['imported_count'] === 1
                && $payload['show_url'] === route('import-sessions.show', $sessionOne);
        });

        $page = $this->get(route('collect.index'));
        $page->assertSee(__('app.import_zip_already_imported_message'));
        $page->assertSee('#'.$sessionOne->id, false);
    }

    public function test_a_non_completed_previous_session_with_the_same_hash_does_not_block_a_new_upload(): void
    {
        // A prior attempt that never actually finished (e.g. cancelled
        // before import) must not permanently block re-uploading the same
        // file — only a COMPLETED session counts as "already fully
        // imported".
        $address = $this->addressFromIndex(3);
        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'Three']]);

        $sessionOne = $this->uploadZip($files, 'Cancelled Attempt');
        $this->post(route('import-sessions.cancel', $sessionOne));
        $sessionOne->refresh();
        $this->assertSame(ImportSession::STATUS_CANCELLED, $sessionOne->status);

        $countBefore = ImportSession::query()->count();

        $upload = $this->zipUploadedFile($files);
        $response = $this->post(route('import-sessions.store'), [
            'import_name' => 'Retry After Cancel',
            'dataset_zip' => $upload,
        ]);

        $this->assertSame($countBefore + 1, ImportSession::query()->count());
        $response->assertRedirect();
        $response->assertSessionHas('status', 'session-created-duplicate-zip');
    }

    public function test_force_rescan_by_a_non_admin_is_ignored(): void
    {
        $address = $this->addressFromIndex(4);
        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'Four']]);

        $sessionOne = $this->uploadZip($files, 'Admin Force Base');
        $this->importAll($sessionOne);

        $countBefore = ImportSession::query()->count();

        $upload = $this->zipUploadedFile($files);
        $this->post(route('import-sessions.store'), [
            'import_name' => 'Anonymous Force Attempt',
            'dataset_zip' => $upload,
            'force_rescan' => '1',
        ]);

        // No authenticated admin on this request — force_rescan must be
        // silently ignored, not honoured just because the field was sent.
        $this->assertSame($countBefore, ImportSession::query()->count());
    }

    // -----------------------------------------------------------------
    // Level 2: global contract-level duplicate detection
    // -----------------------------------------------------------------

    public function test_990_existing_contracts_and_10_new_ones_only_imports_the_10_new(): void
    {
        $existingDataset = $this->makeExistingCompletedDataset(['name' => 'Existing Bulk Dataset']);

        $now = now();
        $existingRows = [];
        for ($i = 1; $i <= 990; $i++) {
            $existingRows[] = [
                'dataset_id' => $existingDataset->id,
                'address' => $this->addressFromIndex($i),
                'contract_name' => 'Existing'.$i,
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        Contract::query()->insert($existingRows);

        $records = [];
        $files = [];

        for ($i = 1; $i <= 990; $i++) {
            // Same addresses as the 990 already-existing contracts — no
            // contract file trio needed for these: they are disqualified
            // by the global address check before file checks ever run.
            $records[] = ['address' => $this->addressFromIndex($i), 'contract_name' => 'ReuploadOf'.$i];
        }

        for ($i = 1; $i <= 10; $i++) {
            $newAddress = $this->addressFromIndex(900000 + $i);
            $records[] = ['address' => $newAddress, 'contract_name' => 'BrandNew'.$i];
            $files = array_merge($files, $this->contractFiles($newAddress));
        }

        $files['dataset.json'] = json_encode($records);

        $session = $this->uploadZip($files, 'Mostly Duplicate Zip');
        $session->refresh();

        $this->assertSame(1000, $session->candidate_contracts_count);
        $this->assertSame(10, $session->valid_contracts_count);
        $this->assertSame(990, $session->duplicate_count);
        $this->assertSame(0, $session->rejected_count);

        $this->importAll($session);
        $session->refresh();

        $this->assertSame(10, $session->imported_count);
        $this->assertSame(ImportSession::STATUS_COMPLETED, $session->status);

        $newDataset = Dataset::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->createdDatasetIds[] = $newDataset->id;

        $this->assertSame(10, Contract::query()->where('dataset_id', $newDataset->id)->count());

        // Nothing was ever re-inserted for the 990 already-existing
        // contracts — the global table only grew by the 10 genuinely new
        // ones.
        $this->assertSame(1000, Contract::query()->count());

        for ($i = 1; $i <= 990; $i++) {
            $this->assertSame(
                1,
                Contract::query()->where('address', $this->addressFromIndex($i))->count(),
                'address '.$i.' must still have exactly one contracts row'
            );
        }
    }

    public function test_no_empty_dataset_is_created_when_every_candidate_is_a_global_duplicate(): void
    {
        $existingDataset = $this->makeExistingCompletedDataset();
        $address = $this->addressFromIndex(20);
        Contract::create(['dataset_id' => $existingDataset->id, 'address' => $address]);

        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'AllDuplicate']]);

        $session = $this->uploadZip($files, 'All Duplicate Zip');
        $session->refresh();

        $this->assertSame(0, $session->valid_contracts_count);
        $this->assertSame(1, $session->duplicate_count);

        $this->startBatch($session);
        $session->refresh();

        $this->assertSame(ImportSession::STATUS_COMPLETED, $session->status);
        // Only the pre-existing Dataset — nothing new, empty, was created
        // for this session.
        $this->assertSame(0, Dataset::query()->where('import_session_id', $session->id)->count());
    }

    public function test_source_hash_duplicate_is_detected_even_with_a_different_address(): void
    {
        $existingDataset = $this->makeExistingCompletedDataset();
        Contract::create([
            'dataset_id' => $existingDataset->id,
            'address' => $this->addressFromIndex(30),
            'source_hash' => 'shared-source-hash-value',
            'bytecode_hash' => 'existing-bytecode-value',
        ]);

        $newAddress = $this->addressFromIndex(31); // deliberately different address
        $files = $this->contractFiles($newAddress);
        $files['dataset.json'] = json_encode([[
            'address' => $newAddress,
            'contract_name' => 'DifferentAddressSameSource',
            'source_hash' => 'shared-source-hash-value',
            'bytecode_hash' => 'brand-new-bytecode-value',
        ]]);

        $session = $this->uploadZip($files, 'Source Hash Collision');
        $session->refresh();

        $this->assertSame(0, $session->valid_contracts_count);
        $this->assertSame(1, $session->duplicate_count);

        $row = ImportSessionContract::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->assertSame(ImportSessionContract::STATUS_DUPLICATE_SOURCE_HASH, $row->status);
        $this->assertSame('duplicate_source_hash_in_database', $row->reason);
        $this->assertNotNull($row->details);
    }

    public function test_bytecode_hash_duplicate_is_detected_even_with_a_different_address(): void
    {
        $existingDataset = $this->makeExistingCompletedDataset();
        Contract::create([
            'dataset_id' => $existingDataset->id,
            'address' => $this->addressFromIndex(40),
            'source_hash' => 'existing-source-value',
            'bytecode_hash' => 'shared-bytecode-hash-value',
        ]);

        $newAddress = $this->addressFromIndex(41);
        $files = $this->contractFiles($newAddress);
        $files['dataset.json'] = json_encode([[
            'address' => $newAddress,
            'contract_name' => 'DifferentAddressSameBytecode',
            'source_hash' => 'brand-new-source-value',
            'bytecode_hash' => 'shared-bytecode-hash-value',
        ]]);

        $session = $this->uploadZip($files, 'Bytecode Hash Collision');
        $session->refresh();

        $this->assertSame(0, $session->valid_contracts_count);
        $this->assertSame(1, $session->duplicate_count);

        $row = ImportSessionContract::query()->where('import_session_id', $session->id)->firstOrFail();
        $this->assertSame(ImportSessionContract::STATUS_DUPLICATE_BYTECODE_HASH, $row->status);
        $this->assertSame('duplicate_bytecode_hash_in_database', $row->reason);
    }

    public function test_removed_contracts_report_shows_the_existing_dataset_source(): void
    {
        $existingDataset = $this->makeExistingCompletedDataset([
            'name' => 'gooooo',
            'import_batch_number' => 1,
        ]);
        $address = $this->addressFromIndex(60);
        Contract::create(['dataset_id' => $existingDataset->id, 'address' => $address]);

        $files = $this->contractFiles($address);
        $files['dataset.json'] = json_encode([['address' => $address, 'contract_name' => 'ShowSource']]);

        $session = $this->uploadZip($files, 'Source Description Check');

        $reportPath = ImportSessionStoragePath::forId($session->id).'/removed_contracts.json';
        $this->assertFileExists($reportPath);

        $decoded = json_decode(File::get($reportPath), true);
        $this->assertIsArray($decoded);
        $this->assertCount(1, $decoded);
        $this->assertSame($existingDataset->id, $decoded[0]['existing_dataset_id']);
        $this->assertSame('gooooo', $decoded[0]['existing_dataset_name']);
        $this->assertSame(1, $decoded[0]['existing_batch_number']);
        $this->assertStringContainsString((string) $existingDataset->id, $decoded[0]['source_description']);
        $this->assertStringContainsString('gooooo', $decoded[0]['source_description']);

        // Never a raw filesystem path in a report the UI/user can read.
        $this->assertStringNotContainsString(storage_path(''), File::get($reportPath));
    }

    // -----------------------------------------------------------------
    // Performance: bounded query count regardless of table size
    // -----------------------------------------------------------------

    public function test_global_duplicate_index_uses_a_bounded_number_of_queries(): void
    {
        $dataset = $this->makeExistingCompletedDataset();

        $now = now();
        $rows = [];
        for ($i = 1; $i <= 50; $i++) {
            $rows[] = [
                'dataset_id' => $dataset->id,
                'address' => $this->addressFromIndex($i),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        Contract::query()->insert($rows);

        DB::enableQueryLog();
        $index = app(GlobalContractDuplicateIndex::class)->build();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // One chunked SELECT for 50 rows (well under the 2000-row chunk
        // size) — never one query per contract.
        $this->assertLessThanOrEqual(2, count($queries));
        $this->assertCount(50, $index['by_address']);
    }

    public function test_global_duplicate_index_scales_across_chunk_boundaries_with_few_queries(): void
    {
        $dataset = $this->makeExistingCompletedDataset();

        $now = now();
        $rows = [];
        for ($i = 1; $i <= 2500; $i++) {
            $rows[] = [
                'dataset_id' => $dataset->id,
                'address' => $this->addressFromIndex($i),
                'created_at' => $now,
                'updated_at' => $now,
            ];
        }
        foreach (array_chunk($rows, 500) as $chunk) {
            Contract::query()->insert($chunk);
        }

        DB::enableQueryLog();
        $index = app(GlobalContractDuplicateIndex::class)->build();
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // 2500 rows over a 2000-row chunk size is exactly 2 SELECT pages —
        // still nowhere near "one query per contract".
        $this->assertLessThanOrEqual(3, count($queries));
        $this->assertCount(2500, $index['by_address']);
    }
}
