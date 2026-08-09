<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Distinguishes "the preview job was queued" from "a worker actually
 * picked it up" — without these, a session stuck on status=uploaded gave
 * no way to tell whether PreviewDatasetImportJob was ever dispatched, is
 * still waiting behind a queue with no worker running, or crashed before
 * handle() even started. See ImportSessionController::store() (sets
 * preview_dispatched_at right after dispatch) and
 * PreviewDatasetImportJob::handle() (sets preview_started_at as its very
 * first action).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('import_sessions', function (Blueprint $table) {
            $table->timestamp('preview_dispatched_at')->nullable()->after('stored_zip_path');
            $table->timestamp('preview_started_at')->nullable()->after('preview_dispatched_at');
        });
    }

    public function down(): void
    {
        Schema::table('import_sessions', function (Blueprint $table) {
            $table->dropColumn(['preview_dispatched_at', 'preview_started_at']);
        });
    }
};
