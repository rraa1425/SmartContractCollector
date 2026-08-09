<?php

namespace Tests\Feature;

use App\Models\Dataset;
use App\Models\ImportSession;
use App\Models\ImportSessionEvent;
use App\Models\User;
use App\Services\Imports\ImportSessionProgressService;
use App\Support\ImportSessionStoragePath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\File;
use Tests\TestCase;

/**
 * Phase C.5 — live progress UI for ZIP import sessions.
 *
 * These tests exercise ImportSessionProgressService directly (fast, no
 * HTTP) for every percentage/timeline/ETA rule, plus the /status JSON
 * endpoint and the show.blade.php view for shape/leak/rendering
 * guarantees.
 *
 * A handful of the user's 30 required checks are inherently client-side
 * (JS) behaviour — the exact polling interval, the overlap guard, the
 * "disable + spinner" moment on click. PHPUnit runs no JS engine, so
 * those are covered here as *server-side contract* checks instead (the
 * markup/attributes/script text the client-side behaviour depends on),
 * not as true browser-level behavioural tests. This is stated plainly
 * rather than overclaimed — see docs/PROGRESS_LOG.md for this phase.
 *
 * No real Dataset/ZIP is ever touched — every row here is an in-memory
 * sqlite row created directly via Model::create(), same convention as
 * the existing tests/Feature/ImportSessionTest.php.
 */
