<?php

namespace Tests\Feature;

use App\Jobs\RunCollectorJob;
use App\Models\Dataset;
use App\Services\CollectorService;
use App\Services\ContractImportService;
use App\Services\SystemSettingsService;
use App\Services\VerificationReportService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Process;
use Mockery;
use Tests\TestCase;

/**
 * Covers the collector-failure diagnostics added to RunCollectorJob: real
 * exit code / stderr / stdout capture, safe redaction of the Etherscan API
 * key, truncation of long output, and translated failure_message
 * categorization. Does not touch collector/collect_etherscan.py or change
 * any collection logic — CollectorService::buildCommand() is exercised
 * exactly as-is; only the *process result* is faked via Process::fake(), a
 * first-party Laravel testing feature.
 */
class CollectorFailureDiagnosticsTest extends TestCase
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

    public function test_process_failure_logs_the_real_exit_code(): void
    {
        Log::spy();
        Process::fake([
            '*' => Process::result(errorOutput: 'something went wrong', exitCode: 7),
        ]);

        $dataset = $this->runJobAgainstFakeProcess();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return $message === 'Collector process exited with a failure code'
                    && $context['exit_code'] === 7;
            });

        $this->assertSame(Dataset::STATUS_FAILED, $dataset->fresh()->status);
    }

    public function test_safe_stderr_is_captured_in_the_log(): void
    {
        Log::spy();
        Process::fake([
            '*' => Process::result(errorOutput: 'Traceback: something specific broke', exitCode: 1),
        ]);

        $this->runJobAgainstFakeProcess();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                return str_contains($context['stderr'], 'Traceback: something specific broke');
            });
    }

    public function test_the_etherscan_api_key_never_appears_in_logs_or_the_failure_message(): void
    {
        $secretKey = 'super-secret-etherscan-key-abcdef123456';
        app(SystemSettingsService::class)->set('etherscan_api_key', $secretKey);

        Log::spy();
        Process::fake([
            '*' => Process::result(
                errorOutput: "requesting https://api.etherscan.io/v2/api?apikey={$secretKey} failed",
                exitCode: 1
            ),
        ]);

        $dataset = $this->runJobAgainstFakeProcess();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) use ($secretKey) {
                return ! str_contains($context['stderr'], $secretKey)
                    && ! str_contains($context['stdout_tail'], $secretKey)
                    && str_contains($context['stderr'], '[REDACTED]');
            });

        $this->assertStringNotContainsString($secretKey, (string) $dataset->fresh()->failure_message);
    }

    public function test_long_stderr_is_truncated_before_being_logged(): void
    {
        Log::spy();
        $longStderr = str_repeat('x', 5000);

        Process::fake([
            '*' => Process::result(errorOutput: $longStderr, exitCode: 1),
        ]);

        $this->runJobAgainstFakeProcess();

        Log::shouldHaveReceived('error')
            ->once()
            ->withArgs(function (string $message, array $context) {
                // Capped: not the full 5000-char string, and clearly marked
                // as truncated rather than silently cut off.
                return strlen($context['stderr']) < 5000
                    && str_starts_with($context['stderr'], '[...truncated...] ');
            });
    }

    public function test_a_missing_python_dependency_produces_a_safe_categorized_message(): void
    {
        Process::fake([
            '*' => Process::result(
                errorOutput: "Traceback (most recent call last):\n  File \"collect_etherscan.py\", line 33, in <module>\n    import requests\nModuleNotFoundError: No module named 'requests'",
                exitCode: 1
            ),
        ]);

        $dataset = $this->runJobAgainstFakeProcess();

        $dataset->refresh();

        $this->assertSame(__('app.collect_failure_dependency_missing'), $dataset->failure_message);
        $this->assertStringNotContainsString('Traceback', $dataset->failure_message);
        $this->assertStringNotContainsString('ModuleNotFoundError', $dataset->failure_message);
    }

    public function test_a_successful_run_is_unaffected_by_the_new_diagnostics(): void
    {
        Log::spy();
        Process::fake([
            '*' => Process::result(output: 'done', exitCode: 0),
        ]);

        $dataset = $this->runJobAgainstFakeProcess();
        $dataset->refresh();

        $this->assertSame(Dataset::STATUS_COMPLETED, $dataset->status);
        $this->assertNotNull($dataset->completed_at);
        Log::shouldNotHaveReceived('error');
    }

    /**
     * Common setup for every test above: a queued, fully-configured dataset
     * run through RunCollectorJob::handle() directly (bypassing the real
     * queue, same pattern as DatasetDraftWorkflowTest::
     * test_run_collector_job_does_not_run_when_dataset_is_cancelled). Only
     * CollectorService::isConfigured() is faked — every other method
     * (buildCommand(), start(), apiKey(), ...) runs for real, so the
     * command actually sent to Process::fake() is the real one.
     */
    private function runJobAgainstFakeProcess(): Dataset
    {
        $this->fakeCollectorAsConfigured();

        $dataset = Dataset::create([
            'name' => 'Diagnostics Test '.uniqid(),
            'status' => Dataset::STATUS_QUEUED,
            'target_count' => 5,
        ]);

        // RunCollectorJob writes its output folder for real (mkdir), via
        // CollectorService::prepareOutputDirectory() — not mocked, since
        // only isConfigured() was intercepted above. Track it so tearDown()
        // removes it regardless of outcome.
        $this->pathsToCleanUp[] = storage_path('app/datasets/'.sprintf('dataset_%03d', $dataset->id));

        $job = new RunCollectorJob($dataset->id);
        $job->handle(app(CollectorService::class), app(ContractImportService::class), app(VerificationReportService::class));

        return $dataset;
    }

    /**
     * Replaces the container's CollectorService binding with a mock that
     * fakes only isConfigured() — every other method (start(), apiKey(),
     * buildCommand(), pythonExecutable(), scriptPath()) keeps running its
     * real, original implementation.
     *
     * This deliberately does NOT use Laravel's $this->partialMock() /
     * Mockery::mock(ClassName::class)->makePartial() helper here. That
     * form instantiates the mock via reflection *without ever calling the
     * real constructor*, so CollectorService's typed, constructor-promoted
     * `private readonly SystemSettingsService $settings` property is left
     * completely uninitialized. As long as the test only touches the one
     * faked method, nothing goes wrong — but the moment a *real* method
     * that reads `$this->settings` runs (apiKey(), pythonExecutable(),
     * scriptPath(), all called for real by start()/buildCommand() in these
     * tests), PHP throws "must not be accessed before initialization".
     * That is a property of how the object was *constructed for this test*
     * — CollectorService's constructor and its non-nullable typed
     * dependency are correct production code and are not weakened here.
     *
     * The fix is to build the mock via Mockery's "explicit partial mock"
     * syntax — `ClassName[methodToFake]` together with a real constructor
     * argument array — which makes Mockery actually call
     * `new CollectorService($settings)` (see Mockery\Container::mock():
     * an array argument that isn't itself a set of method-name =>
     * return-value pairs is treated as constructor arguments, and passing
     * one is what tells Mockery *not* to skip the constructor). Only the
     * method(s) named inside the brackets become mockable; everything else
     * falls through to the real, fully-constructed object.
     */
    private function fakeCollectorAsConfigured(): void
    {
        $mock = Mockery::mock(
            CollectorService::class.'[isConfigured]',
            [app(SystemSettingsService::class)]
        );
        $mock->shouldReceive('isConfigured')->andReturn(true);

        $this->app->instance(CollectorService::class, $mock);
    }
}
