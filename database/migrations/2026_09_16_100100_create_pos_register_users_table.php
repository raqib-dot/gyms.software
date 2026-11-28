<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who may open which till, and what they may do once they are on it.
 *
 * No row means that staff member cannot open that till at all. Owners,
 * managers and software admins never need a row — they are allowed on every
 * till in their gym, which is checked in code, not here.
 *
 * can_discount and can_refund are enforced server side on every submit. The
 * till also reads them so the buttons are hidden, but hiding a button is not
 * the control.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_register_users')) {
            return;
        }

        Schema::create('pos_register_users', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pos_register_id')->constrained('pos_registers')->cascadeOnDelete();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();

            $table->boolean('can_discount')->default(false);
            $table->boolean('can_refund')->default(false);

            $table->timestamps();

            $table->unique(['pos_register_id', 'user_id']);
            $table->index(['gym_id', 'user_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_register_users');
    }
};
