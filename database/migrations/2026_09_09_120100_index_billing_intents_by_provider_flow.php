<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a card reader be asked "are you already busy?" cheaply.
 *
 * A payment pushed to a reader is a billing intent like any other, so it lives
 * in billing_intents with the reader id in provider_flow_id. What stops two
 * kiosks putting different amounts on the same device is the lookup for an
 * unfinished intent against that reader, and that is the one shape the table
 * had no index for: the existing ones start at gym_id or flow_type.
 *
 * It runs on the way into every reader payment, so it is worth an index.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('billing_intents', function (Blueprint $table): void {
            $table->index(['provider', 'provider_flow_id', 'status'], 'billing_intents_provider_flow_status_index');
        });
    }

    public function down(): void
    {
        Schema::table('billing_intents', function (Blueprint $table): void {
            $table->dropIndex('billing_intents_provider_flow_status_index');
        });
    }
};
