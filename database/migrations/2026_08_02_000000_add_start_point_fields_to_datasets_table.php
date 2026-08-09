<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Adds the minimal fields needed for the block-scan starting-point feature
 * (continue / restart / custom — see App\Services\CollectorStartPointService):
 *   - network: which chain this dataset scans. Only one network is
 *     supported today (Ethereum Mainnet), but every start-point lookup is
 *     already scoped by this column so a second network can be added later
 *     without touching this schema again.
 *   - start_mode: the mode chosen at draft creation time (continue is the
 *     default — never "start from the latest block").
 *   - requested_start_block: the raw user-entered block for "custom" mode
 *     only; null for continue/restart.
 *   - resolved_start_block: the actual block CollectorController::start()
 *     resolved and handed to the collector script on this dataset's first
 *     real start. Stays null until that first start, and is never
 *     recomputed afterwards (a retry resumes from this dataset's own
 *     state.json instead — see RunCollectorJob).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('datasets', function (Blueprint $table) {
            $table->string('network')->default('ethereum-mainnet')->after('name');
            $table->string('start_mode')->default('continue')->after('target_count');
            $table->unsignedBigInteger('requested_start_block')->nullable()->after('start_mode');
            $table->unsignedBigInteger('resolved_start_block')->nullable()->after('requested_start_block');
        });
    }

    public function down(): void
    {
        Schema::table('datasets', function (Blueprint $table) {
            $table->dropColumn(['network', 'start_mode', 'requested_start_block', 'resolved_start_block']);
        });
    }
};
