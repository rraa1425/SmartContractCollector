<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The "reviewer" permission (Phase 2 batch 6, section 6.3): a member
     * an admin has explicitly granted the right to adjudicate Conflict
     * Queue items. Meaningless for admin (always allowed) and viewer
     * (never allowed) accounts — see App\Models\User::canAdjudicate().
     */
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_reviewer')->default(false)->after('role');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn('is_reviewer');
        });
    }
};
