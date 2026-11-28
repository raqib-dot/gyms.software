<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A till: one staffed point of sale in a gym.
 *
 * This is deliberately not the `terminals` table. A terminal is access-control
 * hardware (turnstile controller, biometric scanner) keyed by a bigint id,
 * while `transactions.terminal_id` is a string. A till writes its `code` into
 * transactions.terminal_id and payments.terminal_id, so the code is the thing a
 * gym reads on a report to say which desk took the money, and it has to stay
 * stable and unique inside the gym.
 *
 * kiosk_link_id is set only when the same gym also runs the token-authed kiosk
 * till, so both surfaces report as one register instead of two.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('pos_registers')) {
            return;
        }

        Schema::create('pos_registers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();

            $table->string('name');
            // Goes into transactions.terminal_id / payments.terminal_id.
            $table->string('code', 32);
            $table->boolean('is_active')->default(true);

            // What the drawer starts the day with, offered when a shift opens.
            $table->decimal('default_float', 10, 2)->default(0);

            // Set when this till is also reachable as the token-authed kiosk POS.
            $table->foreignId('kiosk_link_id')->nullable()->constrained('kiosk_links')->nullOnDelete();
            $table->foreignId('stripe_terminal_reader_id')->nullable()->constrained('stripe_terminal_readers')->nullOnDelete();

            // enabled_payment_methods[], cash_confirm_required, tax_display
            // (inherit|inclusive|exclusive), receipt_printer_id.
            $table->json('settings')->nullable();

            $table->timestamps();

            $table->unique(['gym_id', 'code']);
            $table->index(['gym_id', 'is_active']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pos_registers');
    }
};
