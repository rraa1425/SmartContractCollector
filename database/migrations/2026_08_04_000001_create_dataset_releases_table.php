<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per published, versioned snapshot of a Dataset (Phase 1 batch 4
 * — see App\Services\DatasetReleaseService). A released row is the only
 * thing App\Services\DatasetDeletionService checks to refuse permanently
 * deleting its Dataset — see the guard added there in the same batch.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('dataset_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->string('version');
            $table->string('schema_version');
            $table->char('fingerprint_sha256', 64);
            $table->string('status')->default('draft');
            $table->text('release_notes')->nullable();
            $table->unsignedInteger('contracts_count')->default(0);
            $table->string('package_path')->nullable();
            $table->char('package_sha256', 64)->nullable();
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->unique(['dataset_id', 'version']);
            $table->index(['dataset_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_releases');
    }
};
