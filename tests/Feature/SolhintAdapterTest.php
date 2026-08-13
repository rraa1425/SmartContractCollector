<?php

namespace Tests\Feature;

use App\Jobs\Analysis\AnalyzeContractWithToolJob;
use App\Models\AnalysisBatch;
use App\Models\AnalysisContractRun;
use App\Models\AnalysisRun;
use App\Models\AnalysisTool;
use App\Models\Contract;
use App\Models\Dataset;
use App\Models\User;
use App\Services\Analysis\AnalysisCommandRunnerContract;
use App\Services\Analysis\AnalysisDashboardService;
use App\Services\Analysis\AnalysisRunService;
use App\Services\Analysis\ContractAnalysisStateResolver;
use App\Services\Analysis\FindingNormalizationService;
use App\Services\Analysis\ToolRawOutputParser;
use App\Services\Analysis\AnalysisToolRegistry;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Queue;
use Tests\Support\FakeAnalysisCommandRunner;
use Tests\TestCase;

/**
 * Covers the real Solhint integration — the second operational adapter
 * after Slither (see App\Services\Analysis\AnalysisToolRegistry::
 * knownTools()/additionalArguments(), App\Services\Analysis\
 * ToolRawOutputParser::parseSolhintOutput(), and App\Jobs\Analysis\
 * AnalyzeContractWithToolJob's tool-aware command/parsing branches for
 * 'solhint'). Every test runs through the real job pipeline against
 * App\Services\Analysis\AnalysisCommandRunnerContract's fake — no real
 * Solhint process is ever spawned. QUEUE_CONNECTION=sync (phpunit.xml)
 * makes AnalysisRunService::dispatch() execute the whole batch inline,
 * same convention as SlitherAdapterTest.php.
 */
class SolhintAdapterTest extends TestCase
{
    use RefreshDatabase;

