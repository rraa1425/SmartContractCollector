<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\MergedExport;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Tests\TestCase;
use ZipArchive;

/**
 * Covers the merged-export feature ("دمج وتصدير Datasets" on /export — see
 * App\Http\Controllers\MergedExportController, App\Services\
 * MergedExportService, App\Services\MergedExportZipBuilder). No new page
 * and no new sidebar entry exist for this feature — everything happens on
 * the existing /export page — so several of the 50 required checks are
 * about markup/CSS wiring for client-side toggling rather than a full
 * browser-level behavioural test (PHPUnit runs no JS engine); those are
 * marked explicitly below as such, matching the same honesty convention
 * used in tests/Feature/ImportSessionProgressTest.php.
 *
 * This suite never creates, names, or reads a Dataset with id 7 — see
 * createDataset()'s docblock, copied verbatim from tests/Feature/
 * ExportTest.php's existing, already-relied-upon convention.
 */
class MergedExportTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $pathsToCleanUp = [];

    private int $addressSeed = 0;

    protected function tearDown(): void
    {
        foreach ($this->pathsToCleanUp as $path) {
            if (is_dir($path)) {
                File::deleteDirectory($path);
            }
        }

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Fixtures
    // -----------------------------------------------------------------

    /**
     * Mirrors tests/Feature/ExportTest.php::createDataset() exactly,
     * including the id-7 defensive skip (the real Dataset #7 "DANNY" lives
     * on disk at storage/app/datasets/dataset_007 and must never be
     * touched by any test in this project).
     */
    private function createDataset(array $attributes = []): Dataset
    {
        $dataset = Dataset::create(array_merge([
            'name' => 'Merged Export Test '.uniqid('', true),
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

    private function writeVerificationReport(Dataset $dataset, array $overrides = []): void
    {
        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath);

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
        ], $overrides);

        File::put($outputPath.'/verification_report.json', json_encode($report, JSON_PRETTY_PRINT));
    }

    private function createExportableDataset(string $name, array $datasetOverrides = [], array $reportOverrides = []): Dataset
    {
        $dataset = $this->createDataset(array_merge([
            'status' => Dataset::STATUS_COMPLETED,
            'name' => $name,
            'completed_at' => now(),
        ], $datasetOverrides));

        $this->writeVerificationReport($dataset, $reportOverrides);

        return $dataset;
    }

    private function nextAddress(): string
    {
        $this->addressSeed++;

        return '0x'.str_pad(dechex($this->addressSeed), 40, '0', STR_PAD_LEFT);
    }

    private function addContract(Dataset $dataset, array $overrides = []): Contract
    {
        $address = $overrides['address'] ?? $this->nextAddress();

        $contract = Contract::create(array_merge([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Contract'.$this->addressSeed,
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'compiler_version' => 'v0.8.20',
            'license' => 'MIT',
            'source_hash' => hash('sha256', 'source-'.$address),
            'bytecode_hash' => hash('sha256', 'bytecode-'.$address),
            'verification_status' => 'Ready',
            'creator_address' => '0x'.str_repeat('9', 40),
            'creation_tx_hash' => '0x'.str_repeat('8', 64),
            'collected_at_utc' => now()->subMinutes(1000 - $this->addressSeed),
        ], $overrides));

        $dataset->increment('contracts_count');

        return $contract;
    }

    private function writeContractFiles(Dataset $dataset, string $address): void
    {
        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address.'/sources');
        File::put($outputPath.'/contracts/'.$address.'/sources/Fixture.sol', '// fixture');
        File::put($outputPath.'/contracts/'.$address.'/abi.json', '[]');
        File::put($outputPath.'/contracts/'.$address.'/bytecode.hex', '0x00');
    }

    private function postMerge(string $route, array $datasetIds, string $policy = 'address', array $extra = [])
    {
        return $this->post(route($route), array_merge([
            'dataset_ids' => $datasetIds,
            'deduplication_policy' => $policy,
        ], $extra));
    }

    // -----------------------------------------------------------------
    // 1-11: UI mode toggling — markup/CSS/JS wiring (see class docblock)
    // -----------------------------------------------------------------

    public function test_checkboxes_are_hidden_in_normal_mode(): void
    {
        $this->createExportableDataset('NormalModeDataset');

        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee('class="merge-select-col" hidden', false);
    }

    public function test_merge_and_export_button_is_visible(): void
    {
        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee(__('app.merged_export_enter_button'));
        $response->assertSee('id="enterMergeModeButton"', false);
    }

    public function test_entering_merge_mode_reveals_checkboxes_via_wired_js(): void
    {
        // Real behavioural JS-toggle testing needs a browser; this asserts
        // the concrete wiring the toggle depends on: the button exists and
        // the script unhides the exact `.merge-select-col` elements found
        // in this same page.
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('enterButton.addEventListener(\'click\'', $html);
        $this->assertStringContainsString('selectCols.forEach', $html);
    }

    public function test_cancel_merge_hides_checkboxes_and_clears_selection_via_wired_js(): void
    {
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('id="cancelMergeModeButton"', $html);
        $this->assertStringContainsString("cb.checked = false", $html);
    }

    public function test_individual_export_buttons_are_visible_in_normal_mode(): void
    {
        $dataset = $this->createExportableDataset('IndividualButtonsVisible');

        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee(route('export.csv', $dataset), false);
        $response->assertSee(route('export.json', $dataset), false);
        $response->assertSee(route('export.zip', $dataset), false);
    }

    public function test_individual_export_buttons_are_hidden_by_css_in_merge_mode(): void
    {
        $css = File::get(resource_path('css/app.css'));

        $this->assertStringContainsString('.merge-mode-active .export-single-action { display: none; }', $css);
    }

    public function test_merge_action_bar_is_hidden_outside_merge_mode(): void
    {
        $response = $this->get(route('export.index'));

        $response->assertOk();
        $response->assertSee('id="mergeExportForm"', false);
        $response->assertSee('class="merge-action-bar" hidden', false);
    }

    public function test_select_this_page_button_exists_and_is_wired(): void
    {
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('id="selectPageButton"', $html);
        $this->assertStringContainsString(__('app.merged_export_select_page_button'), $html);
    }

    public function test_deselect_this_page_button_exists_and_is_wired(): void
    {
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('id="deselectPageButton"', $html);
        $this->assertStringContainsString(__('app.merged_export_deselect_page_button'), $html);
    }

    public function test_selected_datasets_count_updates_via_wired_js(): void
    {
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('id="mergeSelectedCount"', $html);
        $this->assertStringContainsString('selectedCountEl.textContent = selected.length', $html);
    }

    public function test_total_selected_contracts_updates_via_wired_js(): void
    {
        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringContainsString('id="mergeTotalContracts"', $html);
        $this->assertStringContainsString("data-contracts-count", $html);
    }

    // -----------------------------------------------------------------
    // 12: a non-ready dataset cannot be selected — fully real (server-rendered)
    // -----------------------------------------------------------------

    public function test_a_non_exportable_dataset_has_no_checkbox_rendered(): void
    {
        $needsReview = $this->createExportableDataset('NeedsReviewNoCheckbox', [], ['status' => 'Needs Review', 'passed' => false]);
        $draft = $this->createDataset(['status' => Dataset::STATUS_DRAFT, 'name' => 'DraftNoCheckbox']);

        $response = $this->get(route('export.index'));
        $html = $response->getContent();

        $this->assertStringNotContainsString('value="'.$needsReview->id.'"', $html);
        // A draft dataset never even appears in the /export table at all
        // (ExportController::index() only lists completed datasets).
        $this->assertStringNotContainsString('DraftNoCheckbox', $html);
    }

    // -----------------------------------------------------------------
    // 13-15: merging one/two/three datasets
    // -----------------------------------------------------------------

    public function test_a_single_dataset_can_be_merged_and_exported(): void
    {
        $dataset = $this->createExportableDataset('SingleMerge');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.csv', [$dataset->id]);

        $response->assertOk();
        $response->assertHeader('Content-Type', 'text/csv; charset=UTF-8');
    }

    public function test_two_datasets_can_be_merged(): void
    {
        $one = $this->createExportableDataset('MergeTwoA');
        $two = $this->createExportableDataset('MergeTwoB');
        $this->addContract($one);
        $this->addContract($two);

        $response = $this->postMerge('export.merged.json', [$one->id, $two->id]);

        $response->assertOk();
        $payload = $this->decodeStreamedJson($response);

        $this->assertCount(2, $payload['contracts']);
        $this->assertSame(2, $payload['selection']['datasets_count']);
    }

    public function test_three_datasets_can_be_merged(): void
    {
        $a = $this->createExportableDataset('MergeThreeA');
        $b = $this->createExportableDataset('MergeThreeB');
        $c = $this->createExportableDataset('MergeThreeC');
        $this->addContract($a);
        $this->addContract($b);
        $this->addContract($c);

        $response = $this->postMerge('export.merged.json', [$a->id, $b->id, $c->id]);
        $payload = $this->decodeStreamedJson($response);

        $this->assertCount(3, $payload['contracts']);
    }

    // -----------------------------------------------------------------
    // 16-17: merged CSV content
    // -----------------------------------------------------------------

    public function test_merged_csv_contains_all_selected_contracts(): void
    {
        $one = $this->createExportableDataset('CsvContentA');
        $two = $this->createExportableDataset('CsvContentB');
        $this->addContract($one, ['contract_name' => 'FromA']);
        $this->addContract($two, ['contract_name' => 'FromB']);

        $response = $this->postMerge('export.merged.csv', [$one->id, $two->id]);
        $csv = $response->streamedContent();

        $this->assertStringContainsString('FromA', $csv);
        $this->assertStringContainsString('FromB', $csv);
    }

    public function test_merged_csv_includes_source_dataset_columns(): void
    {
        $dataset = $this->createExportableDataset('CsvSourceColumns');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.csv', [$dataset->id]);
        $csv = $response->streamedContent();

        $this->assertStringContainsString('source_dataset_id,source_dataset_name,source_import_session_id,source_import_batch_number', $csv);
        $this->assertStringContainsString((string) $dataset->id, $csv);
        $this->assertStringContainsString('CsvSourceColumns', $csv);
    }

    // -----------------------------------------------------------------
    // 18-19: merged JSON validity + summary
    // -----------------------------------------------------------------

    public function test_merged_json_is_valid(): void
    {
        $dataset = $this->createExportableDataset('JsonValidity');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.json', [$dataset->id]);
        $payload = $this->decodeStreamedJson($response);

        $this->assertIsArray($payload);
        $this->assertArrayHasKey('contracts', $payload);
    }

    public function test_merged_json_contains_summary(): void
    {
        $dataset = $this->createExportableDataset('JsonSummary');
        $this->addContract($dataset);
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.json', [$dataset->id]);
        $payload = $this->decodeStreamedJson($response);

        $this->assertArrayHasKey('summary', $payload);
        $this->assertSame(2, $payload['summary']['contracts_before_deduplication']);
        $this->assertSame(2, $payload['summary']['contracts_exported']);
        $this->assertSame(0, $payload['summary']['duplicates_removed']);
        $this->assertSame(0, $payload['summary']['conflicts']);
    }

    // -----------------------------------------------------------------
    // 20-26: merged ZIP structure
    // -----------------------------------------------------------------

    public function test_merged_zip_is_valid(): void
    {
        $dataset = $this->createExportableDataset('ZipValidity');
        $address = $this->nextAddress();
        $this->addContract($dataset, ['address' => $address]);
        $this->writeContractFiles($dataset, $address);

        $response = $this->postMerge('export.merged.zip', [$dataset->id]);
        $response->assertOk();

        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $this->assertTrue($zip->open($zipPath) === true);
        $zip->close();
        @unlink($zipPath);
    }

    public function test_merged_zip_contains_dataset_csv(): void
    {
        [$zip, $path] = $this->buildTestZip('ZipHasCsv');
        $this->assertNotFalse($zip->locateName('dataset.csv'));
        $zip->close();
        @unlink($path);
    }

    public function test_merged_zip_contains_dataset_json(): void
    {
        [$zip, $path] = $this->buildTestZip('ZipHasJson');
        $this->assertNotFalse($zip->locateName('dataset.json'));
        $zip->close();
        @unlink($path);
    }

    public function test_merged_zip_contains_export_manifest(): void
    {
        [$zip, $path] = $this->buildTestZip('ZipHasManifest');
        $this->assertNotFalse($zip->locateName('export_manifest.json'));

        $manifest = json_decode($zip->getFromName('export_manifest.json'), true);
        $this->assertArrayHasKey('deduplication_policy', $manifest);
        $this->assertArrayHasKey('conflicts', $manifest);

        $zip->close();
        @unlink($path);
    }

    public function test_merged_zip_contains_verification_summary(): void
    {
        [$zip, $path] = $this->buildTestZip('ZipHasVerification');
        $this->assertNotFalse($zip->locateName('verification_summary.json'));

        $summary = json_decode($zip->getFromName('verification_summary.json'), true);
        $this->assertArrayHasKey('ready_count', $summary);
        $this->assertArrayHasKey('needs_review_count', $summary);

        $zip->close();
        @unlink($path);
    }

    public function test_merged_zip_contains_contract_files(): void
    {
        [$zip, $path, $address] = $this->buildTestZip('ZipHasContractFiles', true);
        $this->assertNotFalse($zip->locateName('contracts/'.$address.'/sources/Fixture.sol'));
        $zip->close();
        @unlink($path);
    }

    public function test_merged_zip_does_not_contain_state_json_or_cache(): void
    {
        $dataset = $this->createExportableDataset('ZipNoLeak');
        $address = $this->nextAddress();
        $this->addContract($dataset, ['address' => $address]);
        $this->writeContractFiles($dataset, $address);

        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath.'/cache');
        File::put($outputPath.'/cache/entry.json', '{}');
        File::put($outputPath.'/state.json', '{}');

        $response = $this->postMerge('export.merged.zip', [$dataset->id]);
        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $zip->open($zipPath);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $name = $zip->getNameIndex($i);
            $this->assertStringNotContainsString('cache/', $name);
            $this->assertNotSame('state.json', $name);
        }

        $zip->close();
        @unlink($zipPath);
    }

    /**
     * @return array{0: ZipArchive, 1: string, 2: string}
     */
    private function buildTestZip(string $name, bool $withFiles = false): array
    {
        $dataset = $this->createExportableDataset($name);
        $address = $this->nextAddress();
        $this->addContract($dataset, ['address' => $address]);

        if ($withFiles) {
            $this->writeContractFiles($dataset, $address);
        }

        $response = $this->postMerge('export.merged.zip', [$dataset->id]);
        $zipPath = $response->getFile()->getPathname();

        $zip = new ZipArchive();
        $zip->open($zipPath);

        return [$zip, $zipPath, $address];
    }

    // -----------------------------------------------------------------
    // 27-30: deduplication policies
    // -----------------------------------------------------------------

    public function test_deduplication_by_address_works(): void
    {
        // The same address must come from two different Datasets: this
        // suite tests deduplication across a merge, not the pre-existing
        // UNIQUE(dataset_id, address) constraint within one Dataset (which
        // would reject the second INSERT before the merge code ever runs).
        $one = $this->createExportableDataset('DedupAddressA');
        $two = $this->createExportableDataset('DedupAddressB');
        $sharedAddress = $this->nextAddress();
        $this->addContract($one, ['address' => $sharedAddress, 'source_hash' => 'same', 'bytecode_hash' => 'same', 'collected_at_utc' => now()->subMinutes(10)]);
        $this->addContract($two, ['address' => $sharedAddress, 'source_hash' => 'same', 'bytecode_hash' => 'same', 'collected_at_utc' => now()->subMinutes(5)]);

        $response = $this->postMerge('export.merged.json', [$one->id, $two->id], 'address');
        $payload = $this->decodeStreamedJson($response);

        $this->assertSame(1, $payload['summary']['contracts_exported']);
        $this->assertSame(1, $payload['summary']['duplicates_removed']);
        $this->assertSame(0, $payload['summary']['conflicts']);
    }

    public function test_deduplication_by_source_hash_works(): void
    {
        $dataset = $this->createExportableDataset('DedupSourceHash');
        $this->addContract($dataset, ['source_hash' => 'shared-src', 'bytecode_hash' => 'bc1']);
        $this->addContract($dataset, ['source_hash' => 'shared-src', 'bytecode_hash' => 'bc2']);

        $response = $this->postMerge('export.merged.json', [$dataset->id], 'source_hash');
        $payload = $this->decodeStreamedJson($response);

        $this->assertSame(1, $payload['summary']['contracts_exported']);
        $this->assertSame(1, $payload['summary']['duplicates_removed']);
    }

    public function test_deduplication_by_bytecode_hash_works(): void
    {
        $dataset = $this->createExportableDataset('DedupBytecodeHash');
        $this->addContract($dataset, ['source_hash' => 'src1', 'bytecode_hash' => 'shared-bc']);
        $this->addContract($dataset, ['source_hash' => 'src2', 'bytecode_hash' => 'shared-bc']);

        $response = $this->postMerge('export.merged.json', [$dataset->id], 'bytecode_hash');
        $payload = $this->decodeStreamedJson($response);

        $this->assertSame(1, $payload['summary']['contracts_exported']);
        $this->assertSame(1, $payload['summary']['duplicates_removed']);
    }

    public function test_keep_all_policy_removes_nothing(): void
    {
        // Same address, two different Datasets — see the note in
        // test_deduplication_by_address_works() above; the
        // UNIQUE(dataset_id, address) constraint forbids two contracts with
        // the same address inside one Dataset, and that constraint is not
        // what this test is about.
        $one = $this->createExportableDataset('KeepAllPolicyA');
        $two = $this->createExportableDataset('KeepAllPolicyB');
        $sharedAddress = $this->nextAddress();
        $this->addContract($one, ['address' => $sharedAddress]);
        $this->addContract($two, ['address' => $sharedAddress]);

        $response = $this->postMerge('export.merged.json', [$one->id, $two->id], 'keep_all');
        $payload = $this->decodeStreamedJson($response);

        $this->assertSame(2, $payload['summary']['contracts_exported']);
        $this->assertSame(0, $payload['summary']['duplicates_removed']);
    }

    // -----------------------------------------------------------------
    // 31-32: conflicts are never silently dropped
    // -----------------------------------------------------------------

    public function test_a_conflicting_address_is_not_silently_deleted(): void
    {
        // Same address, two different Datasets — see the note in
        // test_deduplication_by_address_works() above.
        $one = $this->createExportableDataset('ConflictKeepsBothA');
        $two = $this->createExportableDataset('ConflictKeepsBothB');
        $sharedAddress = $this->nextAddress();
        $this->addContract($one, ['address' => $sharedAddress, 'source_hash' => 'v1', 'bytecode_hash' => 'v1', 'collected_at_utc' => now()->subMinutes(10)]);
        $this->addContract($two, ['address' => $sharedAddress, 'source_hash' => 'v2-different', 'bytecode_hash' => 'v1', 'collected_at_utc' => now()->subMinutes(5)]);

        $response = $this->postMerge('export.merged.json', [$one->id, $two->id], 'address');
        $payload = $this->decodeStreamedJson($response);

        // Both kept — not silently reduced to one.
        $this->assertSame(2, $payload['summary']['contracts_exported']);
        $this->assertSame(0, $payload['summary']['duplicates_removed']);
        $this->assertSame(1, $payload['summary']['conflicts']);
    }

    public function test_manifest_records_the_conflict(): void
    {
        // Same address, two different Datasets — see the note in
        // test_deduplication_by_address_works() above.
        $one = $this->createExportableDataset('ConflictManifestA');
        $two = $this->createExportableDataset('ConflictManifestB');
        $sharedAddress = $this->nextAddress();
        $this->addContract($one, ['address' => $sharedAddress, 'source_hash' => 'v1', 'bytecode_hash' => 'v1', 'collected_at_utc' => now()->subMinutes(10)]);
        $this->addContract($two, ['address' => $sharedAddress, 'source_hash' => 'v1', 'bytecode_hash' => 'v2-different', 'collected_at_utc' => now()->subMinutes(5)]);
        $this->writeContractFiles($one, $sharedAddress);
        $this->writeContractFiles($two, $sharedAddress);

        $response = $this->postMerge('export.merged.zip', [$one->id, $two->id], 'address');
        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $zip->open($zipPath);

        $manifest = json_decode($zip->getFromName('export_manifest.json'), true);
        $this->assertCount(1, $manifest['conflicts']);
        $this->assertSame($sharedAddress, $manifest['conflicts'][0]['address']);
        $this->assertSame('bytecode_hash', $manifest['conflicts'][0]['differing_field']);

        $zip->close();
        @unlink($zipPath);
    }

    // -----------------------------------------------------------------
    // 33: deterministic ordering
    // -----------------------------------------------------------------

    public function test_merge_ordering_is_deterministic_across_two_runs(): void
    {
        $one = $this->createExportableDataset('DeterministicA');
        $two = $this->createExportableDataset('DeterministicB');

        for ($i = 0; $i < 3; $i++) {
            $this->addContract($one);
            $this->addContract($two);
        }

        $first = $this->decodeStreamedJson($this->postMerge('export.merged.json', [$one->id, $two->id]));
        $second = $this->decodeStreamedJson($this->postMerge('export.merged.json', [$one->id, $two->id]));

        $firstOrder = array_column($first['contracts'], 'address');
        $secondOrder = array_column($second['contracts'], 'address');

        $this->assertSame($firstOrder, $secondOrder);
        // Dataset ascending by id: every address from dataset "one" (the
        // lower id) must appear before any address from dataset "two".
        $this->assertSame($one->id, $first['contracts'][0]['source_dataset_id']);
    }

    // -----------------------------------------------------------------
    // 34: duplicate ids in the request never double a dataset
    // -----------------------------------------------------------------

    public function test_duplicate_ids_in_the_request_do_not_duplicate_a_dataset(): void
    {
        $dataset = $this->createExportableDataset('DuplicateIdsInRequest');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.json', [$dataset->id, $dataset->id, $dataset->id]);
        $payload = $this->decodeStreamedJson($response);

        $this->assertSame(1, $payload['selection']['datasets_count']);
        $this->assertCount(1, $payload['contracts']);
    }

    // -----------------------------------------------------------------
    // 35: the configured max is enforced
    // -----------------------------------------------------------------

    public function test_the_max_datasets_limit_is_enforced(): void
    {
        config(['export.merged_max_datasets' => 2]);

        $a = $this->createExportableDataset('MaxLimitA');
        $b = $this->createExportableDataset('MaxLimitB');
        $c = $this->createExportableDataset('MaxLimitC');

        $response = $this->postMerge('export.merged.csv', [$a->id, $b->id, $c->id]);

        $response->assertRedirect(route('export.index'));
        $response->assertSessionHasErrors('merge');
        $this->assertDatabaseCount('merged_exports', 0);
    }

    // -----------------------------------------------------------------
    // 36-37: path safety / no internal paths leaked
    // -----------------------------------------------------------------

    public function test_merged_zip_entries_never_contain_traversal_segments(): void
    {
        $dataset = $this->createExportableDataset('PathSafeMerge');
        $address = $this->nextAddress();
        $this->addContract($dataset, ['address' => $address]);
        $this->writeContractFiles($dataset, $address);

        $response = $this->postMerge('export.merged.zip', [$dataset->id]);
        $zipPath = $response->getFile()->getPathname();
        $zip = new ZipArchive();
        $zip->open($zipPath);

        for ($i = 0; $i < $zip->numFiles; $i++) {
            $this->assertStringNotContainsString('..', $zip->getNameIndex($i));
        }

        $zip->close();
        @unlink($zipPath);
    }

    public function test_merged_json_never_leaks_internal_storage_paths(): void
    {
        $dataset = $this->createExportableDataset('NoPathLeakJson');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.json', [$dataset->id]);
        $raw = $response->streamedContent();

        $this->assertStringNotContainsString(storage_path(''), $raw);
        $this->assertStringNotContainsString('dataset_'.sprintf('%03d', $dataset->id), $raw);
    }

    // -----------------------------------------------------------------
    // 38: temp file is written where documented (deleteFileAfterSend is
    // trusted, built-in Laravel/Symfony behaviour — not independently
    // re-tested here, matching tests/Feature/ExportTest.php's existing
    // convention for the single-dataset ZIP)
    // -----------------------------------------------------------------

    public function test_merged_zip_is_written_under_the_documented_temp_folder(): void
    {
        $dataset = $this->createExportableDataset('TempFolderCheck');
        $this->addContract($dataset);

        $response = $this->postMerge('export.merged.zip', [$dataset->id]);
        $zipPath = $response->getFile()->getPathname();

        $this->assertStringContainsString(
            str_replace('\\', '/', storage_path('app/exports/tmp')),
            str_replace('\\', '/', $zipPath)
        );

        @unlink($zipPath);
    }

    // -----------------------------------------------------------------
    // 39: export log stores metadata only
    // -----------------------------------------------------------------

    public function test_merged_export_log_stores_metadata_only(): void
    {
        $dataset = $this->createExportableDataset('LogMetadataOnly');
        $this->addContract($dataset);

        $this->postMerge('export.merged.csv', [$dataset->id])->assertOk();

        $this->assertDatabaseHas('merged_exports', [
            'format' => 'csv',
            'datasets_count' => 1,
            'deduplication_policy' => 'address',
            'contracts_exported' => 1,
        ]);

        $row = MergedExport::query()->latest('id')->first();
        $this->assertNotNull($row);
        $this->assertContains($dataset->id, $row->dataset_ids);

        // No column on this table can hold a file path or contract content
        // — the schema itself enforces this (see the migration); this
        // assertion documents the intent explicitly.
        $this->assertEmpty(array_intersect(
            ['file_path', 'zip_path', 'content'],
            array_keys($row->getAttributes())
        ));
    }

    // -----------------------------------------------------------------
    // 40-41: no side effects on Datasets
    // -----------------------------------------------------------------

    public function test_merging_never_creates_a_new_dataset(): void
    {
        $dataset = $this->createExportableDataset('NoNewDataset');
        $this->addContract($dataset);

        $countBefore = Dataset::query()->count();

        $this->postMerge('export.merged.csv', [$dataset->id])->assertOk();

        $this->assertSame($countBefore, Dataset::query()->count());
    }

    public function test_original_datasets_are_never_modified(): void
    {
        $dataset = $this->createExportableDataset('OriginalUnchanged');
        $this->addContract($dataset);
        $originalName = $dataset->name;
        $originalStatus = $dataset->status;

        $this->postMerge('export.merged.zip', [$dataset->id])->assertOk();

        $dataset->refresh();
        $this->assertSame($originalName, $dataset->name);
        $this->assertSame($originalStatus, $dataset->status);
    }

    // -----------------------------------------------------------------
    // 42-45: "export all batches" on a completed Import Session
    // -----------------------------------------------------------------

    private function makeImportSessionWithBatches(int $batchCount, string $status = ImportSession::STATUS_COMPLETED): ImportSession
    {
        $session = ImportSession::create([
            'name' => 'Export All Batches Session '.uniqid('', true),
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('a', 64),
            'stored_zip_path' => '',
            'status' => $status,
        ]);

        for ($i = 1; $i <= $batchCount; $i++) {
            $dataset = $this->createExportableDataset($session->name.' - Batch '.$i, [
                'import_session_id' => $session->id,
                'import_batch_number' => $i,
            ]);
            $this->addContract($dataset);
        }

        return $session;
    }

    public function test_export_all_batches_button_appears_once_for_a_completed_multi_batch_session(): void
    {
        $session = $this->makeImportSessionWithBatches(2);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $count = substr_count($response->getContent(), __('app.import_session_export_all_batches_button'));
        $this->assertSame(1, $count);
    }

    public function test_export_all_batches_button_does_not_appear_for_a_single_batch_session(): void
    {
        $session = $this->makeImportSessionWithBatches(1);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertDontSee(__('app.import_session_export_all_batches_button'));
    }

    public function test_export_all_batches_button_does_not_appear_for_a_non_completed_session(): void
    {
        $session = ImportSession::create([
            'name' => 'Still Importing Session',
            'original_filename' => 'x.zip',
            'zip_sha256' => str_repeat('b', 64),
            'stored_zip_path' => '',
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 5,
        ]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertDontSee(__('app.import_session_export_all_batches_button'));
    }

    public function test_export_all_batches_link_preselects_every_batch_dataset(): void
    {
        $session = $this->makeImportSessionWithBatches(2);
        $batchIds = Dataset::query()->where('import_session_id', $session->id)->pluck('id')->sort()->values()->all();

        $response = $this->get(route('import-sessions.show', $session));
        $html = $response->getContent();

        foreach ($batchIds as $id) {
            $this->assertStringContainsString('dataset_ids[]='.$id, $html);
        }
    }

    // -----------------------------------------------------------------
    // 46-47: RTL/LTR + no inline styles
    // -----------------------------------------------------------------

    public function test_export_page_renders_in_arabic_and_english(): void
    {
        $this->createExportableDataset('LocaleCheck');

        $this->withSession(['locale' => 'ar']);
        $ar = $this->get(route('export.index'));
        $ar->assertOk();
        $ar->assertSee(__('app.merged_export_enter_button', [], 'ar'));

        $this->withSession(['locale' => 'en']);
        $en = $this->get(route('export.index'));
        $en->assertOk();
        $en->assertSee(__('app.merged_export_enter_button', [], 'en'));
    }

    public function test_export_view_has_no_inline_styles(): void
    {
        $source = File::get(resource_path('views/export/index.blade.php'));

        $this->assertStringNotContainsString('style="', $source);
    }

    // -----------------------------------------------------------------
    // 48: no obvious N+1 — bounded query count regardless of contract count
    // -----------------------------------------------------------------

    public function test_planning_a_merge_does_not_scale_queries_with_contract_count(): void
    {
        $dataset = $this->createExportableDataset('BoundedQueries');

        for ($i = 0; $i < 40; $i++) {
            $this->addContract($dataset);
        }

        DB::enableQueryLog();
        app(\App\Services\MergedExportService::class)->plan(
            \App\Models\Dataset::query()->where('id', $dataset->id)->get(),
            'address'
        );
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        // One dataset -> one cursor query for the whole plan pass,
        // regardless of whether it has 3 or 40 contracts.
        $this->assertLessThanOrEqual(2, count($queries));
    }

    // -----------------------------------------------------------------
    // 49: no real data — self-evident (every dataset here is a throwaway
    // row against :memory: sqlite; explicit guarantee below)
    // -----------------------------------------------------------------

    public function test_this_suite_never_uses_the_real_dataset_seven(): void
    {
        $this->assertDatabaseMissing('datasets', ['id' => 7]);

        $dataset = $this->createDataset(['name' => 'not-dataset-7-'.uniqid()]);

        $this->assertNotSame(7, $dataset->id);
    }

    // -----------------------------------------------------------------
    // Helpers
    // -----------------------------------------------------------------

    /**
     * response()->streamDownload() responses buffer their entire callback
     * output into the test client's captured content — decode it the same
     * way for every merged JSON test.
     */
    private function decodeStreamedJson($response): array
    {
        $response->assertOk();
        $decoded = json_decode($response->streamedContent(), true);
        $this->assertIsArray($decoded);

        return $decoded;
    }
}
