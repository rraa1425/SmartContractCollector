<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Links a Dataset back to the ImportSession/batch it was produced from —
 * nullable, so every existing Dataset (collected live, or imported before
 * this migration via the old single-shot Phase C flow) is completely
 * unaffected; both columns simply stay null for them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('datasets', function (Blueprint $table) {
            $table->foreignId('import_session_id')->nullable()->after('id')
                ->constrained()->nullOnDelete();
            $table->unsignedInteger('import_batch_number')->nullable()->after('import_session_id');
        });
    }

    public function down(): void
    {
        Schema::table('datasets', function (Blueprint $table) {
            $table->dropConstrainedForeignId('import_session_id');
            $table->dropColumn('import_batch_number');
        });
    }
};