    /** @var list<string> */
    private array $dirsToCleanUp = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ValidateCsrfToken::class);
    }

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
    // Registry: catalogue entry, availability, safe command arguments
    // ---------------------------------------------------------------

    public function test_solhint_is_a_known_catalogue_entry_with_the_expected_shape(): void
    {
        $definition = collect(AnalysisToolRegistry::knownTools())->firstWhere('key', 'solhint');

        $this->assertNotNull($definition);
        $this->assertSame(AnalysisTool::GROUP_A, $definition['group_key']);
        $this->assertSame(AnalysisTool::TYPE_LINTER, $definition['tool_type']);
        $this->assertSame(AnalysisTool::DRIVER_LOCAL_PROCESS, $definition['execution_driver']);
        $this->assertSame('--version', $definition['version_command']);
        $this->assertSame(60, $definition['default_timeout_seconds']);
    }

    public function test_solhint_gets_the_formatter_json_flag(): void
    {
        $registry = app(AnalysisToolRegistry::class);
        $tool = $this->makeSolhint();

        $this->assertSame(['--formatter', 'json'], $registry->additionalArguments($tool));
    }

    public function test_a_missing_solhint_executable_is_reported_as_missing(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::commandNotFound());

        $registry = app(AnalysisToolRegistry::class);
        $tool = $this->makeSolhint(['last_checked_status' => AnalysisTool::STATUS_UNKNOWN]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_MISSING, $result['status']);
        $this->assertSame(AnalysisTool::STATUS_MISSING, $tool->fresh()->last_checked_status);
    }

    public function test_the_configured_executable_path_is_used_for_the_version_check(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("3.6.2\n"));

        $registry = app(AnalysisToolRegistry::class);
        $tool = $this->makeSolhint(['executable_path' => 'C:\\tools\\solhint\\solhint.cmd']);

        $registry->checkAvailability($tool);

        $this->assertSame(['C:\\tools\\solhint\\solhint.cmd', '--version'], $runner->calls[0]['command']);
    }

    public function test_successful_version_detection_reports_available_with_the_real_version(): void
    {
        $runner = app(AnalysisCommandRunnerContract::class);
        $runner->queueResult(FakeAnalysisCommandRunner::ok("3.6.2\n"));

        $registry = app(AnalysisToolRegistry::class);
        $tool = $this->makeSolhint(['last_checked_status' => AnalysisTool::STATUS_UNKNOWN, 'last_checked_version' => null]);

        $result = $registry->checkAvailability($tool);

        $this->assertSame(AnalysisTool::STATUS_AVAILABLE, $result['status']);
        $this->assertSame('3.6.2', $result['version']);
        $this->assertTrue($registry->isReady($tool->fresh()));
    }

    public function test_safe_command_places_the_formatter_flags_before_the_target_files(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $this->createAndRun($tool, $contract);

        $runner = app(AnalysisCommandRunnerContract::class);
        $command = $runner->calls[0]['command'];

        $this->assertSame($tool->executable_path, $command[0]);
        $this->assertSame(['--formatter', 'json'], array_slice($command, 1, 2));
        $this->assertStringEndsWith('Fixture.sol', $command[3]);
        $this->assertCount(4, $command);
    }

    public function test_multiple_solidity_files_are_all_passed_as_separate_arguments(): void
    {
        $contract = $this->makeEligibleContract([
            'A.sol' => 'contract A {}',
            'B.sol' => 'contract B {}',
        ]);
        $tool = $this->makeSolhint();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $this->createAndRun($tool, $contract);

        $command = app(AnalysisCommandRunnerContract::class)->calls[0]['command'];
        $targets = array_slice($command, 3);

        $this->assertCount(2, $targets);
        $this->assertTrue(collect($targets)->contains(fn ($p) => str_ends_with($p, 'A.sol')));
        $this->assertTrue(collect($targets)->contains(fn ($p) => str_ends_with($p, 'B.sol')));
    }

    public function test_nested_import_relative_paths_are_preserved(): void
    {
        // Fixture.sol imports ./lib/Lib.sol — the real on-disk nesting must
        // survive into the resolved command arguments unchanged (never
        // flattened into one directory), so solc's own relative-import
        // resolution (based on each file's own path, not the process cwd)
        // keeps working exactly as it already does for Slither's `.`
        // directory-wide target.
        $contract = $this->makeEligibleContract([
            'Fixture.sol' => 'import "./lib/Lib.sol"; contract Fixture {}',
            'lib/Lib.sol' => 'contract Lib {}',
        ]);
        $tool = $this->makeSolhint();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('[]'));

        $this->createAndRun($tool, $contract);

        $command = app(AnalysisCommandRunnerContract::class)->calls[0]['command'];
        $targets = array_slice($command, 3);

        $fixture = collect($targets)->first(fn ($p) => str_ends_with(str_replace('\\', '/', $p), '/sources/Fixture.sol'));
        $lib = collect($targets)->first(fn ($p) => str_ends_with(str_replace('\\', '/', $p), '/sources/lib/Lib.sol'));

        $this->assertNotNull($fixture);
        $this->assertNotNull($lib);
        // Both real paths still share the same parent directory nesting —
        // Lib.sol is genuinely inside Fixture.sol's own "lib" subdirectory.
        $this->assertSame(dirname(str_replace('\\', '/', $fixture)).'/lib', dirname(str_replace('\\', '/', $lib)));
    }

    public function test_path_traversal_source_file_is_never_resolved_and_run_fails_as_missing_source(): void
    {
        $contract = $this->makeEligibleContractWithRawSourceFiles(['../../evil.sol']);
        $tool = $this->makeSolhint();

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_MISSING_SOURCE, $contractRun->failure_category);
        // Never even attempted to run Solhint with an unresolved target.
        $this->assertCount(0, app(AnalysisCommandRunnerContract::class)->calls);
    }

    // ---------------------------------------------------------------
    // Parser: Solhint's real JSON schema
    // ---------------------------------------------------------------

    public function test_valid_json_with_zero_findings_is_a_successful_empty_result(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSolhintOutput('[]');

        $this->assertTrue($parsed['ok']);
        $this->assertSame([], $parsed['findings']);
    }

    public function test_json_with_warnings_and_errors_is_parsed_into_the_generic_raw_finding_shape(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $json = json_encode([[
            'filePath' => 'Fixture.sol',
            'messages' => [
                ['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'Possible reentrancy', 'line' => 10, 'column' => 5, 'endLine' => 10, 'endColumn' => 20],
                ['ruleId' => 'func-visibility', 'severity' => 1, 'message' => 'Explicitly mark visibility', 'line' => 3, 'column' => 1],
            ],
            'errorCount' => 1,
            'warningCount' => 1,
        ]]);

        $parsed = $parser->parseSolhintOutput($json);

        $this->assertTrue($parsed['ok']);
        $this->assertCount(2, $parsed['findings']);

        $error = $parsed['findings'][0];
        $this->assertSame('reentrancy', $error['raw_category']);
        $this->assertSame('error', $error['raw_severity']);
        $this->assertSame('Possible reentrancy', $error['raw_message']);
        $this->assertSame('Fixture.sol', $error['raw_location']['file_path']);
        $this->assertSame(10, $error['raw_location']['line']);
        $this->assertSame(10, $error['raw_location']['line_end']);
        $this->assertSame(20, $error['raw_location']['end_column']);

        $warning = $parsed['findings'][1];
        $this->assertSame('func-visibility', $warning['raw_category']);
        $this->assertSame('warning', $warning['raw_severity']);
    }

    public function test_parser_supports_multiple_source_files_in_one_report(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $json = json_encode([
            ['filePath' => 'A.sol', 'messages' => [['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'x', 'line' => 1]]],
            ['filePath' => 'B.sol', 'messages' => [['ruleId' => 'not-rely-on-time', 'severity' => 1, 'message' => 'y', 'line' => 2]]],
        ]);

        $parsed = $parser->parseSolhintOutput($json);

        $this->assertTrue($parsed['ok']);
        $this->assertCount(2, $parsed['findings']);
        $this->assertSame('A.sol', $parsed['findings'][0]['raw_location']['file_path']);
        $this->assertSame('B.sol', $parsed['findings'][1]['raw_location']['file_path']);
    }

    public function test_malformed_json_is_a_safe_parse_failure(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $parsed = $parser->parseSolhintOutput('not valid json {{{');

        $this->assertFalse($parsed['ok']);
        $this->assertSame('invalid_output', $parsed['failureCategory']);
    }

    public function test_the_fingerprint_hash_is_stable_for_identical_input(): void
    {
        $parser = app(ToolRawOutputParser::class);

        $json = json_encode([[
            'filePath' => 'Fixture.sol',
            'messages' => [['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'Possible reentrancy', 'line' => 10, 'column' => 5]],
        ]]);

        $first = $parser->parseSolhintOutput($json)['findings'][0]['raw_finding_key'];
        $second = $parser->parseSolhintOutput($json)['findings'][0]['raw_finding_key'];

        $this->assertNotNull($first);
        $this->assertSame($first, $second);
    }

    // ---------------------------------------------------------------
    // Job pipeline: exit-code semantics, timeout, dedup
    // ---------------------------------------------------------------

    public function test_a_nonzero_exit_code_with_a_valid_findings_json_body_still_succeeds(): void
    {
        // The Solhint equivalent of Slither's own --fail-none test: Solhint
        // exits non-zero whenever it finds an error-severity message, which
        // must never be treated as this application's own definition of
        // "the tool failed" — only valid JSON on stdout decides that (see
        // App\Services\Analysis\ToolRawOutputParser::parseSolhintOutput()).
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        $json = json_encode([['filePath' => 'Fixture.sol', 'messages' => [['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'x', 'line' => 1]]]]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::failed($json, '', 1));

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_SUCCEEDED, $contractRun->status);
        $this->assertSame(1, $contractRun->findings_count);
    }

    public function test_a_timeout_is_treated_as_a_tool_failure(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::timedOut());

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_TIMEOUT, $contractRun->failure_category);
    }

    public function test_malformed_stdout_fails_the_run_as_invalid_output(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok('not json at all'));

        $run = $this->createAndRun($tool, $contract);

        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(AnalysisContractRun::STATUS_FAILED, $contractRun->status);
        $this->assertSame(AnalysisContractRun::FAILURE_INVALID_OUTPUT, $contractRun->failure_category);
    }

    public function test_a_retried_or_duplicate_delivered_job_does_not_duplicate_findings(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        $json = json_encode([['filePath' => 'Fixture.sol', 'messages' => [['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'x', 'line' => 1]]]]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);
        $contractRun = AnalysisContractRun::where('analysis_run_id', $run->id)->firstOrFail();
        $this->assertSame(1, $contractRun->findings_count);

        // Container-resolved method call (never a fixed, manually-listed
        // argument list) — handle()'s own dependencies are resolved by the
        // container exactly like a real queued dispatch would, so a future
        // constructor/method dependency addition can never silently break
        // this direct invocation.
        $job = new AnalyzeContractWithToolJob($contractRun->id);
        app()->call([$job, 'handle']);

        $this->assertSame(1, $contractRun->fresh()->findings_count);
        $this->assertDatabaseCount('tool_findings_raw', 1);
    }

    // ---------------------------------------------------------------
    // Severity normalization (shared FindingNormalizationService::SEVERITY_MAP)
    // ---------------------------------------------------------------

    public function test_error_and_warning_severities_normalize_into_canonical_values(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint();

        $json = json_encode([['filePath' => 'Fixture.sol', 'messages' => [
            ['ruleId' => 'reentrancy', 'severity' => 2, 'message' => 'err', 'line' => 1],
            ['ruleId' => 'not-rely-on-time', 'severity' => 1, 'message' => 'warn', 'line' => 2],
        ]]]);
        app(AnalysisCommandRunnerContract::class)->queueResult(FakeAnalysisCommandRunner::ok($json));

        $run = $this->createAndRun($tool, $contract);

        app(FindingNormalizationService::class)->normalizeForRun($run->fresh());

        $this->assertDatabaseHas('normalized_findings', [
            'category_code' => 'reentrancy',
            'severity' => 'high',
        ]);
        $this->assertDatabaseHas('normalized_findings', [
            'category_code' => 'not-rely-on-time',
            'severity' => 'medium',
        ]);
    }

    // ---------------------------------------------------------------
    // Selection / eligibility / batching alongside Slither
    // ---------------------------------------------------------------

    public function test_solhint_is_an_operational_tool_key(): void
    {
        $this->assertContains('solhint', ContractAnalysisStateResolver::OPERATIONAL_TOOL_KEYS);
    }

    public function test_an_unavailable_solhint_tool_is_never_eligible(): void
    {
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}']);
        $tool = $this->makeSolhint(['last_checked_status' => AnalysisTool::STATUS_MISSING]);

        $eligibility = app(ContractAnalysisStateResolver::class)->eligibility($contract, $tool);

        $this->assertFalse($eligibility['eligible']);
        $this->assertSame('tool_not_ready', $eligibility['reason']);
    }

    public function test_an_unavailable_solhint_tool_is_dropped_from_analysis_operations_submission(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}'], $dataset);
        $unavailableSolhint = $this->makeSolhint(['last_checked_status' => AnalysisTool::STATUS_MISSING]);

        $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'missing_only',
            'tool_ids' => [$unavailableSolhint->id],
        ]);

        $this->assertDatabaseMissing('analysis_runs', ['analysis_tool_id' => $unavailableSolhint->id]);
    }

    public function test_available_solhint_can_run_alongside_slither_in_one_batch(): void
    {
        Queue::fake();
        $admin = $this->makeAdmin();
        $dataset = $this->makeDataset();
        $contract = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}'], $dataset);
        $slither = $this->makeReadySlither();
        $solhint = $this->makeSolhint();

        $response = $this->actingAs($admin)->post(route('admin.analysis-operations.store'), [
            'dataset_id' => $dataset->id,
            'scope' => 'missing_only',
            'tool_ids' => [$slither->id, $solhint->id],
        ]);

        $response->assertRedirect();

        $runs = AnalysisRun::query()->where('dataset_id', $dataset->id)->get();
        $this->assertSame(2, $runs->count());
        $this->assertSame(['slither', 'solhint'], $runs->pluck('tool.key')->sort()->values()->all());

        $batchIds = $runs->pluck('analysis_batch_id')->unique();
        $this->assertCount(1, $batchIds);
        $this->assertNotNull($batchIds->first());
    }

    public function test_batch_progress_aggregates_slither_and_solhint_together(): void
    {
        $dataset = $this->makeDataset();
        $slither = $this->makeReadySlither();
        $solhint = $this->makeSolhint();

        $contract1 = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}'], $dataset);
        $contract2 = $this->makeEligibleContract(['Fixture.sol' => 'contract Fixture {}'], $dataset);

        $runA = $this->makeTerminalRun($slither, $dataset, $contract1, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $runB = $this->makeTerminalRun($solhint, $dataset, $contract1, AnalysisContractRun::STATUS_SUCCEEDED, AnalysisRun::STATUS_COMPLETED);
        $runC = $this->makeTerminalRun($slither, $dataset, $contract2, AnalysisContractRun::STATUS_FAILED, AnalysisRun::STATUS_FAILED);
        $runD = $this->makeTerminalRun($solhint, $dataset, $contract2, AnalysisContractRun::STATUS_RUNNING, AnalysisRun::STATUS_RUNNING);

        $batch = AnalysisBatch::create(['dataset_id' => $dataset->id, 'runs_total' => 4, 'config_snapshot' => []]);
        AnalysisRun::query()->whereIn('id', [$runA->id, $runB->id, $runC->id, $runD->id])->update(['analysis_batch_id' => $batch->id]);

        $progress = app(AnalysisDashboardService::class)->batchProgress($batch->fresh());

        $this->assertSame(4, $progress['total']);
        $this->assertSame(2, $progress['completed']);
        $this->assertSame(1, $progress['failed']);
        $this->assertSame(1, $progress['running']);
        $this->assertSame('running', $progress['status']);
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

    private function makeAdmin(): User
    {
        return User::factory()->create(['role' => User::ROLE_ADMIN, 'is_active' => true]);
    }

    private function makeSolhint(array $overrides = []): AnalysisTool
    {
        return AnalysisTool::create(array_merge([
            'key' => 'solhint', 'name' => 'Solhint', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_LINTER, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/solhint', 'version_command' => '--version', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Solhint 3.6.2',
            'default_timeout_seconds' => 60,
        ], $overrides));
    }

    private function makeReadySlither(): AnalysisTool
    {
        return AnalysisTool::create([
            'key' => 'slither', 'name' => 'Slither', 'group_key' => AnalysisTool::GROUP_A,
            'tool_type' => AnalysisTool::TYPE_STATIC, 'execution_driver' => AnalysisTool::DRIVER_LOCAL_PROCESS,
            'executable_path' => '/usr/local/bin/slither', 'is_enabled' => true,
            'last_checked_status' => AnalysisTool::STATUS_AVAILABLE, 'last_checked_version' => 'Slither 0.11.6',
        ]);
    }

    private function makeDataset(): Dataset
    {
        return Dataset::create([
            'name' => 'Solhint Adapter Test '.uniqid(), 'status' => Dataset::STATUS_COMPLETED,
            'target_count' => 1, 'completed_at' => now(),
        ]);
    }

    /**
     * Materializes files under contracts/{address}/sources/{relative} and
     * registers source_files as 'contracts/{address}/sources/{relative}' —
     * the exact same convention App\Services\Imports\ContractFileDiscovery::
     * sourceFiles() writes for a real collected/imported contract (relative
     * to the *dataset* path, not the contract's own folder). App\Services\
     * ContractFileService::resolveSourceFile() (reused by
     * App\Jobs\Analysis\AnalyzeContractWithToolJob for Solhint's target file
     * list) only resolves entries in exactly this shape.
     *
     * @param  array<string, string>  $files  relative path (inside sources/) => file contents
     */
    private function makeEligibleContract(array $files, ?Dataset $dataset = null): Contract
    {
        $dataset ??= $this->makeDataset();
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        $sourcesDir = $outputPath.'/contracts/'.$address.'/sources';

        $sourceFileEntries = [];

        foreach ($files as $relative => $contents) {
            $target = $sourcesDir.'/'.$relative;
            File::ensureDirectoryExists(dirname($target));
            File::put($target, $contents);
            $sourceFileEntries[] = 'contracts/'.$address.'/sources/'.$relative;
        }

        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => $sourceFileEntries,
            'source_hash' => hash('sha256', implode('', $files)),
            'collected_at_utc' => now(),
        ]);
    }

    /**
     * A contract whose source_files entries are used verbatim, without this
     * helper materializing any real file on disk — for exercising
     * App\Services\ContractFileService's own traversal guard, which must
     * reject the path before ever touching the filesystem.
     *
     * @param  list<string>  $rawSourceFiles
     */
    private function makeEligibleContractWithRawSourceFiles(array $rawSourceFiles): Contract
    {
        $dataset = $this->makeDataset();
        $address = '0x'.substr(hash('sha256', uniqid('', true)), 0, 40);
        $outputPath = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));
        File::ensureDirectoryExists($outputPath.'/contracts/'.$address);
        $this->dirsToCleanUp[] = $outputPath;

        return Contract::create([
            'dataset_id' => $dataset->id,
            'address' => $address,
            'contract_name' => 'Fixture',
            'compiler_version' => 'v0.8.20+commit.a1b79de6',
            'verification_status' => 'Ready',
            'source_files' => $rawSourceFiles,
            'source_hash' => hash('sha256', 'traversal-fixture'),
            'collected_at_utc' => now(),
        ]);
    }

    private function makeTerminalRun(AnalysisTool $tool, Dataset $dataset, Contract $contract, string $contractRunStatus, string $runStatus): AnalysisRun
    {
        $run = app(AnalysisRunService::class)->createRun(
            $tool, AnalysisRun::TYPE_SINGLE_CONTRACT, $dataset, null, null, null, $contract
        );

        AnalysisContractRun::query()->where('analysis_run_id', $run->id)->update(['status' => $contractRunStatus]);
        $run->update(['status' => $runStatus]);

        return $run->fresh();
    }
}
