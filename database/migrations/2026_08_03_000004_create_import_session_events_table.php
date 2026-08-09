<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A small, append-only, real-time event log for one ImportSession —
 * written at the exact moments the existing preview/batch code already
 * reaches each milestone (see ImportSessionController::store()/cancel(),
 * PreviewDatasetImportJob::handle(), ImportSessionPreviewService::preview(),
 * ImportSessionBatchService::importNextBatch()). This is purely additive
 * logging — no import/batch business logic reads from or depends on this
 * table, so it can never change what gets imported or how batches are
 * split (Phase C.5 explicitly forbids changing either).
 *
 * message_key + context (safe values only — counts and batch numbers,
 * never a filesystem path) are stored instead of a pre-translated string,
 * so the event log renders correctly in whichever locale is active when
 * viewed, not the locale active at the moment the event was recorded.
 * Only created_at is tracked (no updated_at — a logged event is never
 * edited).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_session_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_session_id')->constrained()->cascadeOnDelete();
            $table->string('event_type');
            $table->string('message_key');
            $table->json('context')->nullable();
            $table->timestamp('created_at')->useCurrent();

            $table->index(['import_session_id', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_session_events');
    }
};
