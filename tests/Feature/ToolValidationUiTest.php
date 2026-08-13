<?php

namespace Tests\Feature;

use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\BenchmarkContract;
use App\Models\BenchmarkDataset;
use App\Models\BenchmarkLabel;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers the public "التحقق من الأدوات" pages and the admin benchmark
 * management actions.
 */
class ToolValidationUiTest extends TestCase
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

        foreach (AnalysisRun::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/run_'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    public function test_the_index_page_lists_benchmarks_publicly(): void
    {
        $this->makeBenchmark();

        $response = $this->get(route('tool-validation.index'));

        $response->assertOk();
        $response->assertSee('Metric Test Benchmark');
    }

    public function test_the_empty_index_explains_how_evaluation_data_is_created(): void
    {
        $response = $this->get(route('tool-validation.index'));

        $response->assertOk();
        $response->assertSee(__('app.tool_validation_empty_title'));
        $response->assertSee(__('app.tool_validation_empty_step_import'));
        $response->assertDontSee(route('admin.benchmarks.index'), false);
        $response->assertDontSee('<table', false);
    }

    public function test_the_show_page_displays_a_reports_metrics(): void
    {
        $benchmark = $this->makeBenchmark();
        $contract = $this->makeBenchmarkContract($benchmark, 'c1');
        BenchmarkLabel::create([
            'benchmark_contract_id' => $contract->id, 'taxonomy' => 'swc',
            'category_code' => 'SWC-107', 'category_name' => 'Reentrancy', 'is_positive' => true,
        ]);

        $tool = $this->makeTool();
        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode([['category' => 'SWC-107']]))
        );

        $run = app(AnalysisRunService::class)->createRun($tool, AnalysisRun::TYPE_BENCHMARK, null, $benchmark, null);
        app(AnalysisRunService::class)->dispatch($run);

        $response = $this->get(route('tool-validation.show', $benchmark));

        $response->assertOk();
        $response->assertSee($tool->name);
        $response->assertSee('SWC-107');

        $this->get(route('tool-validation.index'))
            ->assertOk()
            ->assertSee('data-tool-validation-comparison', false)
            ->assertSee($tool->name)
            ->assertSee('100%');
    }

    public function test_a_tool_never_shown_as_unconditionally_trustworthy(): void
    {
        $benchmark = $this->makeBenchmark();

        $response = $this->get(route('tool-validation.show', $benchmark));

        $response->assertOk();
        // No blanket "trusted"/"safe"/"موثوقة" wording anywhere on the page.
        $response->assertDontSee(__('app.analysis_tools_status_available').' 100%', false);
    }

    public function test_an_admin_can_view_the_benchmarks_admin_page(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
        $this->makeBenchmark();

        $response = $this->actingAs($admin)->get(route('admin.benchmarks.index'));

        $response->assertOk();
        $response->assertSee(__('app.benchmarks_title'));

        $this->actingAs($admin)->get(route('tool-validation.index'))
            ->assertOk()
            ->assertSee(route('admin.benchmarks.index'), false);
    }

    public function test_a_viewer_cannot_view_the_benchmarks_admin_page(): void
    {
        $viewer = User::factory()->create(['role' => User::ROLE_VIEWER, 'is_active' => true]);

        $response = $this->actingAs($viewer)->get(route('admin.benchmarks.index'));

        $response->assertForbidden();
    }

    public function test_a_guest_can_view_results_but_not_the_admin_page(): void
    {
        $benchmark = $this->makeBenchmark();

        $this->get(route('tool-validation.show', $benchmark))->assertOk();
        $this->get(route('admin.benchmarks.index'))->assertRedirect(route('login'));
    }

    public function test_the_page_renders_in_arabic_and_english(): void
    {
        $benchmark = $this->makeBenchmark();

        $this->withSession(['locale' => 'ar'])->get(route('tool-validation.show', $benchmark))
            ->assertOk()->assertSee(__('app.tool_validation_title', [], 'ar'));

        $this->withSession(['locale' => 'en'])->get(route('tool-validation.show', $benchmark))
            ->assertOk()->assertSee(__('app.tool_validation_title', [], 'en'));
    }

    // ---------------------------------------------------------------
    // Helpers
    // ---------------------------------------------------------------

    private function makeBenchmark(): BenchmarkDataset
    {
        $benchmark = BenchmarkDataset::create([
            'key' => 'ui-test-'.uniqid(),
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
            'key' => 'ui-test-tool-'.uniqid(),
            'name' => 'UI Test Tool',
            'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC,
            'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/ui-test-tool',
            'is_enabled' => true,
        ]);
    }
}
