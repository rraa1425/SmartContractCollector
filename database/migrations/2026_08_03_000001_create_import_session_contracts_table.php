<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per contract candidate discovered while previewing an
 * ImportSession's ZIP — written once, during preview, and never re-scanned
 * from the ZIP again afterwards. `status` starts as one of the
 * preview-time classifications (duplicate_address, invalid_address,
 * missing_solidity, invalid_or_missing_abi, invalid_or_missing_bytecode,
 * duplicate_source_hash, duplicate_bytecode_hash, or pending_next_batch
 * for anything that passed every check) and, for pending_next_batch rows
 * only, later transitions to imported or failed_during_import as batches
 * actually run — see App\Services\Imports\ImportSessionBatchService. This
 * row-level status (never a raw line number) is what makes resuming a
 * partially-completed batch safe: a retry simply re-queries for
 * still-pending rows, so an already-imported row can never be imported
 * twice.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('import_session_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('import_session_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('sequence_index');
            $table->string('address', 42);
            $table->string('source_hash')->nullable();
            $table->string('bytecode_hash')->nullable();
            $table->string('status');
            $table->string('reason')->nullable();
            // Short, safe, human-readable context only — never a raw
            // filesystem path (Windows or Linux) and never exception text.
            $table->text('details')->nullable();
            $table->foreignId('imported_dataset_id')->nullable()->constrained('datasets')->nullOnDelete();
            $table->timestamp('imported_at')->nullable();
            $table->timestamps();

            $table->unique(['import_session_id', 'sequence_index']);
            $table->index(['import_session_id', 'status']);
            $table->index(['import_session_id', 'address']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('import_session_contracts');
    }
};
