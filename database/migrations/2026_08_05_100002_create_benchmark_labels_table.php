<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The ground truth a benchmark contract carries — is_positive marks
 * whether category_code genuinely applies to this contract (per the
 * benchmark's own source_reference), independent of what any tool finds.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('benchmark_labels', function (Blueprint $table) {
            $table->id();
            $table->foreignId('benchmark_contract_id')->constrained()->cascadeOnDelete();
            $table->string('taxonomy');
            $table->string('category_code');
            $table->string('category_name');
            $table->string('severity')->nullable();
            $table->json('location')->nullable();
            $table->boolean('is_positive');
            $table->string('source_reference')->nullable();
            $table->timestamps();

            $table->index(['benchmark_contract_id', 'taxonomy', 'category_code']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('benchmark_labels');
    }
};
