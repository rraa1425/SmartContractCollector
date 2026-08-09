<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * The minimal log needed to answer "who exported what, and when" for
     * /export (see docs/PROJECT_PLAN.md's "Data Storage and GitHub Export"
     * section, and app/Services/ExportService.php::recordExport()). One row
     * per successful download only — never written for a blocked/forbidden
     * attempt. Deliberately no extra columns (no IP, no user agent, no
     * status): the request was to add "the minimum structure needed", not a
     * full audit trail.
     */
    public function up(): void
    {
        Schema::create('dataset_exports', function (Blueprint $table) {
            $table->id();
            $table->foreignId('dataset_id')->constrained()->cascadeOnDelete();
            $table->string('format');
            $table->foreignId('exported_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('exported_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('dataset_exports');
    }
};
