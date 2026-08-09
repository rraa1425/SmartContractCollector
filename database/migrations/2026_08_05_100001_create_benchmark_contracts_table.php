<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('benchmark_contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('benchmark_dataset_id')->constrained()->cascadeOnDelete();
            $table->string('external_id');
            $table->string('address')->nullable();
            $table->string('contract_name')->nullable();
            $table->string('source_path');
            $table->string('compiler_version')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['benchmark_dataset_id', 'external_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('benchmark_contracts');
    }
};
