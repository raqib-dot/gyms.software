<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Let a gym own a reader Stripe has not heard of yet.
 *
 * Every reader up to now was a countertop S700, registered from the pairing
 * code on its screen — so there was always a tmr_ id before there was a row.
 * A Bluetooth reader works the other way round. Stripe will not create one
 * until a till has connected to it over Bluetooth and named a location, and
 * all the till has before that is the serial number the device advertises.
 * The gym still has to be able to say "this reader lives on that till" first.
 *
 * So stripe_reader_id becomes optional and the serial carries the identity
 * until Stripe issues an id. The unique index on (gym_id, stripe_reader_id)
 * is deliberately left alone: MySQL allows repeated NULLs in a unique index,
 * so unregistered readers no longer collide while registered ones stay unique.
 *
 * Empty serials are turned into NULLs on the way through. '' was never a
 * serial — it is what the sync wrote when Stripe sent none — and leaving it
 * in place would make two blank readers look like the same device.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('stripe_terminal_readers')) {
            return;
        }

        Schema::table('stripe_terminal_readers', function (Blueprint $table): void {
            $table->string('stripe_reader_id', 64)->nullable()->change();
        });

        DB::table('stripe_terminal_readers')
            ->where('serial_number', '')
            ->update(['serial_number' => null]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('stripe_terminal_readers')) {
            return;
        }

        // A row with no Stripe id cannot survive the column going back to NOT
        // NULL, and it is not a reader Stripe knows about, so it goes. The
        // till registers it again the next time it connects over Bluetooth.
        DB::table('stripe_terminal_readers')->whereNull('stripe_reader_id')->delete();

        Schema::table('stripe_terminal_readers', function (Blueprint $table): void {
            $table->string('stripe_reader_id', 64)->nullable(false)->change();
        });
    }
};
