<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Batch-1 addendum (see docs/PROGRESS_LOG.md entry #73's "ملحق الدفعة
 * الأولى" paragraph): persists three more fields collect_etherscan.py
 * already collects per contract (optimization_used, proxy — aliased to
 * proxy_status, implementation — aliased to implementation_address; see the
 * "record" dict built in collect_etherscan.py's main loop) but that were,
 * exactly like balance_wei/transaction_count/creation_date_utc before this
 * migration's sibling (2026_08_04_000000), discarded before reaching the
 * `contracts` table.
 *
 * optimization_used/proxy_status are nullable booleans: a genuinely missing
 * value must stay null, never be coerced to false (see
 * App\Support\ContractMetadataFields for the parsing that guarantees this).
 * implementation_address is a plain nullable string (no explicit length,
 * matching this table's existing `address`/`creator_address` columns) —
 * normalized to a lowercased 0x-prefixed 40-hex-char string or null, never
 * anything else.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->boolean('optimization_used')->nullable()->after('creation_date_utc');
            $table->boolean('proxy_status')->nullable()->after('optimization_used');
            $table->string('implementation_address')->nullable()->after('proxy_status');
        });
    }

    public function down(): void
    {
        Schema::table('contracts', function (Blueprint $table) {
            $table->dropColumn(['optimization_used', 'proxy_status', 'implementation_address']);
        });
    }
};
