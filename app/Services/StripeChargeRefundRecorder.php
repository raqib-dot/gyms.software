<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\Transaction;
use App\Support\Payments\StripeMinorUnits;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Books a refund Stripe tells us about (charge.refunded on a gym's own
 * account) against the card payment it gave back.
 *
 * A gym can refund a card payment in its Stripe dashboard, and the till used
 * to send staff there for every card refund. Nothing brought those refunds
 * back, so the sale stayed in the day's takings at full value, the stock
 * stayed off the shelf and a membership sold at the till stayed active.
 *
 * Each Stripe refund is booked once, by its id: a refund made from the till
 * already carries its id and is skipped, and so is an event Stripe sends
 * again. A refund Stripe says failed or was cancelled is not booked.
 */
class StripeChargeRefundRecorder
{
    public const REASON = 'Refunded in Stripe';

    public function __construct(
        private readonly PaymentService $payments,
        private readonly StripeRefundService $stripeRefunds,
        private readonly TransactionService $transactions,
    ) {}

    /**
     * Returns what happened: 'booked', 'nothing_new' or 'not_ours'.
     *
     * Throws when the refunds could not be read from Stripe, so the webhook
     * answers with an error and Stripe sends the event again.
     *
     * $afterTheFact is for refunds made before the app recorded them
     * (stripe:book-dashboard-refunds). The money is booked and the sale
     * marked refunded, but the stock and any membership are left alone:
     * staff may have put them right by hand since.
     */
    public function record(Gym $gym, string $accountId, object $charge, bool $afterTheFact = false): string
    {
        [$chargeId, $intentId] = $this->chargeReferences($charge);

        $payment = $this->paymentFor($gym, $chargeId, $intentId);
        if (! $payment instanceof Payment) {
            return 'not_ours';
        }

        // Read before any row is locked: Stripe is not kept waiting on.
        $refunds = $this->refundsOn($gym, $accountId, $charge, $chargeId);
        $fallbackCurrency = (string) (data_get($charge, 'currency') ?: $payment->currency ?: 'GBP');

        return DB::transaction(function () use ($payment, $refunds, $fallbackCurrency, $afterTheFact): string {
            // The same lock a refund made at the till holds, taken first as
            // the till does. Two deliveries of this event then book and tidy
            // up one after the other, so the stock goes back only once.
            $payment = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $payment instanceof Payment) {
                return 'not_ours';
            }

            $saleRefundedBefore = $this->saleRefunded($payment);
            $booked = 0.0;

            foreach ($refunds as $refund) {
                // Pending is a card refund on its way back to the card.
                if (! self::counts($refund)) {
                    continue;
                }

                $refundId = trim((string) data_get($refund, 'id', ''));
                $amount = self::amountOf($refund, $fallbackCurrency);
                $created = (int) data_get($refund, 'created', 0);

                $refundedBefore = round((float) $payment->refund_amount, 2);
                $refunded = $this->payments->recordProviderRefund(
                    $payment,
                    $amount,
                    $refundId,
                    self::REASON,
                    $created > 0 ? Carbon::createFromTimestamp($created) : null,
                    undoTillMembership: ! $afterTheFact,
                );

                if ($refunded instanceof Payment) {
                    $booked = round($booked + (float) $refunded->refund_amount - $refundedBefore, 2);
                    $payment = $refunded;
                }
            }

            if ($booked < 0.01) {
                return 'nothing_new';
            }

            Log::info('A refund made in Stripe was booked', [
                'gym_id' => $payment->gym_id,
                'payment_id' => $payment->id,
                'amount' => $booked,
            ]);

            $this->tidyUpSale($payment, $booked, $saleRefundedBefore, putStockBack: ! $afterTheFact);

            return 'booked';
        });
    }

    /**
     * The refunds on this charge that are not booked yet, and the payment
     * they would be booked against. Nothing is booked.
     *
     * @return array{payment: Payment|null, refunds: array<int, array{id: string, amount: float}>}
     */
    public function unbooked(Gym $gym, string $accountId, object $charge): array
    {
        [$chargeId, $intentId] = $this->chargeReferences($charge);

        $payment = $this->paymentFor($gym, $chargeId, $intentId);
        if (! $payment instanceof Payment) {
            return ['payment' => null, 'refunds' => []];
        }

        $known = data_get($payment->metadata, 'provider_refund_ids', []);
        $known = is_array($known) ? array_map('strval', $known) : [];
        $fallbackCurrency = (string) (data_get($charge, 'currency') ?: $payment->currency ?: 'GBP');
        $unbooked = [];

        foreach ($this->refundsOn($gym, $accountId, $charge, $chargeId) as $refund) {
            $refundId = trim((string) data_get($refund, 'id', ''));

            if ($refundId !== '' && self::counts($refund) && ! in_array($refundId, $known, true)) {
                $unbooked[] = ['id' => $refundId, 'amount' => self::amountOf($refund, $fallbackCurrency)];
            }
        }

        return ['payment' => $payment, 'refunds' => $unbooked];
    }

    /**
     * @return array{0: string, 1: string} the charge id and its payment intent id
     */
    private function chargeReferences(object $charge): array
    {
        $intent = data_get($charge, 'payment_intent');

        return [
            trim((string) data_get($charge, 'id', '')),
            trim((string) (is_object($intent) ? data_get($intent, 'id', '') : ($intent ?? ''))),
        ];
    }

    /**
     * Whether Stripe has made, or is making, this refund. Failed and
     * cancelled refunds gave nothing back.
     */
    private static function counts(mixed $refund): bool
    {
        return in_array((string) data_get($refund, 'status', ''), ['succeeded', 'pending'], true);
    }

    private static function amountOf(mixed $refund, string $fallbackCurrency): float
    {
        return StripeMinorUnits::toAmount(
            data_get($refund, 'amount', 0),
            (string) (data_get($refund, 'currency') ?: $fallbackCurrency)
        );
    }

    /**
     * The one card payment this charge paid. A payment Stripe took for
     * another gym, or one we cannot tell apart from another, is left alone.
     */
    private function paymentFor(Gym $gym, string $chargeId, string $intentId): ?Payment
    {
        $references = array_values(array_filter([$intentId, $chargeId], static fn (string $value): bool => $value !== ''));
        if ($references === []) {
            return null;
        }

        $matches = Payment::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('gym_id', (int) $gym->id)
            ->where('payment_provider', 'stripe')
            // A refund's own ledger row is negative and is never refunded.
            ->where('amount', '>', 0)
            ->where(function ($query) use ($references, $intentId): void {
                $query->whereIn('provider_payment_id', $references);

                if ($intentId !== '') {
                    $query->orWhere('metadata->stripe_payment_intent_id', $intentId);
                }
            })
            ->limit(2)
            ->get();

        if ($matches->count() > 1) {
            Log::warning('A refund made in Stripe matches more than one payment; not booked', [
                'gym_id' => $gym->id,
                'charge' => $chargeId,
                'payment_intent' => $intentId,
                'payment_ids' => $matches->pluck('id')->all(),
            ]);

            return null;
        }

        return $matches->first();
    }

    /**
     * The refunds on the charge. An older event carries them itself; since
     * Stripe's 2022-11-15 API a charge does not, so they are read from Stripe.
     *
     * @return array<int, mixed>
     */
    private function refundsOn(Gym $gym, string $accountId, object $charge, string $chargeId): array
    {
        $listed = data_get($charge, 'refunds');
        $data = data_get($listed, 'data');

        if (is_array($data) && $data !== [] && ! (bool) data_get($listed, 'has_more', false)) {
            return $data;
        }

        if ($chargeId === '') {
            return [];
        }

        return $this->stripeRefunds->refundsForCharge($gym, $accountId, $chargeId);
    }

    /**
     * What has been given back so far on the sale this payment belongs to.
     */
    private function saleRefunded(Payment $payment): float
    {
        if (! $payment->transaction_id) {
            return 0.0;
        }

        return round((float) Payment::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('transaction_id', (int) $payment->transaction_id)
            ->sum('refund_amount'), 2);
    }

    /**
     * Mark the sale refunded, as a refund at the till does, and put the stock
     * back when this refund is the one that gives back the whole sale.
     *
     * The money has gone back and been booked by now. A problem here is
     * logged and does not undo the booking.
     */
    private function tidyUpSale(Payment $payment, float $booked, float $saleRefundedBefore, bool $putStockBack): void
    {
        if (! $payment->transaction_id) {
            return;
        }

        try {
            DB::transaction(function () use ($payment, $booked, $saleRefundedBefore, $putStockBack): void {
                $sale = Transaction::query()
                    ->withoutGlobalScopes()
                    ->whereNull('deleted_at')
                    ->whereKey((int) $payment->transaction_id)
                    ->where('gym_id', (int) $payment->gym_id)
                    ->first();

                if (! $sale instanceof Transaction) {
                    return;
                }

                $paid = round((float) $sale->amount_paid, 2);
                $refundedNow = round($saleRefundedBefore + $booked, 2);
                $inFull = $paid > 0 && $refundedNow + 0.0001 >= $paid;

                $update = [
                    'staff_notes' => $this->transactions->appendStaffNote(
                        $sale,
                        sprintf('Refunded %s in Stripe', number_format($booked, 2))
                    ),
                ];

                if (in_array((string) $sale->status, ['completed', 'partially_refunded', 'refunded'], true)) {
                    $update['status'] = $inFull ? 'refunded' : 'partially_refunded';
                }

                $sale->update($update);

                // Only the refund that crosses the line puts the stock back,
                // as at the till: a part refund does not say which items came
                // back, and once earlier refunds cover the sale it is back.
                if ($putStockBack && $inFull && $saleRefundedBefore + 0.0001 < $paid) {
                    $sale->loadMissing('items');

                    foreach ($sale->items as $item) {
                        if ($item->product_id && (int) $item->quantity > 0) {
                            app(ProductService::class)->adjustStock(
                                (int) $item->product_id,
                                (int) $item->quantity,
                                'refund',
                                "Refunded in Stripe, transaction {$sale->transaction_number}"
                            );
                        }
                    }
                }
            });
        } catch (\Throwable $e) {
            Log::warning('A refund made in Stripe was booked but its sale could not be updated', [
                'gym_id' => $payment->gym_id,
                'payment_id' => $payment->id,
                'transaction_id' => $payment->transaction_id,
                'amount' => $booked,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
