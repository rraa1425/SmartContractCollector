<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Phase 2's own release type — deliberately a separate table from
     * `dataset_releases` (never a `release_type` column mixed into that
     * table) so a Phase 1 immutable package and a Phase 2 analysis package
     * are never ambiguous about which one a given row describes. See
     * App\Services\Analysis\AnalysisReleaseService.
     */
    public function up(): void
    {
        Schema::create('analysis_releases', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('source_dataset_release_id')->nullable()->constrained('dataset_releases')->nullOnDelete();
            $table->string('version');
            $table->string('taxonomy_version');
            $table->string('status')->default('draft');
            $table->string('fingerprint_sha256')->nullable();
            $table->string('package_path')->nullable();
            $table->string('package_sha256')->nullable();
            $table->unsignedInteger('contracts_count')->default(0);
            $table->unsignedInteger('findings_count')->default(0);
            $table->unsignedInteger('labels_count')->default(0);
            $table->unsignedInteger('unresolved_conflicts_count')->default(0);
            $table->foreignId('released_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('released_at')->nullable();
            $table->text('failure_message')->nullable();
            $table->timestamps();

            $table->unique(['dataset_id', 'version']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_releases');
    }
};
