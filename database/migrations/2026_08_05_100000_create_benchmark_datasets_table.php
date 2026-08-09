<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 2 — a locally-imported, pre-labeled benchmark dataset (see
 * App\Services\Analysis\BenchmarkImportService) used to measure each tool's
 * real Precision/Recall/F1 before that tool's findings are trusted against
 * Phase 1 data. Never downloaded automatically — import is from a local
 * ZIP/JSON only.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('benchmark_datasets', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('source_name');
            $table->string('source_url')->nullable();
            $table->string('taxonomy');
            $table->string('version')->nullable();
            $table->string('license')->nullable();
            $table->string('status')->default('ready');
            $table->unsignedInteger('contracts_count')->default(0);
            $table->json('metadata')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('benchmark_datasets');
    }
};
