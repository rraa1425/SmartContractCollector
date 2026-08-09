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
        Schema::table('datasets', function (Blueprint $table) {
            $table->unsignedBigInteger('current_block')->nullable()->after('duplicate_count');
            $table->unsignedInteger('blocks_scanned')->default(0)->after('current_block');
            $table->timestamp('started_at')->nullable()->after('verification_status');
            $table->timestamp('completed_at')->nullable()->after('started_at');
            $table->timestamp('failed_at')->nullable()->after('completed_at');
            $table->string('failure_message')->nullable()->after('failed_at');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('datasets', function (Blueprint $table) {
            $table->dropColumn([
                'current_block',
                'blocks_scanned',
                'started_at',
                'completed_at',
                'failed_at',
                'failure_message',
            ]);
        });
    }
};
