<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Insert-only audit trail of every adjudication decision made against a
     * App\Models\ConflictQueueItem — a reviewer/supervisor decision is
     * never UPDATEd in place; a reopening inserts a new row and flips the
     * previous row's is_final to false (see App\Services\Analysis\
     * AdjudicationService). This table itself IS the audit log required by
     * Phase 2 batch 6 section 6.3 ("كل تعديل يسجل في audit log") — no
     * separate audit_logs table is needed.
     */
    public function up(): void
    {
        Schema::create('adjudications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conflict_queue_item_id')->constrained()->cascadeOnDelete();
            $table->foreignId('reviewer_id')->constrained('users');
            $table->string('decision');
            $table->string('taxonomy');
            $table->string('category_code');
            $table->string('final_severity')->nullable();
            $table->text('rationale');
            $table->json('evidence')->nullable();
            $table->boolean('is_final')->default(true);
            $table->timestamps();

            $table->index(['conflict_queue_item_id', 'is_final']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('adjudications');
    }
};
