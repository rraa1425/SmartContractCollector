<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 1 — the unparsed, unmapped output of one tool against one
 * contract, exactly as the tool reported it. Never normalized here (see
 * App\Models\NormalizedFinding, Phase 2 batch 4) and never deleted because
 * it disagrees with another tool — this is the permanent, immutable
 * evidence record every later stage (normalization, agreement, consensus)
 * traces back to.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tool_findings_raw', function (Blueprint $table) {
            $table->id();
            $table->foreignId('analysis_contract_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analysis_tool_id')->constrained()->restrictOnDelete();
            $table->foreignId('contract_id')->constrained()->restrictOnDelete();
            $table->string('raw_finding_key')->nullable();
            $table->string('raw_category')->nullable();
            $table->string('raw_severity')->nullable();
            $table->text('raw_message')->nullable();
            $table->json('raw_location')->nullable();
            $table->string('raw_confidence')->nullable();
            $table->json('raw_payload');
            $table->timestamps();

            $table->index(['analysis_tool_id', 'raw_category']);
            $table->index(['contract_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tool_findings_raw');
    }
};
