<?php

namespace Tests\Feature;

use App\Models\Contract;
use App\Models\Dataset;
use App\Services\VerificationReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Covers /verify and /verify/{dataset} — a real page backed exclusively by
 * the verification_report.json files collect_etherscan.py already writes
 * (see App\Services\VerificationReportService), not an invented
 * verification system. No test in this file touches the real Dataset #7
 * or any other real dataset — every report is a throwaway file written
 * under storage/app/datasets/dataset_XXX for a throwaway Dataset row
 * (in-memory SQLite via RefreshDatabase), and always removed in
 * tearDown().
 */
class VerificationPageTest extends TestCase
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

    public function test_the_verify_page_loads_successfully(): void
    {
        $response = $this->get(route('verify.index'));

        $response->assertOk();
        $response->assertSee(__('app.page_verify_title'));
    }

    public function test_a_completed_dataset_with_a_ready_report_appears_on_the_verify_page(): void
    {
        $dataset = $this->createCompletedDatasetWithReport(['status' => 'Ready', 'passed' => true], name: 'ReadyRun');

        $response = $this->get(route('verify.index'));

        $response->assertOk();
        $response->assertSee('ReadyRun');
        $response->assertSee(__('app.verify_status_ready'));
    }

    public function test_a_completed_dataset_with_a_needs_review_report_appears_on_the_verify_page(): void
    {
        $dataset = $this->createCompletedDatasetWithReport(['status' => 'Needs Review', 'passed' => false], name: 'ReviewRun');

        $response = $this->get(route('verify.index'));

        $response->assertOk();
        $response->assertSee('ReviewRun');
        $response->assertSee(__('app.verify_status_needs_review'));
    }

    public function test_a_missing_report_does_not_cause_a_server_error(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'NoReportRun']);
        // Deliberately no verification_report.json written anywhere for
        // this dataset's output folder (which doesn't even exist).

        $indexResponse = $this->get(route('verify.index'));
        $showResponse = $this->get(route('verify.show', $dataset));

        $indexResponse->assertOk();
        $indexResponse->assertSee('NoReportRun');
        $indexResponse->assertSee(__('app.verify_status_report_missing'));

        $showResponse->assertOk();
        $showResponse->assertSee(__('app.verify_status_report_missing'));
        $showResponse->assertSee(__('app.verify_report_missing_notice'));
    }

    public function test_a_corrupted_report_file_does_not_cause_a_server_error(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'CorruptRun']);
        $outputPath = $this->outputPathFor($dataset);
        File::ensureDirectoryExists($outputPath);
        File::put($outputPath.'/verification_report.json', '{not valid json,,,');

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.verify_status_report_missing'));
    }

    public function test_the_detail_page_shows_the_reports_real_checks(): void
    {
        $dataset = $this->createCompletedDatasetWithReport([
            'status' => 'Ready',
            'checks' => [
                'target_count_reached' => true,
                'no_duplicate_contract_address' => true,
                'abi_present_and_valid' => false,
            ],
        ]);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.verify_check_target_count_reached'));
        $response->assertSee(__('app.verify_check_no_duplicate_contract_address'));
        $response->assertSee(__('app.verify_check_abi_present_and_valid'));
        $response->assertSeeInOrder([__('app.verify_check_abi_present_and_valid'), __('app.verify_check_fail')]);
    }

    public function test_empty_issue_lists_show_no_issues_found(): void
    {
        $dataset = $this->createCompletedDatasetWithReport(['status' => 'Ready']);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertSee(__('app.verify_no_issues'));
    }

    public function test_reported_issues_are_listed_by_category(): void
    {
        $dataset = $this->createCompletedDatasetWithReport([
            'status' => 'Needs Review',
            'duplicate_contract_addresses' => ['0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa'],
            'missing_or_invalid_abi' => ['0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb'],
        ]);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertDontSee(__('app.verify_no_issues'));
        $response->assertSee(__('app.verify_issue_duplicate_addresses'));
        $response->assertSee('0xaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa');
        $response->assertSee(__('app.verify_issue_missing_abi'));
        $response->assertSee('0xbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbbb');
        // A category with no issues must not render its (empty) block.
        $response->assertDontSee(__('app.verify_issue_missing_bytecode'));
    }

    public function test_linked_contracts_appear_on_the_detail_page(): void
    {
        $dataset = $this->createCompletedDatasetWithReport(['status' => 'Ready']);

        Contract::create([
            'dataset_id' => $dataset->id,
            'address' => '0xcccccccccccccccccccccccccccccccccccccc',
            'contract_name' => 'LinkedContract',
            'category' => 'token',
            'network' => 'Ethereum Mainnet',
            'verification_status' => 'Ready',
        ]);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertSee('LinkedContract');
        $response->assertSee('0xcccccccccccccccccccccccccccccccccccccc');
    }

    public function test_a_non_completed_dataset_does_not_appear_in_the_verification_list(): void
    {
        $this->createDataset(['status' => Dataset::STATUS_FAILED, 'name' => 'NotYetDone']);
        $this->createDataset(['status' => Dataset::STATUS_DRAFT, 'name' => 'StillADraft']);

        $response = $this->get(route('verify.index'));

        $response->assertOk();
        $response->assertDontSee('NotYetDone');
        $response->assertDontSee('StillADraft');
    }

    /**
     * VerificationReportService builds its path from the numeric dataset
     * id only (via App\Support\DatasetStoragePath, already covered by its
     * own guard() tests in DatasetDeletionTest) — an out-of-range id must
     * resolve to "report missing" rather than escaping storage/app/datasets
     * or crashing.
     */
    public function test_an_out_of_range_dataset_id_cannot_escape_the_datasets_directory(): void
    {
        $service = app(VerificationReportService::class);

        $summary = $service->summarize(PHP_INT_MAX);

        $this->assertSame(VerificationReportService::STATUS_REPORT_MISSING, $summary['status_key']);
    }

    /**
     * The missing-report notice may name the report file generically (a
     * static, translated sentence — see app.verify_report_missing_notice),
     * but the page must never leak the real on-disk absolute path (e.g.
     * "C:\laragon\www\rj14\storage\app\datasets\dataset_001").
     */
    public function test_the_verify_page_never_leaks_the_storage_filesystem_path(): void
    {
        $dataset = $this->createDataset(['status' => Dataset::STATUS_COMPLETED, 'name' => 'NoLeakRun']);

        $response = $this->get(route('verify.show', $dataset));

        $response->assertOk();
        $response->assertDontSee(storage_path('app/datasets'), false);
        $response->assertDontSee(sprintf('dataset_%03d', $dataset->id));
    }

    public function test_the_verify_page_renders_in_both_arabic_and_english_locales(): void
    {
        $dataset = $this->createCompletedDatasetWithReport(['status' => 'Ready'], name: 'BilingualRun');

        $arResponse = $this->withSession(['locale' => 'ar'])->get(route('verify.index'));
        $arResponse->assertOk();
        $arResponse->assertSee('dir="rtl"', false);
        $arResponse->assertSee('BilingualRun');

        $enResponse = $this->withSession(['locale' => 'en'])->get(route('verify.index'));
        $enResponse->assertOk();
        $enResponse->assertSee('dir="ltr"', false);
        $enResponse->assertSee('BilingualRun');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createDataset(array $attributes = []): Dataset
    {
        return Dataset::create(array_merge([
            'name' => 'Verify Test '.uniqid(),
            'status' => Dataset::STATUS_DRAFT,
            'target_count' => 1,
        ], $attributes));
    }

    private function outputPathFor(Dataset $dataset): string
    {
        $path = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $this->pathsToCleanUp[] = $path;

        return $path;
    }

    /**
     * Creates a completed Dataset and writes a real verification_report.json
     * for it — matching exactly the keys collect_etherscan.py's
     * build_verification_report() produces (see collector/collect_etherscan.py),
     * with sensible defaults overridable per test.
     */
    private function createCompletedDatasetWithReport(array $reportOverrides = [], ?string $name = null): Dataset
    {
        $dataset = $this->createDataset([
            'status' => Dataset::STATUS_COMPLETED,
            'name' => $name ?? 'Verify Test '.uniqid(),
            'completed_at' => now(),
            'contracts_count' => 1,
        ]);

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
        ], $reportOverrides);

        File::put($outputPath.'/verification_report.json', json_encode($report, JSON_PRETTY_PRINT));

        return $dataset;
    }
}
