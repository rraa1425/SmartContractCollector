<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     *
     * Only the SHA-256 hash of the join token is ever stored (token_hash);
     * the raw token itself is never persisted anywhere, only shown once to
     * the admin at creation time. At most one row should be "active"
     * (revoked_at is null and expires_at is in the future) at any given
     * time — enforced in application code (TeamJoinLink::generate()), not
     * at the schema level, since "active" depends on the current time.
     */
    public function up(): void
    {
        Schema::create('team_join_links', function (Blueprint $table) {
            $table->id();
            $table->string('token_hash', 64)->unique();
            $table->timestamp('expires_at');
            $table->timestamp('revoked_at')->nullable();
            $table->foreignId('created_by')->constrained('users')->cascadeOnDelete();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('team_join_links');
    }
};
