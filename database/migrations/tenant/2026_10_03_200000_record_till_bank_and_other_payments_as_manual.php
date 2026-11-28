<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Record bank transfer and "other" payments taken at the till as manual.
     *
     * The till saved every payment that was not cash as a Stripe payment, so
     * a bank transfer or an "other" payment could not be refunded at the till
     * (Stripe has no payment to give back) and the payments ledger counted it
     * as Stripe money. Only the provider changes. Running it twice changes
     * nothing, because a repaired payment is no longer a Stripe one.
     *
     * A payment that carries a Stripe reference is left alone, and so is a
     * card payment: a card taken on a separate machine cannot be told apart
     * here from one Stripe took.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its payments live. It does nothing on
     * a schema whose payments table lacks these columns.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way: the rows
        // stay as they were.
        try {
            if (! Schema::hasTable('payments')) {
                return;
            }

            foreach (['transaction_id', 'payment_provider', 'payment_method', 'provider_payment_id', 'metadata'] as $column) {
                if (! Schema::hasColumn('payments', $column)) {
                    return;
                }
            }

            $candidates = DB::table('payments')
                ->whereNotNull('transaction_id')
                ->where('payment_provider', 'stripe')
                ->whereIn('payment_method', ['bank_transfer', 'other'])
                ->where(function ($query): void {
                    $query->whereNull('provider_payment_id')->orWhere('provider_payment_id', '');
                })
                ->orderBy('id')
                ->get(['id', 'metadata']);

            $ids = [];
            foreach ($candidates as $row) {
                if ($this->namesStripePayment($row->metadata)) {
                    continue;
                }

                $ids[] = (int) $row->id;
            }

            if ($ids === []) {
                return;
            }

            $updates = ['payment_provider' => 'manual'];
            if (Schema::hasColumn('payments', 'updated_at')) {
                $updates['updated_at'] = now();
            }

            foreach (array_chunk($ids, 200) as $chunk) {
                DB::table('payments')
                    ->whereIn('id', $chunk)
                    ->where('payment_provider', 'stripe')
                    ->update($updates);
            }

            Log::info('Recorded till bank transfer and other payments as manual instead of Stripe.', [
                'payment_ids' => $ids,
            ]);
        } catch (\Throwable $e) {
            Log::error('Could not record till bank transfer and other payments as manual during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Whether the payment's notes name a Stripe payment it was taken with.
     */
    private function namesStripePayment(mixed $metadata): bool
    {
        if (is_string($metadata)) {
            $metadata = json_decode($metadata, true);
        }

        return is_array($metadata) && trim((string) ($metadata['stripe_payment_intent_id'] ?? '')) !== '';
    }

    /**
     * Nothing to undo: these were never Stripe payments.
     */
    public function down(): void
    {
    }
};
