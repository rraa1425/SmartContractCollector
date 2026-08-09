<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 5 — one row per (dataset, contract, taxonomy, category_code)
 * that at least one succeeded tool actually flagged — see
 * App\Services\Analysis\AgreementRecordService. A category no tool ever
 * reported for a contract gets no row (an exhaustive contract × every
 * known category matrix would be combinatorially wasteful and no more
 * informative). A failed tool is never counted toward tools_positive or
 * tools_negative — only tools_expected.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('agreement_records', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->foreignId('contract_id')->constrained()->cascadeOnDelete();
            $table->string('taxonomy');
            $table->string('category_code');
            $table->unsignedInteger('tools_expected')->default(0);
            $table->unsignedInteger('tools_succeeded')->default(0);
            $table->unsignedInteger('tools_positive')->default(0);
            $table->unsignedInteger('tools_negative')->default(0);
            $table->unsignedInteger('group_a_positive')->default(0);
            $table->unsignedInteger('group_b_positive')->default(0);
            $table->string('agreement_tier');
            $table->string('status')->default('pending');
            $table->double('confidence_score')->nullable();
            $table->json('evidence');
            $table->timestamps();

            $table->unique(['dataset_id', 'contract_id', 'taxonomy', 'category_code'], 'agreement_records_unique');
            $table->index(['dataset_id', 'agreement_tier']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('agreement_records');
    }
};
