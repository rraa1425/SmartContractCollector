<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A grouping of AnalysisRun rows created from a single "عمليات التحليل"
 * central-page submission (see App\Http\Controllers\Admin\
 * AnalysisOperationsController::store()) — never created for the
 * single-contract "تحليل العقد" entry point (App\Http\Controllers\Admin\
 * ContractAnalysisController) or the per-dataset "التحليل الأمني" tab
 * (App\Http\Controllers\Admin\DatasetAnalysisController), whose runs keep
 * analysis_runs.analysis_batch_id = null. This table never stores a status
 * or progress column: every batch's status/progress is always derived live
 * from its linked analysis_runs rows (see App\Services\Analysis\
 * AnalysisBatchProgressService) — the same "never fabricate/cache what can
 * be computed from the real row statuses" rule already followed by
 * AnalysisRunController::status().
 *
 * `config_snapshot` mirrors analysis_runs.config_snapshot's existing
 * pattern: a small JSON snapshot (tool names, how many contracts were
 * selected) captured once at submission time purely for display on the
 * batch-history list without an extra join per row — never re-derived from
 * it for eligibility/authorization, which always re-check the real
 * dataset/contract/tool rows.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analysis_batches', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('requested_by')->nullable()->constrained('users')->nullOnDelete();
            $table->unsignedInteger('runs_total')->default(0);
            $table->json('config_snapshot')->nullable();
            $table->timestamps();

            $table->index(['dataset_id', 'id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_batches');
    }
};
