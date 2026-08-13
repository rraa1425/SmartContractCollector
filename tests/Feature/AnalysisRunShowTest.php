<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers App\Http\Controllers\AnalysisRunController::show() — the generic,
 * public "حالة التحليل" page (no auth required, same access level as
 * /analysis-results — only *starting* a run is admin-gated). Runs the real
 * job pipeline (QUEUE_CONNECTION=sync in phpunit.xml, same convention as
 * SlitherAdapterTest.php) so this exercises the real rendered HTML, not a
 * hand-built fixture.
 */
class AnalysisRunShowTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dirsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->dirsToCleanUp as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_a_created_run_appears_on_its_own_status_page(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]))
        );

        $run = $this->createAndRun($tool, $contract);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_run_show_title'));
        $response->assertSee($contract->address);
        $response->assertSee('Slither');
    }

    public function test_the_successful_empty_result_message_is_shown_for_slither(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]))
        );

        $run = $this->createAndRun($tool, $contract);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_run_empty_success_slither'));
    }

    public function test_findings_are_displayed_with_normalized_severity(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        $json = json_encode([
            'success' => true, 'error' => null,
            'results' => ['detectors' => [[
                'check' => 'reentrancy-eth', 'impact' => 'High', 'confidence' => 'Medium',
                'description' => 'Reentrancy issue', 'id' => '1', 'elements' => [],
            ]]],
        ]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_results_severity_high'));
    }

    public function test_a_sanitized_failure_is_rendered_without_raw_text_or_paths(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => false, 'error' => 'Compilation failed: '.storage_path('app/secret-internal-path')]))
        );

        $run = $this->createAndRun($tool, $contract);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $response->assertSee(__('app.analysis_run_failure_category_compilation_failed'));
        $response->assertDontSee('secret-internal-path');
        $response->assertDontSeeText('Traceback');
        $response->assertDontSee(storage_path(), false);
    }

    public function test_arabic_labels_render_as_valid_utf8(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]))
        );

        $run = $this->createAndRun($tool, $contract);

        $response = $this->get(route('analysis-runs.show', $run));

        $response->assertOk();
        $body = $response->getContent();
        $this->assertNotFalse(mb_detect_encoding($body, 'UTF-8', true));
        $response->assertSee('حالة التحليل');
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function createAndRun(AnalysisTool $tool, Contract $contract): AnalysisRun
    {
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $contract->dataset, null, null, null, $contract
        );
        app(AnalysisRunService::class)->dispatch($run);

        return $run;
    }

    private function makeSlither(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Slither 0.11.6',
        ]);
    }

    private function makeEligibleContract(): Contract
    {
        $dataset = Dataset::create([
            'name' => 'Run Show Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);

        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        File::put($outputPath.'/contracts/'.$address.'/Fixture.sol', 'contract Fixture {}');
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => ['Fixture.sol'],
            'source_hash' => hash('sha256', 'contract Fixture {}'),
            'collected_at_utc' => now(),
        ]);
    }
}
