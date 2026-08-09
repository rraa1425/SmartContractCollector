<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Indexes for the columns the results page now actually filters and sorts
 * on (App\Http\Controllers\ResultsController). dataset_id is intentionally
 * NOT re-indexed here: the existing unique(['dataset_id', 'address'])
 * index from 2026_08_01_000000 already serves dataset_id-only lookups (it
 * is the leftmost column), so adding a second single-column index on it
 * would be pure duplication. No existing unique constraint is touched.
 */
return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->index('address');
            $table->index('category');
            $table->index('network');
            $table->index('compiler_version');
            $table->index('verification_status');
            $table->index('collected_at_utc');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropIndex(['address']);
            $table->dropIndex(['category']);
            $table->dropIndex(['network']);
            $table->dropIndex(['compiler_version']);
            $table->dropIndex(['verification_status']);
            $table->dropIndex(['collected_at_utc']);
        });
    }
};