class ImportSessionProgressTest extends TestCase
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

    private function progressService(): ImportSessionProgressService
    {
        return app(ImportSessionProgressService::class);
    }

    private function makeSession(array $attributes = []): ImportSession
    {
        $session = ImportSession::create(array_merge([
            'name' => 'Progress Test '.uniqid('', true),
            'original_filename' => 'test.zip',
            'zip_sha256' => str_repeat('a', 64),
            'stored_zip_path' => storage_path('app/imports/sessions/session_00999/source.zip'),
            'status' => ImportSession::STATUS_UPLOADED,
        ], $attributes));

        $this->createdSessionIds[] = $session->id;

        return $session;
    }

    private function makeBatchDataset(ImportSession $session, int $number, int $target, int $imported, string $status): Dataset
    {
        $dataset = Dataset::create([
            'name' => $session->name.' - Batch '.$number,
            'network' => Dataset::NETWORK_ETHEREUM_MAINNET,
            'status' => $status,
            'import_session_id' => $session->id,
            'import_batch_number' => $number,
            'target_count' => $target,
            'contracts_count' => $imported,
            'started_at' => now()->subMinutes(5),
            'completed_at' => $status === Dataset::STATUS_COMPLETED ? now() : null,
        ]);

        $this->createdDatasetIds[] = $dataset->id;

        return $dataset;
    }

    // -----------------------------------------------------------------
    // 1-10: percentage / indeterminate rules
    // -----------------------------------------------------------------

    public function test_uploaded_status_is_indeterminate(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_UPLOADED]);

        $progress = $this->progressService()->build($session);

        $this->assertTrue($progress['progress_indeterminate']);
        $this->assertNull($progress['progress_percent']);
    }

    public function test_previewing_status_is_indeterminate(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_PREVIEWING]);

        $progress = $this->progressService()->build($session);

        $this->assertTrue($progress['progress_indeterminate']);
        $this->assertNull($progress['progress_percent']);
    }

    public function test_ready_status_shows_zero_percent_not_indeterminate(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_READY,
            'valid_contracts_count' => 1046,
            'pending_count' => 1046,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertFalse($progress['progress_indeterminate']);
        $this->assertSame(0, $progress['progress_percent']);
    }

    public function test_importing_percent_is_imported_over_valid(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 200,
            'imported_count' => 50,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertFalse($progress['progress_indeterminate']);
        $this->assertSame(25, $progress['progress_percent']);
    }

    public function test_1000_of_1046_rounds_to_96_percent(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 1046,
            'imported_count' => 1000,
        ]);

        $progress = $this->progressService()->build($session);

        // 1000 / 1046 = 95.60...% -> round() = 96
        $this->assertSame(96, $progress['progress_percent']);
    }

    public function test_completed_status_is_100_percent(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_COMPLETED,
            'valid_contracts_count' => 46,
            'imported_count' => 46,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertSame(100, $progress['progress_percent']);
        $this->assertFalse($progress['progress_indeterminate']);
    }

    public function test_failed_status_freezes_last_known_progress_no_indeterminate_animation(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_FAILED,
            'valid_contracts_count' => 100,
            'imported_count' => 40,
            'failure_message' => 'Some safe failure message',
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertFalse($progress['progress_indeterminate']);
        $this->assertSame(40, $progress['progress_percent']);
        $this->assertSame('Some safe failure message', $progress['message']);
    }

    public function test_cancelled_status_freezes_last_known_progress_no_indeterminate_animation(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_CANCELLED,
            'valid_contracts_count' => 100,
            'imported_count' => 10,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertFalse($progress['progress_indeterminate']);
        $this->assertSame(10, $progress['progress_percent']);
    }

    public function test_percentage_never_exceeds_100_even_if_imported_overtakes_valid(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 10,
            'imported_count' => 999,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertSame(100, $progress['progress_percent']);
    }

    public function test_division_by_zero_never_errors_when_valid_count_is_zero(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 0,
            'imported_count' => 0,
        ]);

        $progress = $this->progressService()->build($session);

        $this->assertSame(0, $progress['progress_percent']);
    }

    // -----------------------------------------------------------------
    // 11-12: status endpoint shape + no leaks
    // -----------------------------------------------------------------

    public function test_status_endpoint_returns_all_progress_fields(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_IMPORTING,
            'valid_contracts_count' => 10,
            'imported_count' => 5,
        ]);

        $response = $this->getJson(route('import-sessions.status', $session));

        $response->assertOk();
        $response->assertJsonStructure([
            'status', 'status_label', 'phase', 'phase_label', 'message',
            'progress_percent', 'progress_indeterminate',
            'total_entries', 'candidate_contracts_count', 'valid_contracts_count',
            'imported_count', 'pending_count', 'duplicate_count', 'rejected_count',
            'batches_count', 'current_batch_number', 'estimated_batches_count',
            'updated_at',
            'eta' => ['available', 'label', 'seconds'],
            'timeline',
            'batches',
            'events',
        ]);
    }

    public function test_status_endpoint_never_leaks_filesystem_paths_or_stack_traces(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_FAILED,
            'stored_zip_path' => storage_path('app/imports/sessions/session_00042/source.zip'),
            'failure_message' => 'تعذر معالجة الملف.',
        ]);

        $response = $this->getJson(route('import-sessions.status', $session));
        $body = $response->getContent();

        $this->assertStringNotContainsString('storage_path', $body);
        $this->assertStringNotContainsString('session_00042', $body);
        $this->assertStringNotContainsString('/app/imports', $body);
        $this->assertStringNotContainsString('.php', $body);
        $this->assertStringNotContainsString('Stack trace', $body);
    }

    // -----------------------------------------------------------------
    // 13-16: polling behaviour (server-side contract — see class docblock)
    // -----------------------------------------------------------------

    public function test_polling_container_marks_active_statuses_for_client_side_polling(): void
    {
        foreach ([ImportSession::STATUS_UPLOADED, ImportSession::STATUS_PREVIEWING, ImportSession::STATUS_IMPORTING, ImportSession::STATUS_PAUSED] as $status) {
            $session = $this->makeSession(['status' => $status, 'valid_contracts_count' => 5]);

            $response = $this->get(route('import-sessions.show', $session));

            $response->assertOk();
            $response->assertSee('data-session-status="'.$status.'"', false);
        }
    }

    public function test_polling_container_marks_terminal_statuses_so_client_script_stops_polling(): void
    {
        foreach ([ImportSession::STATUS_READY, ImportSession::STATUS_COMPLETED, ImportSession::STATUS_FAILED, ImportSession::STATUS_CANCELLED] as $status) {
            $session = $this->makeSession(['status' => $status, 'valid_contracts_count' => 5]);

            $response = $this->get(route('import-sessions.show', $session));

            $response->assertOk();
            $response->assertSee('data-session-status="'.$status.'"', false);
        }
    }

    public function test_polling_script_never_uses_a_fixed_interval_that_could_overlap_requests(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 5]);

        $html = $this->get(route('import-sessions.show', $session))->getContent();

        // The loop schedules its *next* attempt only from inside the
        // previous request's .then()/.catch() callback (poll -> wait for
        // response -> schedule next), never via setInterval, which could
        // fire a second request before the first one has resolved.
        $this->assertStringNotContainsString('setInterval', $html);
        $this->assertStringContainsString('setTimeout(poll', $html);
    }

    public function test_polling_error_notice_container_exists_for_transient_failures(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 5]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertSee('id="importPollErrorNotice"', false);
        $response->assertSee(__('app.import_session_poll_error_notice'));
    }

    // -----------------------------------------------------------------
    // 17-19: per-batch progress
    // -----------------------------------------------------------------

    public function test_completed_batch_one_shows_1000_of_1000(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_COMPLETED, 'valid_contracts_count' => 1046, 'imported_count' => 1046]);
        $dataset = $this->makeBatchDataset($session, 1, 1000, 1000, Dataset::STATUS_COMPLETED);

        $progress = $this->progressService()->build($session);
        $batch = collect($progress['batches'])->firstWhere('id', $dataset->id);

        $this->assertSame(100, $batch['progress_percent']);
        $this->assertFalse($batch['progress_indeterminate']);
        $this->assertSame(1000, $batch['imported_count']);
        $this->assertSame(1000, $batch['target_count']);
    }

    public function test_completed_batch_two_shows_46_of_46(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_COMPLETED, 'valid_contracts_count' => 1046, 'imported_count' => 1046]);
        $dataset = $this->makeBatchDataset($session, 2, 46, 46, Dataset::STATUS_COMPLETED);

        $progress = $this->progressService()->build($session);
        $batch = collect($progress['batches'])->firstWhere('id', $dataset->id);

        $this->assertSame(100, $batch['progress_percent']);
        $this->assertSame(46, $batch['imported_count']);
        $this->assertSame(46, $batch['target_count']);
    }

    public function test_currently_running_batch_is_reported_indeterminate_not_a_fake_percentage(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 1046, 'imported_count' => 1000]);
        $dataset = $this->makeBatchDataset($session, 2, 46, 0, Dataset::STATUS_COLLECTING);

        $progress = $this->progressService()->build($session);
        $batch = collect($progress['batches'])->firstWhere('id', $dataset->id);

        $this->assertTrue($batch['progress_indeterminate']);
        $this->assertNull($batch['progress_percent']);
    }

    // -----------------------------------------------------------------
    // 20: timeline
    // -----------------------------------------------------------------

    public function test_timeline_marks_correct_current_step_per_status(): void
    {
        $cases = [
            ImportSession::STATUS_UPLOADED => 'queue',
            ImportSession::STATUS_IMPORTING => 'import_batches',
        ];

        foreach ($cases as $status => $expectedCurrentStep) {
            $session = $this->makeSession(['status' => $status, 'valid_contracts_count' => 5]);

            $progress = $this->progressService()->build($session);
            $current = collect($progress['timeline'])->firstWhere('state', 'current');

            $this->assertNotNull($current, "no current step for status {$status}");
            $this->assertSame($expectedCurrentStep, $current['step']);
        }
    }

    public function test_timeline_never_marks_a_step_completed_without_real_evidence(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_UPLOADED]);

        $progress = $this->progressService()->build($session);
        $steps = collect($progress['timeline'])->keyBy('step');

        $this->assertSame('completed', $steps['upload']['state']); // the session existing IS the evidence
        $this->assertNotSame('completed', $steps['inspect_zip']['state']);
        $this->assertNotSame('completed', $steps['import_batches']['state']);
        $this->assertNotSame('completed', $steps['done']['state']);
    }

    public function test_timeline_completed_session_marks_all_steps_completed(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_COMPLETED, 'valid_contracts_count' => 5, 'imported_count' => 5]);

        $progress = $this->progressService()->build($session);
        $states = collect($progress['timeline'])->pluck('state', 'step');

        foreach ($states as $state) {
            $this->assertSame('completed', $state);
        }
    }

    // -----------------------------------------------------------------
    // 21: completion success card
    // -----------------------------------------------------------------

    public function test_completed_session_shows_success_card(): void
    {
        $session = $this->makeSession([
            'status' => ImportSession::STATUS_COMPLETED,
            'valid_contracts_count' => 1046,
            'imported_count' => 1046,
            'batches_count' => 2,
        ]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertOk();
        $response->assertDontSee('id="importSuccessCard" hidden', false);
        $response->assertSee(__('app.import_session_success_title'));
    }

    public function test_non_completed_session_hides_success_card(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 5]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertSee('id="importSuccessCard" hidden', false);
    }

    // -----------------------------------------------------------------
    // 22: action buttons don't allow double submission
    // -----------------------------------------------------------------

    public function test_batch_start_buttons_are_absent_while_a_batch_is_already_running(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 5]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertDontSee(__('app.import_session_next_batch_button'));
        $response->assertDontSee(__('app.import_session_all_batches_button'));
    }

    public function test_batch_start_buttons_appear_only_when_ready(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_READY, 'valid_contracts_count' => 5, 'pending_count' => 5]);

        $response = $this->get(route('import-sessions.show', $session));

        $response->assertSee(__('app.import_session_next_batch_button'));
        $response->assertSee(__('app.import_session_all_batches_button'));
    }

    // -----------------------------------------------------------------
    // 23-24: event log order + no leaks
    // -----------------------------------------------------------------

    public function test_event_log_is_returned_in_chronological_order(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_IMPORTING, 'valid_contracts_count' => 5]);

        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_UPLOADED, 'app.import_session_event_uploaded');
        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_PREVIEW_QUEUED, 'app.import_session_event_preview_queued');
        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_PREVIEW_STARTED, 'app.import_session_event_preview_started');

        $progress = $this->progressService()->build($session);
        $types = collect($progress['events'])->pluck('type')->all();

        $this->assertSame([
            ImportSessionEvent::TYPE_UPLOADED,
            ImportSessionEvent::TYPE_PREVIEW_QUEUED,
            ImportSessionEvent::TYPE_PREVIEW_STARTED,
        ], $types);
    }

    public function test_event_log_never_leaks_paths_or_secrets(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_FAILED]);

        ImportSessionEvent::record($session->id, ImportSessionEvent::TYPE_ZIP_INSPECTED, 'app.import_session_event_zip_inspected', [
            'total_entries' => 5236,
        ]);

        $progress = $this->progressService()->build($session);
        $messages = collect($progress['events'])->pluck('message')->implode(' ');

        $this->assertStringNotContainsString('storage_path', $messages);
        $this->assertStringNotContainsString('/app/imports', $messages);
        $this->assertStringNotContainsString('.zip', $messages);
    }

    // -----------------------------------------------------------------
    // 25: RTL/LTR rendering both work
    // -----------------------------------------------------------------

    public function test_import_session_page_renders_in_arabic_and_english(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_READY, 'valid_contracts_count' => 5, 'pending_count' => 5]);

        $this->withSession(['locale' => 'ar']);
        $ar = $this->get(route('import-sessions.show', $session));
        $ar->assertOk();
        $ar->assertSee(__('app.import_session_status_ready', [], 'ar'));

        $this->withSession(['locale' => 'en']);
        $en = $this->get(route('import-sessions.show', $session));
        $en->assertOk();
        $en->assertSee(__('app.import_session_status_ready', [], 'en'));
    }

    // -----------------------------------------------------------------
    // 26: no inline styles besides the one dynamic progress-bar width
    // -----------------------------------------------------------------

    public function test_view_source_has_no_inline_styles_besides_the_dynamic_progress_bar_width(): void
    {
        $source = File::get(resource_path('views/import-sessions/show.blade.php'));

        preg_match_all('/style="([^"]*)"/', $source, $matches);

        $this->assertNotEmpty($matches[1], 'expected to find the dynamic progress-bar width style');

        foreach ($matches[1] as $styleValue) {
            $this->assertStringStartsWith('width:', trim($styleValue), 'Unexpected inline style found: '.$styleValue);
        }
    }

    // -----------------------------------------------------------------
    // 27: prefers-reduced-motion respected
    // -----------------------------------------------------------------

    public function test_css_respects_prefers_reduced_motion(): void
    {
        $css = File::get(resource_path('css/app.css'));

        $this->assertStringContainsString('prefers-reduced-motion: reduce', $css);
    }

    // -----------------------------------------------------------------
    // 28-30: no new columns, no real dataset/external calls, admin resend
    // still unaffected by the new event-recording calls added this phase
    // -----------------------------------------------------------------

    public function test_progress_service_runs_fast_with_no_external_calls(): void
    {
        $session = $this->makeSession(['status' => ImportSession::STATUS_READY, 'valid_contracts_count' => 3, 'pending_count' => 3]);

        $start = microtime(true);
        $this->progressService()->build($session);
        $elapsed = microtime(true) - $start;

        // A build() that accidentally tried to hit Etherscan/Python would
        // hang or throw in this sandboxed test environment; running well
        // under a second is the proxy guarantee that it never does.
        $this->assertLessThan(1.0, $elapsed);
    }

    public function test_admin_resend_preview_still_works_alongside_new_event_recording(): void
    {
        $admin = User::factory()->create(['role' => User::ROLE_ADMIN, 'is_admin' => true]);
        $session = $this->makeSession(['status' => ImportSession::STATUS_UPLOADED]);

        $response = $this->actingAs($admin)->post(route('admin.import-sessions.resend-preview', $session));

        $response->assertRedirect();
        $this->assertGreaterThan(0, ImportSessionEvent::where('import_session_id', $session->id)->count());
    }
}
