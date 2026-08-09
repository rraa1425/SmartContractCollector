<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The single source of truth for each network's "original starting point"
 * (App\Services\CollectorStartPointService::initialStartBlock()). Written
 * exactly once per network — the first time a dataset actually starts
 * scanning that network — and never updated afterwards; "restart" always
 * reads this row back rather than asking the chain for a fresh latest
 * block. Deliberately a dedicated table rather than a system_settings row:
 * this value is a recorded fact about what already happened, not an
 * admin-editable setting.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('network_start_points', function (Blueprint $table) {
            $table->id();
            $table->string('network')->unique();
            $table->unsignedBigInteger('initial_start_block');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('network_start_points');
    }
};
