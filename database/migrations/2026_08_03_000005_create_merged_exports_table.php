<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per successful merged-export download (CSV/JSON/ZIP combining
 * several Datasets into one file) — the merged-export counterpart of
 * `dataset_exports` (App\Models\DatasetExport), which only ever logs a
 * single-dataset download and is left completely untouched by this
 * feature (its `dataset_id` column is NOT NULL and cannot cleanly become
 * nullable on SQLite without doctrine/dbal, which this project does not
 * install — a separate table is simpler and carries zero regression risk
 * to the existing export log).
 *
 * Deliberately stores metadata only (see App\Services\MergedExportService
 * ::recordExport()): never the resulting file's path or content, never a
 * filesystem path of any kind — only counters and the list of dataset ids
 * actually included.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('merged_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('format');
            $table->json('dataset_ids');
            $table->unsignedInteger('datasets_count');
            $table->string('deduplication_policy');
            $table->unsignedInteger('contracts_before_deduplication');
            $table->unsignedInteger('contracts_exported');
            $table->unsignedInteger('duplicates_removed');
            $table->unsignedInteger('conflicts_count');
            $table->timestamp('exported_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('merged_exports');
    }
};
