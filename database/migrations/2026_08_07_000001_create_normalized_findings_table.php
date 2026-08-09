<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 4 — one canonical, taxonomy-mapped finding derived from
 * exactly one tool_findings_raw row. The raw row is never modified or
 * deleted by this process; this is a separate, additive projection (see
 * App\Services\Analysis\FindingNormalizationService). Scoped to Phase 1
 * dataset contracts only — benchmark validation (Phase 2 batch 2) measures
 * tools directly against raw_category and never needed this table (see
 * docs/PROGRESS_LOG.md's batch 2 entry).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('normalized_findings', function (Blueprint $table) {
            $table->id();
            // Laravel's default constrained() table-name guess for this
            // column ("tool_finding_raws") does not match the real table
            // (App\Models\ToolFindingRaw explicitly overrides its table
            // name to "tool_findings_raw" — see that model's docblock) —
            // named explicitly here for the same reason.
            $table->foreignId('tool_finding_raw_id')->constrained('tool_findings_raw')->cascadeOnDelete();
            $table->foreignId('analysis_run_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->foreignId('analysis_tool_id')->constrained()->cascadeOnDelete();
            $table->string('taxonomy');
            $table->string('category_code');
            $table->string('category_name');
            $table->string('severity');
            $table->string('confidence')->nullable();
            $table->string('file_path')->nullable();
            $table->unsignedInteger('line_start')->nullable();
            $table->unsignedInteger('line_end')->nullable();
            $table->string('function_name')->nullable();
            $table->text('message');
            $table->char('normalized_fingerprint', 64);
            $table->string('status');
            $table->timestamps();

            $table->unique(
                ['analysis_run_id', 'contract_id', 'analysis_tool_id', 'normalized_fingerprint'],
                'normalized_findings_run_contract_tool_fingerprint_unique'
            );
            $table->index(['contract_id', 'taxonomy', 'category_code']);
            $table->index('status');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('normalized_findings');
    }
};
