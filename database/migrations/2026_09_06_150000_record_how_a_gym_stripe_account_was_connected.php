<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A gym's Stripe row can now be reached two ways.
 *
 * Until now every 'stripe' row in this table came from OAuth: the owner
 * pressed Connect, signed in to their own Stripe account and handed the
 * platform an access token. The platform can also create the account itself
 * (Stripe Accounts v2) and send the owner through Stripe-hosted onboarding,
 * in which case there is no access token at all — the platform key plus a
 * Stripe-Account header does the work.
 *
 * Both are still "this gym's Stripe account", so they share the row and the
 * unique index on (gym_id, provider): a gym has one Stripe account, however
 * it got there. This column records which of the two it is, so the places
 * that check for an access token can stop reporting a missing one on rows
 * that were never meant to have it.
 *
 * Existing rows are all OAuth, which is why that is the default.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('gym_payment_connections')) {
            return;
        }

        if (Schema::hasColumn('gym_payment_connections', 'connection_type')) {
            return;
        }

        Schema::table('gym_payment_connections', function (Blueprint $table): void {
            $table->string('connection_type', 32)
                ->default('oauth')
                ->after('provider');
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('gym_payment_connections')) {
            return;
        }

        if (!Schema::hasColumn('gym_payment_connections', 'connection_type')) {
            return;
        }

        Schema::table('gym_payment_connections', function (Blueprint $table): void {
            $table->dropColumn('connection_type');
        });
    }
};
