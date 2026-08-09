<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 5 — created only for an agreement_records row whose tier is
 * partial_agreement or inter_group_conflict (a unanimous or
 * insufficient-evidence record needs no manual review — see
 * App\Services\Analysis\AgreementRecordService).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('conflict_queue_items', function (Blueprint $table) {
            $table->id();
            $table->foreignId('agreement_record_id')->constrained()->cascadeOnDelete();
            $table->unsignedInteger('priority')->default(0);
            $table->string('status')->default('open');
            $table->foreignId('assigned_to')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('adjudication_required')->default(true);
            $table->text('reason');
            $table->timestamps();

            $table->unique('agreement_record_id');
            $table->index(['status', 'priority']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('conflict_queue_items');
    }
};
