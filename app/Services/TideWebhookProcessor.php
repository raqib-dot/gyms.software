<?php

namespace App\Services;

use App\Data\TidePaymentReceived;
use App\Events\PaymentSucceeded;
use App\Exceptions\TideWebhookConflict;
use App\Models\Payment;
use App\Models\PaymentWebhookReceipt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class TideWebhookProcessor
{
    public function process(TidePaymentReceived $event): PaymentWebhookReceipt
    {
        if (trim((string) config('services.tide.account_id')) === '') {
            throw new RuntimeException('Tide receiving account is not configured.');
        }

        $receipt = PaymentWebhookReceipt::query()->firstOrCreate(
            ['provider' => 'tide', 'provider_event_id' => $event->eventId],
            [
                'payload_hash' => $event->payloadHash,
                'event_type' => 'payment.received',
                'status' => 'received',
                'attempts' => 0,
                'reconciliation_data' => $event->reconciliationData(),
            ],
        );

        if (! hash_equals((string) $receipt->payload_hash, $event->payloadHash)) {
            throw new TideWebhookConflict('A Tide event ID was reused with different content.');
        }

        return DB::transaction(function () use ($receipt, $event): PaymentWebhookReceipt {
            $receipt = PaymentWebhookReceipt::query()->lockForUpdate()->findOrFail($receipt->id);
            if ($receipt->isFinal()) {
                return $receipt;
            }

            $receipt->increment('attempts');

            $payment = Payment::withoutGlobalScopes()
                ->where('payment_provider', 'tide')
                ->where('payment_reference', $event->reference)
                ->whereIn('status', ['pending', 'processing'])
                ->lockForUpdate()
                ->first();

            if ($payment === null) {
                return $this->needsReview($receipt, 'payment_not_found');
            }

            if (($reason = $this->mismatchReason($payment, $event)) !== null) {
                return $this->needsReview($receipt, $reason, $payment);
            }

            $payment->metadata = array_merge($payment->metadata ?? [], [
                'tide_transaction_id' => $event->transactionId,
                'tide_event_id' => $event->eventId,
                'tide_account_id' => $event->accountId,
            ]);
            $payment->save();
            $payment->markAsSuccessful($event->transactionId);

            if ($payment->membership_id !== null) {
                $payment->membership()->update(['payment_status' => 'paid']);
            }

            if ($payment->transaction_id !== null) {
                $payment->transaction()->update(['payment_status' => 'paid']);
            }

            $receipt->update([
                'status' => 'processed',
                'reason_code' => null,
                'payment_id' => $payment->id,
                'processed_at' => now(),
            ]);
            DB::afterCommit(fn () => event(new PaymentSucceeded($payment->fresh())));

            return $receipt->fresh();
        }, 3);
    }

    private function mismatchReason(Payment $payment, TidePaymentReceived $event): ?string
    {
        $accountId = trim((string) config('services.tide.account_id'));
        if (! hash_equals($accountId, $event->accountId)) {
            return 'account_mismatch';
        }

        if ($event->direction !== 'credit') {
            return 'direction_mismatch';
        }

        if (strtoupper((string) $payment->currency) !== $event->currency) {
            return 'currency_mismatch';
        }

        $amount = (string) $payment->amount;
        if (preg_match('/\A\d{1,12}\.\d{2}\z/', $amount) !== 1) {
            return 'amount_mismatch';
        }

        [$whole, $fraction] = explode('.', $amount, 2);
        $paymentMinor = ((int) $whole * 100) + (int) $fraction;

        return $paymentMinor === $event->amountMinor ? null : 'amount_mismatch';
    }

    private function needsReview(
        PaymentWebhookReceipt $receipt,
        string $reason,
        ?Payment $payment = null,
    ): PaymentWebhookReceipt {
        $receipt->update([
            'status' => 'needs_review',
            'reason_code' => $reason,
            'payment_id' => $payment?->id,
            'processed_at' => now(),
        ]);
        Log::warning('Tide webhook requires reconciliation', [
            'provider_event_id' => $receipt->provider_event_id,
            'reason_code' => $reason,
            'reconciliation_data' => $receipt->reconciliation_data,
        ]);

        return $receipt->fresh();
    }
}
