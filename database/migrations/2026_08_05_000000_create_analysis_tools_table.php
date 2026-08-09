<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Phase 2 batch 1 — the tool catalogue behind App\Services\Analysis\
 * AnalysisToolRegistry. Deliberately does NOT store a full shell command:
 * `executable_path`/`docker_image` name only the binary/image, and
 * `version_command` holds a single extra CLI token (e.g. "--version") the
 * registry appends when array-building a command — see the registry's own
 * docblock for why a full command string is never persisted.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('analysis_tools', function (Blueprint $table) {
            $table->id();
            $table->string('key')->unique();
            $table->string('name');
            $table->string('group_key');
            $table->string('tool_type');
            $table->string('execution_driver');
            $table->string('executable_path')->nullable();
            $table->string('docker_image')->nullable();
            $table->string('version_command')->nullable();
            $table->unsignedInteger('default_timeout_seconds')->default(120);
            $table->boolean('is_enabled')->default(false);
            $table->json('config')->nullable();
            // Last live-detected result of AnalysisToolRegistry::checkAvailability()
            // — never assumed, always the outcome of an actual version-check
            // command run (see Admin\AnalysisToolsController::checkAvailability()).
            $table->string('last_checked_status')->default('unknown');
            $table->string('last_checked_version')->nullable();
            $table->timestamp('last_checked_at')->nullable();
            $table->timestamps();

            $table->index(['group_key', 'is_enabled']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('analysis_tools');
    }
};
