<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        // NOTE: This table intentionally lives in the *central/shared* DB.
        // We must be able to resolve a kiosk token to a gym *before* tenant context is set.
        Schema::create('kiosk_links', function (Blueprint $table) {
            $table->id();

            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->string('type', 50);

            // We look up by deterministic sha256 hash (indexable), while storing the raw token encrypted
            // so owners can re-copy the link later without storing secrets in plaintext.
            $table->char('token_hash', 64)->unique();
            $table->text('token_encrypted');

            // Convenience for UI display/identification (non-secret).
            $table->string('token_prefix', 12)->nullable();

            $table->timestamp('last_used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();

            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['gym_id', 'type']);
            $table->index(['gym_id', 'revoked_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('kiosk_links');
    }
};
