<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * One final, research-grade label per (dataset, contract, taxonomy,
     * category_code) — see App\Services\Analysis\ConsensusLabelService
     * (automatic unanimous-tier labels) and App\Services\Analysis\
     * AdjudicationService (manual/supervisor labels from the Conflict
     * Queue). Never references a benchmark contract — consensus labels are
     * exclusively a Phase 1 dataset concept, same scoping decision already
     * made for normalized_findings/agreement_records.
     */
    public function up(): void
    {
        Schema::create('consensus_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->string('taxonomy');
            $table->string('category_code');
            $table->string('label');
            $table->string('severity')->nullable();
            $table->string('confidence_tier');
            $table->string('source');
            $table->text('rationale')->nullable();
            $table->foreignId('adjudicated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('finalized_at')->nullable();
            $table->timestamps();

            $table->unique(['dataset_id', 'contract_id', 'taxonomy', 'category_code'], 'consensus_labels_unique');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('consensus_labels');
    }
};
