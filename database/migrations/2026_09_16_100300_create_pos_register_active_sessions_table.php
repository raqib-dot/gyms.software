<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which browser tab currently holds a till.
 *
 * This is NOT the shift (pos_register_sessions). A shift is the cashier and
 * the money; this row is one open tab on one device, kept alive by a
 * heartbeat. When a second tab opens the same till the first is offered a
 * takeover, which terminates the older row.
 *
 * A terminated row is never reactivated — the tab that lost the till has to
 * claim again with a new session_instance_id — so terminated_at and
 * terminated_reason are an audit trail, not a toggle.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_register_active_sessions')) {
            return;
        }

        Schema::create('pos_register_active_sessions', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained('pos_registers')->cascadeOnDelete();

            // One per browser tab, generated client side on first paint.
            $table->string('session_instance_id', 64);
            $table->string('device_id', 64)->nullable();

            $table->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            // Kept alongside the id so the takeover screen can name the other
            // person even after that staff record is gone.
            $table->string('user_name')->nullable();

            $table->string('user_agent', 500)->nullable();
            $table->string('ip_address', 64)->nullable();
            $table->string('mode', 16)->default('owner');

            $table->timestamp('claimed_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->timestamp('terminated_at')->nullable();
            $table->string('terminated_reason', 191)->nullable();
            $table->foreignId('terminated_by_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->unique(['gym_id', 'pos_register_id', 'session_instance_id'], 'pos_active_sessions_instance_unq');
            $table->index(['gym_id', 'pos_register_id', 'last_heartbeat_at'], 'pos_active_sessions_heartbeat_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_register_active_sessions');
    }
};
