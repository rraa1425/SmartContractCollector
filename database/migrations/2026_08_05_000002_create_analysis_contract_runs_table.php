<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 1 — one row per (analysis_run, contract): the actual unit
 * of work a queue job processes. `raw_output_path` is always relative to
 * storage/app/analysis (never an absolute path — see App\Support\
 * AnalysisStoragePath), and `stderr_excerpt` is always a bounded, truncated
 * snippet — the full raw output lives in the file at raw_output_path, not
 * in this row.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analysis_contract_runs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('status')->default('pending');
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->integer('exit_code')->nullable();
            $table->unsignedInteger('duration_ms')->nullable();
            $table->string('raw_output_path')->nullable();
            $table->text('stderr_excerpt')->nullable();
            $table->string('failure_category')->nullable();
            $table->unsignedInteger('findings_count')->default(0);
            $table->timestamps();

            $table->unique(['analysis_run_id', 'contract_id']);
            $table->index(['analysis_run_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_contract_runs');
    }
};
