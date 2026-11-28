<?php

use App\Models\Payment;
use Carbon\CarbonInterface;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * A recurring membership bought on a gym's website is a Stripe subscription.
 * Its first payment was written down twice: once by the checkout return page,
 * keyed on the Checkout Session (cs_...), and again by the Connect invoice
 * webhook, keyed on the subscription's first invoice (in_...). The member was
 * charged once, but revenue and the member's history showed it twice, and
 * both rows could be refunded.
 *
 * The webhook now matches that invoice to the return page's row. This puts
 * right the pairs written before it did. A pair is the same gym, member,
 * amount and currency, written within an hour of each other, where the
 * invoice row is the subscription's earliest one and the checkout row names
 * the same subscription. The later row of the pair is marked cancelled with
 * a note saying which row holds the money. Nothing is deleted.
 *
 * Only pairs where both rows still say succeeded are touched: a refunded row
 * means staff have already dealt with it. Running it again finds nothing to
 * change, because the marked row is no longer succeeded.
 */
return new class extends Migration
{
    /**
     * The webhook usually lands within seconds of the return page. An hour
     * leaves room for Stripe's retries while staying well clear of the
     * next invoice, even on a daily plan.
     */
    private const PAIR_WINDOW_MINUTES = 60;

    public function up(): void
    {
        // A repair that fails must not stop the deploy. The rows stay as they
        // were and this can be run again once the cause is fixed.
        try {
            if (!Schema::hasTable('payments') || !Schema::hasColumn('payments', 'metadata')) {
                return;
            }

            Payment::query()
                ->withoutGlobalScope('gym')
                ->where('payment_provider', 'stripe')
                ->where('provider_payment_id', 'like', 'cs%')
                ->where('status', 'succeeded')
                ->orderBy('id')
                ->chunkById(200, function ($checkoutPayments): void {
                    foreach ($checkoutPayments as $checkoutPayment) {
                        try {
                            $this->markDoubledFirstPayment($checkoutPayment);
                        } catch (\Throwable $e) {
                            Log::error('Could not check a website Stripe first payment for a double', [
                                'payment_id' => $checkoutPayment->id,
                                'error' => $e->getMessage(),
                            ]);
                        }
                    }
                });
        } catch (\Throwable $e) {
            Log::error('Marking doubled website Stripe first payments failed during migrate', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function markDoubledFirstPayment(Payment $checkoutPayment): void
    {
        if (!str_starts_with(trim((string) $checkoutPayment->provider_payment_id), 'cs_')) {
            return;
        }

        $checkoutMetadata = is_array($checkoutPayment->metadata) ? $checkoutPayment->metadata : [];
        if ((string) ($checkoutMetadata['source'] ?? '') !== 'public_website_checkout') {
            return;
        }

        $subscriptionId = trim((string) ($checkoutMetadata['stripe_subscription_id'] ?? ''));
        if ($subscriptionId === '') {
            return;
        }

        // The subscription's earliest invoice row. When the webhook recorded
        // the first invoice, this is it; a later month is never the earliest
        // unless the first was never recorded, and then it is weeks away and
        // falls outside the window.
        $invoicePayment = Payment::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', (int) $checkoutPayment->gym_id)
            ->where('payment_provider', 'stripe')
            ->where('provider_payment_id', 'like', 'in%')
            ->where('metadata->stripe_subscription_id', $subscriptionId)
            ->orderBy('created_at')
            ->orderBy('id')
            ->first();

        if (!$invoicePayment instanceof Payment
            || !str_starts_with(trim((string) $invoicePayment->provider_payment_id), 'in_')
            || (string) $invoicePayment->status !== 'succeeded'
            || (int) $invoicePayment->user_id !== (int) $checkoutPayment->user_id
            || strtoupper(trim((string) $invoicePayment->currency)) !== strtoupper(trim((string) $checkoutPayment->currency))
            || abs((float) $invoicePayment->amount - (float) $checkoutPayment->amount) >= 0.005) {
            return;
        }

        // Already matched to its first invoice, and this is another one.
        $linkedInvoiceId = trim((string) ($checkoutMetadata['stripe_invoice_id'] ?? ''));
        if ($linkedInvoiceId !== '' && $linkedInvoiceId !== trim((string) $invoicePayment->provider_payment_id)) {
            return;
        }

        $checkoutWritten = $checkoutPayment->created_at;
        $invoiceWritten = $invoicePayment->created_at;
        if (!$checkoutWritten instanceof CarbonInterface || !$invoiceWritten instanceof CarbonInterface
            || abs($checkoutWritten->diffInMinutes($invoiceWritten, false)) > self::PAIR_WINDOW_MINUTES) {
            return;
        }

        // The later row is the copy. Ties go by id, which is write order.
        $invoiceIsLater = $invoiceWritten->gt($checkoutWritten)
            || ($invoiceWritten->eq($checkoutWritten) && (int) $invoicePayment->id > (int) $checkoutPayment->id);
        [$kept, $copy] = $invoiceIsLater
            ? [$checkoutPayment, $invoicePayment]
            : [$invoicePayment, $checkoutPayment];

        $copyMetadata = is_array($copy->metadata) ? $copy->metadata : [];
        $copyMetadata['duplicate_of_payment_id'] = (int) $kept->id;
        $copyMetadata['duplicate_marked_at'] = now()->toIso8601String();
        $copyMetadata['duplicate_reason'] = 'The first payment of a website Stripe subscription, written by the checkout return and again by the invoice webhook.';

        $copy->forceFill([
            'status' => 'cancelled',
            'next_retry_at' => null,
            'metadata' => $copyMetadata,
        ])->save();

        $keptMetadata = is_array($kept->metadata) ? $kept->metadata : [];
        $keptMetadata['duplicate_payment_id'] = (int) $copy->id;
        // Link the invoice to the row that keeps the money, as the webhook
        // now does, so the pair reads the same as one written today.
        if ($kept === $checkoutPayment && trim((string) ($keptMetadata['stripe_invoice_id'] ?? '')) === '') {
            $keptMetadata['stripe_invoice_id'] = (string) $invoicePayment->provider_payment_id;
        }

        $kept->forceFill([
            'billing_period_start' => $kept->billing_period_start ?? $copy->billing_period_start,
            'billing_period_end' => $kept->billing_period_end ?? $copy->billing_period_end,
            'metadata' => $keptMetadata,
        ])->save();

        Log::warning('Marked a doubled website Stripe first payment as a copy; the member was charged once', [
            'gym_id' => $kept->gym_id,
            'user_id' => $kept->user_id,
            'kept_payment_id' => $kept->id,
            'marked_payment_id' => $copy->id,
            'stripe_subscription_id' => $subscriptionId,
        ]);
    }

    /**
     * Nothing to undo: the second row was a copy of the first.
     */
    public function down(): void
    {
    }
};
