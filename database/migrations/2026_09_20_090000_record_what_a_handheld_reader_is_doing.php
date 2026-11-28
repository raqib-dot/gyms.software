<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * What a Bluetooth reader is doing, as the tablet holding it reports.
 *
 * Stripe cannot answer this. A handheld has no connection of its own, so
 * Stripe calls every one of them offline and knows nothing about the tablet it
 * is paired with — which is exactly where the interesting states live. A first
 * pairing installs a compulsory firmware update that can run for twenty-five
 * minutes, and until now a gym watching the Terminals page saw "Not paired
 * yet" throughout, which reads as a failure and gets readers switched off half
 * way through.
 *
 * These three columns are the tablet's word, not Stripe's, so the page has to
 * treat them as stale once the tablet stops saying anything — hence the
 * timestamp. Nothing here is money, only what to show.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('stripe_terminal_readers', function (Blueprint $table): void {
            // 'pairing', 'updating', 'connected', or null for "nothing said".
            $table->string('pairing_state', 16)->nullable()->after('status');
            // 0-100 while a reader is installing firmware, else null.
            $table->unsignedTinyInteger('update_progress')->nullable()->after('pairing_state');
            // When the tablet last said any of this.
            $table->timestamp('heard_from_at')->nullable()->after('update_progress');
        });
    }

    public function down(): void
    {
        Schema::table('stripe_terminal_readers', function (Blueprint $table): void {
            $table->dropColumn(['pairing_state', 'update_progress', 'heard_from_at']);
        });
    }
};
