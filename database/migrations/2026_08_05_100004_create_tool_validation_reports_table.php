<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One row per (benchmark run, tool): App\Services\Analysis\
 * ToolValidationMetricService's computed Precision/Recall/F1 breakdown
 * against a benchmark's known ground truth — never a claim about how the
 * tool performs in general, only on this specific benchmark.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_validation_reports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('benchmark_dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analysis_tool_id')->constrained()->cascadeOnDelete();
            $table->string('taxonomy');
            $table->json('metrics');
            $table->double('macro_precision')->nullable();
            $table->double('macro_recall')->nullable();
            $table->double('macro_f1')->nullable();
            $table->double('micro_precision')->nullable();
            $table->double('micro_recall')->nullable();
            $table->double('micro_f1')->nullable();
            $table->timestamp('generated_at');
            $table->timestamps();

            $table->index(['benchmark_dataset_id', 'analysis_tool_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_validation_reports');
    }
};
