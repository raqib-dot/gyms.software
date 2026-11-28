<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Let a payment be found by the provider's id for it without reading the
 * whole table.
 *
 * Every GoCardless payment event, every Stripe invoice event, the kiosk, till
 * and pay-now recorders and the reader-renewal command that runs each minute
 * look a payment up by provider_payment_id. The column had no index, so each
 * lookup read every payment the gym has, and a large batch of GoCardless
 * events could take long enough for GoCardless to give up and send it again.
 *
 * The id alone is indexed: a provider's ids are unique, so the provider name
 * would only make the key longer.
 *
 * This is the copy for a gym on its own database: tenant:migrate runs it
 * against the gym's schema, where its payments live. It does nothing on a
 * schema whose payments table lacks the column.
 */
return new class extends Migration
{
    private const INDEX = 'payments_provider_payment_id_index';

    public function up(): void
    {
        if (! Schema::hasTable('payments') || ! Schema::hasColumn('payments', 'provider_payment_id')) {
            return;
        }

        // Any index that starts with the column does the job, whatever its name.
        foreach (Schema::getIndexes('payments') as $index) {
            if (strcasecmp((string) ($index['columns'][0] ?? ''), 'provider_payment_id') === 0) {
                return;
            }
        }

        Schema::table('payments', function (Blueprint $table): void {
            $table->index('provider_payment_id', self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('payments')) {
            return;
        }

        foreach (Schema::getIndexes('payments') as $index) {
            if (strcasecmp((string) ($index['name'] ?? ''), self::INDEX) === 0) {
                Schema::table('payments', function (Blueprint $table): void {
                    $table->dropIndex(self::INDEX);
                });

                return;
            }
        }
    }
};
