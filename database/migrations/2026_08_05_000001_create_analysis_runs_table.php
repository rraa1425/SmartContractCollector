<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 1 — one row per (Dataset, Tool) analysis execution. No DB
 * unique constraint on (dataset_id, analysis_tool_id): a dataset/tool pair
 * is re-run often (retry_failed, a fresh full_audit later), so the
 * uniqueness that actually matters — "never two *active* runs for the same
 * dataset+tool+run_type at once" — is an application-level check (see
 * App\Services\Analysis\AnalysisRunService), not a schema constraint.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analysis_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analysis_tool_id')->constrained()->restrictOnDelete();
            $table->string('run_type');
            $table->string('status')->default('draft');
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->unsignedInteger('contracts_total')->default(0);
            $table->unsignedInteger('contracts_processed')->default(0);
            $table->unsignedInteger('contracts_succeeded')->default(0);
            $table->unsignedInteger('contracts_failed')->default(0);
            $table->unsignedInteger('findings_count')->default(0);
            $table->json('config_snapshot');
            $table->string('failure_category')->nullable();
            $table->string('failure_message')->nullable();
            $table->timestamps();

            $table->index(['dataset_id', 'analysis_tool_id', 'status']);
            $table->index(['status', 'run_type']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_runs');
    }
};
