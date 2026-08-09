<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Persists three fields collect_etherscan.py already collects per contract
 * (balance_wei, transaction_count, creation_date_utc — see the "record"
 * dict built in collect_etherscan.py's main loop) but that were previously
 * discarded: ContractImportService never read them off dataset.json, so
 * they never reached the `contracts` table despite being gathered from
 * Etherscan on every run.
 *
 * balance_wei is stored as a plain string, not DECIMAL(78,0) or an integer
 * column: SQLite has no fixed-precision decimal type and Eloquent's decimal
 * cast round-trips through PHP floats, both of which risk silently losing
 * precision on a uint256 (up to 78 digits) — a documented nullable string
 * avoids that entirely while staying trivially portable between SQLite and
 * MySQL. There is deliberately no balance_eth column: ETH is derived from
 * balance_wei at display time only (bcmath, never float — see
 * App\Support\ContractMetadataFields::weiToEth()).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->string('balance_wei', 100)->nullable()->after('bytecode_file');
            $table->unsignedBigInteger('transaction_count')->nullable()->after('balance_wei');
            $table->dateTime('creation_date_utc')->nullable()->after('transaction_count');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['balance_wei', 'transaction_count', 'creation_date_utc']);
        });
    }
};
