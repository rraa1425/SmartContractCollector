<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Models\BenchmarkLabel;
use App\Models\ToolValidationReport;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers Phase 2 batch 2: App\Services\Analysis\ToolValidationMetricService
 * — real Precision/Recall/F1 computed from actual confusion counts, run
 * end-to-end through the real queue pipeline (App\Jobs\Analysis\*, running
 * synchronously under QUEUE_CONNECTION=sync in tests) against the fake
 * command runner — no test here depends on a real tool being installed.
 */
class ToolValidationMetricTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @var list<string>
     */
    private array $dirsToCleanUp = [];

    protected function tearDown(): void
    {
        foreach ($this->dirsToCleanUp as $dir) {
            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        // AnalyzeContractWithToolJob writes raw output under
        // storage/app/analysis/run_{id}/ for every run this test created.
        foreach (AnalysisRun::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/run_'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_a_perfect_classifier_scores_precision_recall_f1_of_one(): void
    {
        $report = $this->runBenchmarkScenario([
            'c1' => ['label' => true, 'predicted' => true],
            'c2' => ['label' => false, 'predicted' => false],
        ]);

        $this->assertSame(1.0, $report->macro_precision);
        $this->assertSame(1.0, $report->macro_recall);
        $this->assertSame(1.0, $report->macro_f1);
    }

    public function test_all_false_positives_score_zero_precision(): void
    {
        $report = $this->runBenchmarkScenario([
            'c1' => ['label' => false, 'predicted' => true],
        ]);

        $this->assertSame(0.0, $report->macro_precision);
        // No actual positives at all → recall is undefined (null), never 0.
        $this->assertNull($report->macro_recall);
    }

    public function test_all_false_negatives_score_zero_recall(): void
    {
        $report = $this->runBenchmarkScenario([
            'c1' => ['label' => true, 'predicted' => false],
        ]);

        $this->assertSame(0.0, $report->macro_recall);
        // No predicted positives at all → precision is undefined (null).
        $this->assertNull($report->macro_precision);
    }

    public function test_no_positives_predicted_or_actual_yields_null_metrics_not_zero(): void
    {
        $report = $this->runBenchmarkScenario([
            'c1' => ['label' => false, 'predicted' => false],
        ]);

        $this->assertNull($report->macro_precision);
        $this->assertNull($report->macro_recall);
        $this->assertNull($report->macro_f1);

        $categoryRow = $report->metrics['per_category']['SWC-107'];
        $this->assertSame(0, $categoryRow['tp']);
        $this->assertSame(1, $categoryRow['tn']);
    }

    public function test_invalid_labels_are_never_used_for_metrics(): void
    {
        // Reuses the "invalid label skipped" guarantee already covered in
        // BenchmarkImportTest — here we confirm the metric service simply
        // sees no ground truth for that category (an empty per_category
        // breakdown), not a crash or a fabricated number.
        $benchmark = $this->makeBenchmark();
        $contract = $this->makeBenchmarkContract($benchmark, 'c1');
        // Deliberately no BenchmarkLabel rows created at all.

        $tool = $this->makeTool();
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $report = ToolValidationReport::query()->where('analysis_run_id', $run->id)->firstOrFail();

        $this->assertSame([], $report->metrics['per_category']);
    }

    public function test_metrics_are_deterministic_across_recomputation(): void
    {
        $report = $this->runBenchmarkScenario([
            'c1' => ['label' => true, 'predicted' => true],
            'c2' => ['label' => true, 'predicted' => false],
            'c3' => ['label' => false, 'predicted' => true],
        ]);

        // Recompute directly from the same run and confirm identical numbers.
        $recomputed = app(\App\Services\Analysis\ToolValidationMetricService::class)->compute($report->run->fresh());

        $this->assertSame($report->macro_precision, $recomputed->macro_precision);
        $this->assertSame($report->macro_recall, $recomputed->macro_recall);
        $this->assertSame($report->macro_f1, $recomputed->macro_f1);
    }

    public function test_a_failed_contract_run_is_never_treated_as_a_negative(): void
    {
        $benchmark = $this->makeBenchmark();
        $this->makeBenchmarkContract($benchmark, 'c1');
        BenchmarkLabel::create([
            'benchmark_contract_id' => BenchmarkContract::where('external_id', 'c1')->firstOrFail()->id,
            'taxonomy' => 'swc', 'category_code' => 'SWC-107', 'category_name' => 'Reentrancy',
            'is_positive' => true,
        ]);

        $tool = $this->makeTool();
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::failed('', 'boom', 1));

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $run->refresh();
        $this->assertSame(AnalysisRun::STATUS_FAILED, $run->status);
        // A run with zero succeeded contracts never gets a validation
        // report at all — there is no evidence to measure.
        $this->assertDatabaseCount('tool_validation_reports', 0);
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    /**
     * Runs one tool over a set of contracts, each with a known ground-truth
     * label and a scripted (fake) prediction for SWC-107, end to end
     * through the real job pipeline, and returns the resulting report.
     *
     * @param  array<string, array{label: bool, predicted: bool}>  $scenario
     */
    private function runBenchmarkScenario(array $scenario): ToolValidationReport
    {
        $benchmark = $this->makeBenchmark();
        $tool = $this->makeTool();
        $runner = app(AnalysisCommandRunnerContract::class);

        foreach ($scenario as $externalId => $spec) {
            $contract = $this->makeBenchmarkContract($benchmark, $externalId);

            BenchmarkLabel::create([
                'benchmark_contract_id' => $contract->id,
                'taxonomy' => 'swc',
                'category_code' => 'SWC-107',
                'category_name' => 'Reentrancy',
                'is_positive' => $spec['label'],
            ]);

            $output = $spec['predicted']
                ? json_encode([['category' => 'SWC-107', 'severity' => 'high', 'message' => 'found']])
                : '[]';

            $runner->queueResult(FakeAnalysisCommandRunner::ok($output));
        }

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        return ToolValidationReport::query()->where('analysis_run_id', $run->id)->firstOrFail();
    }

    private function makeBenchmark(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'metric-test-'.uniqid(),
            'name' => 'Metric Test Benchmark',
            'source_name' => 'Unit Test',
            'taxonomy' => 'swc',
            'status' => BenchmarkDataset::STATUS_READY,
        ]);

        $this->dirsToCleanUp[] = storage_path('app/analysis/benchmarks/'.$benchmark->id);

        return $benchmark;
    }

    private function makeBenchmarkContract(BenchmarkDataset $benchmark, string $externalId): BenchmarkContract
    {
        $dir = storage_path('app/analysis/benchmarks/'.$benchmark->id.'/contracts/'.$externalId);
        File::ensureDirectoryExists($dir);
        File::put($dir.'/Source.sol', 'contract '.$externalId.' {}');

        return BenchmarkContract::create([
            'benchmark_dataset_id' => $benchmark->id,
            'external_id' => $externalId,
            'source_path' => 'analysis/benchmarks/'.$benchmark->id.'/contracts/'.$externalId,
        ]);
    }

    private function makeTool(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'metric-test-tool-'.uniqid(),
            'name' => 'Metric Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/metric-test-tool',
            'is_enabled' => true,
            'default_timeout_seconds' => 30,
        ]);
    }
}
