<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 4 — the only place a tool's own raw_category vocabulary is
 * translated into a canonical taxonomy code (SWC/DASP). No mapping is ever
 * fabricated: a raw_category with no row here simply stays "unmapped" (see
 * App\Services\Analysis\FindingNormalizationService) rather than being
 * guessed at. One (tool, raw_category, taxonomy) triple maps to exactly
 * one category — a tool's raw_category may have up to two rows (one per
 * taxonomy) if both SWC and DASP mappings are known for it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('taxonomy_mappings', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_tool_id')->constrained()->cascadeOnDelete();
            $table->string('raw_category');
            $table->string('taxonomy');
            $table->string('category_code');
            $table->string('category_name');
            $table->string('default_severity')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->unique(['analysis_tool_id', 'raw_category', 'taxonomy'], 'taxonomy_mappings_tool_category_taxonomy_unique');
            $table->index(['taxonomy', 'category_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('taxonomy_mappings');
    }
};
