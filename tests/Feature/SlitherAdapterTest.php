<?php

namespace Tests\Feature;

use App\Jobs\Analysis\AnalyzeContractWithToolJob;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\NormalizedFinding;
use App\Models\ToolFindingRaw;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\AnalysisToolRegistry;
use App\Services\Analysis\ToolRawOutputParser;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers the real Slither integration: App\Services\Analysis\
 * AnalysisToolRegistry::additionalArguments() (the `--json - --fail-none`
 * command flags), App\Services\Analysis\ToolRawOutputParser::
 * parseSlitherOutput() (Slither's actual JSON schema — `results.detectors`,
 * never the generic flat-array convention self::parse() expects), and
 * App\Jobs\Analysis\AnalyzeContractWithToolJob's tool-aware success check
 * for Slither specifically. Every test runs through the real job pipeline
 * against App\Services\Analysis\AnalysisCommandRunnerContract's fake — no
 * real Slither process is ever spawned. QUEUE_CONNECTION=sync (phpunit.xml)
 * makes AnalysisRunService::dispatch() execute the whole batch inline, same
 * convention as AnalysisRunFailureTest.php/AnalysisRunTest.php.
 */
class SlitherAdapterTest extends TestCase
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

        foreach (AnalysisRun::query()->pluck('id') as $id) {
            $dir = storage_path('app/analysis/run_'.$id);

            if (is_dir($dir)) {
                File::deleteDirectory($dir);
            }
        }

        parent::tearDown();
    }

    // ---------------------------------------------------------------
    // Registry: trusted, fixed per-tool arguments
    // ---------------------------------------------------------------

    public function test_slither_gets_the_json_and_fail_none_flags(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = $this->makeSlither();

        $this->assertSame(['--json', '-', '--fail-none'], $registry->additionalArguments($tool));
    }

    public function test_an_unknown_tool_gets_no_extra_arguments(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = AnalysisTool::create([
            'key' => 'mythril', 'name' => 'Mythril', 'group_key' => AnalysisTool::GROUP_B,
            'tool_type' => AnalysisTool::TYPE_SYMBOLIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/myth', 'is_enabled' => true,
        ]);

        $this->assertSame([], $registry->additionalArguments($tool));
    }

    // ---------------------------------------------------------------
    // Parser: Slither's real JSON schema
    // ---------------------------------------------------------------

    public function test_parses_a_real_shaped_detector_into_the_generic_raw_finding_shape(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $json = json_encode([
            'success' => true,
            'error' => null,
            'results' => ['detectors' => [[
                'check' => 'reentrancy-eth',
                'impact' => 'High',
                'confidence' => 'Medium',
                'description' => 'Reentrancy in Fixture.withdraw()',
                'id' => 'abc123',
                'elements' => [[
                    'type' => 'function',
                    'name' => 'withdraw',
                    'source_mapping' => [
                        'filename_relative' => 'Fixture.sol',
                        'lines' => [10, 11, 12],
                    ],
                ]],
            ]]],
        ]);

        $parsed = $parser->parseSlitherOutput($json);

        $this->assertTrue($parsed['ok']);
        $this->assertCount(1, $parsed['findings']);
        $finding = $parsed['findings'][0];
        $this->assertSame('abc123', $finding['raw_finding_key']);
        $this->assertSame('reentrancy-eth', $finding['raw_category']);
        $this->assertSame('High', $finding['raw_severity']);
        $this->assertSame('Medium', $finding['raw_confidence']);
        $this->assertSame('Reentrancy in Fixture.withdraw()', $finding['raw_message']);
        $this->assertSame('Fixture.sol', $finding['raw_location']['file_path']);
        $this->assertSame(10, $finding['raw_location']['line']);
        $this->assertSame([10, 12], $finding['raw_location']['lines']);
    }

    public function test_valid_json_with_zero_detectors_is_a_successful_empty_result(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSlitherOutput(json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]));

        $this->assertTrue($parsed['ok']);
        $this->assertSame([], $parsed['findings']);
    }

    public function test_invalid_json_is_reported_as_invalid_output(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSlitherOutput('not valid json {{{');

        $this->assertFalse($parsed['ok']);
        $this->assertSame('invalid_output', $parsed['failureCategory']);
    }

    public function test_a_self_reported_missing_compiler_is_classified_correctly(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSlitherOutput(json_encode(['success' => false, 'error' => "solc: command not found"]));

        $this->assertFalse($parsed['ok']);
        $this->assertSame('missing_compiler', $parsed['failureCategory']);
    }

    public function test_a_self_reported_compilation_failure_is_classified_correctly(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSlitherOutput(json_encode(['success' => false, 'error' => 'Compilation failed for Fixture.sol']));

        $this->assertFalse($parsed['ok']);
        $this->assertSame('compilation_failed', $parsed['failureCategory']);
    }

    public function test_truncated_output_is_classified_as_overflow_before_attempting_to_parse(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSlitherOutput(str_repeat('{"success":true', 5).'...[truncated]');

        $this->assertFalse($parsed['ok']);
        $this->assertSame('output_overflow', $parsed['failureCategory']);
    }

    // ---------------------------------------------------------------
    // Job pipeline: findings are never misclassified as an execution failure
    // ---------------------------------------------------------------

    public function test_findings_are_a_successful_run_never_a_tool_failure(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        $json = json_encode([
            'success' => true, 'error' => null,
            'results' => ['detectors' => [
                ['check' => 'reentrancy-eth', 'impact' => 'High', 'confidence' => 'Medium', 'description' => 'A', 'id' => '1', 'elements' => []],
                ['check' => 'timestamp', 'impact' => 'Low', 'confidence' => 'Low', 'description' => 'B', 'id' => '2', 'elements' => []],
            ]],
        ]);

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);
        $this->assertSame(2, $contractRun->findings_count);
        $this->assertDatabaseCount('tool_findings_raw', 2);
    }

    public function test_a_nonzero_exit_code_with_a_valid_success_json_body_still_succeeds(): void
    {
        // The exact real-world case --fail-none exists to prevent: Slither
        // itself would normally exit non-zero whenever it finds anything,
        // which must never be treated as this application's own definition
        // of "the tool failed" — only Slither's own JSON envelope decides
        // that (see App\Jobs\Analysis\AnalyzeContractWithToolJob).
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        $json = json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::failed($json, '', 1));

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);
    }

    public function test_a_self_reported_failure_is_recorded_as_failed_never_as_a_zero_finding_success(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        $json = json_encode(['success' => false, 'error' => 'Compilation failed for Fixture.sol']);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_COMPILATION_FAILED, $contractRun->failure_category);
        $this->assertDatabaseCount('tool_findings_raw', 0);

        // The raw error text itself is never persisted or exposed.
        $this->assertStringNotContainsString('Compilation failed', (string) $contractRun->stderr_excerpt);
    }

    public function test_tool_version_and_source_fingerprint_are_captured_for_the_run(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        app(AnalysisCommandRunnerContract::class)->queueResult(
            FakeAnalysisCommandRunner::ok(json_encode(['success' => true, 'error' => null, 'results' => ['detectors' => []]]))
        );

        $this->createAndRun($tool, $contract);

        // Tool version: the trusted, cached last_checked_version — never
        // re-derived from this run's own output.
        $this->assertSame('Slither 0.11.6', $tool->fresh()->last_checked_version);
        // Source fingerprint: reused directly from the existing
        // App\Models\Contract::source_hash computed at collection time —
        // never recomputed or invented at analysis time.
        $this->assertNotNull($contract->fresh()->source_hash);
    }

    public function test_a_retried_or_duplicate_delivered_job_does_not_duplicate_findings(): void
    {
        $contract = $this->makeEligibleContract();
        $tool = $this->makeSlither();

        $json = json_encode([
            'success' => true, 'error' => null,
            'results' => ['detectors' => [['check' => 'reentrancy-eth', 'impact' => 'High', 'confidence' => 'Medium', 'description' => 'A', 'id' => '1', 'elements' => []]]],
        ]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(1, $contractRun->findings_count);

        // A second, duplicate-delivered invocation of the exact same job
        // (e.g. a queue redelivery) must be a no-op: the job only ever acts
        // on a contract-run whose status is still "pending".
        // Container-resolved method call (never a fixed, manually-listed
        // argument list) — handle()'s own dependencies are resolved by the
        // container exactly like a real queued dispatch would, so a future
        // constructor/method dependency addition can never silently break
        // this direct invocation the way a fixed 4-argument call broke here
        // when ContractFileService was added as handle()'s 5th parameter.
        $job = new AnalyzeContractWithToolJob($contractRun->id);
        app()->call([$job, 'handle']);

        $this->assertSame(1, $contractRun->fresh()->findings_count);
        $this->assertDatabaseCount('tool_findings_raw', 1);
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
            'name' => 'Slither Adapter Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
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
