<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('contracts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->string('address');
            $table->string('contract_name')->nullable();
            $table->string('category')->nullable();
            $table->string('network')->nullable();
            $table->string('compiler_version')->nullable();
            $table->string('license')->nullable();
            $table->string('source_hash')->nullable();
            $table->string('bytecode_hash')->nullable();
            $table->string('verification_status')->nullable();
            $table->json('source_files')->nullable();
            $table->string('bytecode_file')->nullable();
            $table->string('abi_file')->nullable();
            $table->unsignedBigInteger('creation_block')->nullable();
            $table->string('creation_tx_hash')->nullable();
            $table->string('creator_address')->nullable();
            $table->dateTime('collected_at_utc')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('contracts');
    }
};
