<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Captures the two mutable values a historical analysis result must retain:
 * the tool version used by the run, and the source fingerprint analyzed by
 * each contract-run. They are nullable so existing history remains valid and
 * can be treated as legacy data by the read-only contract report.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->string('tool_version')->nullable()->after('analysis_tool_id');
        });

        Schema::table('analysis_contract_runs', function (Blueprint $table) {
            $table->char('source_fingerprint', 64)->nullable()->after('contract_id');
            $table->index(
                ['contract_id', 'source_fingerprint', 'status'],
                'analysis_contract_runs_contract_source_status_index'
            );
        });
    }

    public function down(): void
    {
        Schema::table('analysis_contract_runs', function (Blueprint $table) {
            $table->dropIndex('analysis_contract_runs_contract_source_status_index');
            $table->dropColumn('source_fingerprint');
        });

        Schema::table('analysis_runs', function (Blueprint $table) {
            $table->dropColumn('tool_version');
        });
    }
};
