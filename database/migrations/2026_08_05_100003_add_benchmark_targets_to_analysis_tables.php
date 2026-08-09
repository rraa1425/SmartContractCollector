<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 2 — a benchmark validation run reuses the exact same
 * analysis_runs/analysis_contract_runs/tool_findings_raw pipeline as a real
 * Phase 1 dataset audit (run_type = 'benchmark', already a valid value
 * since batch 1) rather than a second parallel pipeline — see
 * tool_validation_reports (below) which links back to analysis_runs.id
 * exactly this way. Since a benchmark contract lives in
 * benchmark_contracts (not `contracts`) and a benchmark has no `datasets`
 * row at all, `dataset_id`/`contract_id` become nullable and a parallel
 * benchmark_dataset_id/benchmark_contract_id is added — exactly one of
 * each pair is set per row (enforced in application code, not a schema
 * CHECK constraint, since those aren't portable between SQLite/MySQL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->foreignId('dataset_id')->nullable()->change();
            $table->foreignId('benchmark_dataset_id')->nullable()->after('dataset_id')->constrained()->cascadeOnDelete();
        });

        Schema::table('analysis_contract_runs', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->change();
            $table->foreignId('benchmark_contract_id')->nullable()->after('contract_id')->constrained()->restrictOnDelete();
        });

        Schema::table('tool_findings_raw', function (Blueprint $table) {
            $table->foreignId('contract_id')->nullable()->change();
            $table->foreignId('benchmark_contract_id')->nullable()->after('contract_id')->constrained()->restrictOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('tool_findings_raw', function (Blueprint $table) {
            $table->dropConstrainedForeignId('benchmark_contract_id');
            $table->foreignId('contract_id')->nullable(false)->change();
        });

        Schema::table('analysis_contract_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('benchmark_contract_id');
            $table->foreignId('contract_id')->nullable(false)->change();
        });

        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->dropConstrainedForeignId('benchmark_dataset_id');
            $table->foreignId('dataset_id')->nullable(false)->change();
        });
    }
};
