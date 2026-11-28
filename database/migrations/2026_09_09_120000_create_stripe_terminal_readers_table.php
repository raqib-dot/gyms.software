<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remember which card readers a gym owns, so a kiosk can be pointed at one.
 *
 * Stripe holds the reader itself — we only ever address it by its tmr_ id, and
 * that id is the one thing the API will not hand back from a serial number or a
 * label. A gym registers a reader once from the pairing code on its screen;
 * after that every payment a kiosk pushes is addressed to the row below.
 *
 * Readers live on the gym's own connected account, not the platform's, because
 * gym charges are direct charges. stripe_account_id records which account a row
 * was registered against, so a reconnected or swapped Stripe account cannot
 * silently inherit readers that were never on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('stripe_terminal_readers', function (Blueprint $table): void {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();

            // Stripe's own identifiers. The reader id is what every
            // process_payment_intent and cancel_action call is addressed to.
            $table->string('stripe_reader_id', 64);
            $table->string('stripe_location_id', 64)->nullable();
            $table->string('stripe_account_id', 64);

            // What the owner named it, and what Stripe says it is.
            $table->string('label');
            $table->string('device_type', 64)->nullable();
            $table->string('serial_number', 64)->nullable();

            // Networking state as of the last sync. Stripe warns against
            // blocking a payment on this, so it is shown, never enforced.
            $table->string('status', 16)->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_synced_at')->nullable();

            // A test-mode reader must never be offered on a live account.
            $table->boolean('livemode')->default(false);

            $table->timestamp('archived_at')->nullable();
            $table->timestamps();

            $table->unique(['gym_id', 'stripe_reader_id']);
            $table->index(['gym_id', 'archived_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('stripe_terminal_readers');
    }
};
