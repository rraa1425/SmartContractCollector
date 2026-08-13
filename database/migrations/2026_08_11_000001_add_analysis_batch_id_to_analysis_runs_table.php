<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a grouped AnalysisRun to its AnalysisBatch (see the
 * create_analysis_batches_table migration and App\Models\AnalysisBatch).
 * Nullable, no default: every run created outside App\Http\Controllers\
 * Admin\AnalysisOperationsController::store() (single-contract "تحليل
 * العقد", the per-dataset "التحليل الأمني" full-audit tab, and benchmark
 * validation runs) keeps this null forever — grouping is purely additive,
 * never a required concept the rest of the analysis pipeline depends on.
 * nullOnDelete (not cascadeOnDelete): if an AnalysisBatch row is ever
 * removed, its runs must survive as ordinary ungrouped runs — the same
 * "never cascade-delete real history" convention already used by
 * datasets.import_session_id.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->foreignId('analysis_batch_id')->nullable()->after('dataset_id')
                ->constrained()->nullOnDelete();

            $table->index(['analysis_batch_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->dropIndex(['analysis_batch_id', 'status']);
            $table->dropConstrainedForeignId('analysis_batch_id');
        });
    }
};
