<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per uploaded ZIP dataset-import attempt — independent of the
 * `datasets` table. A single session can go through Preview once and then
 * produce several batches (several Dataset rows, one per batch — see the
 * import_session_id / import_batch_number columns added to `datasets` in
 * the next migration).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_sessions', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('original_filename');
            $table->char('zip_sha256', 64);
            // Never displayed to the user — only ever used server-side to
            // locate the stored ZIP (App\Support\ImportSessionStoragePath).
            $table->string('stored_zip_path');
            $table->string('status')->default('uploaded');

            $table->unsignedInteger('total_entries')->nullable();
            $table->unsignedInteger('candidate_contracts_count')->nullable();
            $table->unsignedInteger('valid_contracts_count')->nullable();
            $table->unsignedInteger('duplicate_count')->nullable();
            $table->unsignedInteger('rejected_count')->nullable();
            $table->unsignedInteger('pending_count')->nullable();
            $table->unsignedInteger('imported_count')->default(0);
            $table->unsignedInteger('batches_count')->default(0);
            $table->unsignedInteger('last_processed_index')->nullable();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->text('failure_message')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index('status');
            $table->index('zip_sha256');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_sessions');
    }
};
