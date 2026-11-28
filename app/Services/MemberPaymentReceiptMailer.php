<?php

namespace App\Services;

use App\Models\Payment;
use App\Models\User;
use App\Notifications\PaymentSuccessful;
use App\Services\Offline\OfflineMode;
use App\Support\Billing\GymReceiptSettings;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Emails a member the receipt for a payment that has just gone through.
 *
 * "Email a receipt automatically" under Settings > Payments is on unless the
 * gym turned it off, and the platform's "Payment Receipts" switch can stop
 * every receipt. Nothing ever sent the receipt, so neither switch did
 * anything. This runs when a payment succeeds (the PaymentSucceeded event).
 *
 * A payment is emailed once. The event can fire twice for one payment (a
 * renewal records its success and the caller announces it too), so the
 * first send marks the payment and a second one finds the mark.
 *
 * Receipts do not use up the gym's monthly email allowance and are never
 * held back by it (GymEmailLimitService::UNMETERED_CLASSES). Counted, they
 * could use the whole allowance and stop the gym's payment-failed notices.
 */
class MemberPaymentReceiptMailer
{
    public function __construct(
        private readonly ReceiptNumberService $numbers,
        private readonly EmailNotificationSettingsService $emailSettings,
    ) {}

    /**
     * Send once the payment is saved for good. Inside a database
     * transaction that may still roll back, the send waits for the commit.
     */
    public function sendAfterCommit(Payment $payment): void
    {
        $paymentId = (int) $payment->getKey();
        if ($paymentId <= 0) {
            return;
        }

        DB::afterCommit(function () use ($paymentId): void {
            try {
                $this->send($paymentId);
            } catch (\Throwable $e) {
                // A receipt email must never make a payment look failed.
                Log::warning('Member payment receipt email could not be sent', [
                    'payment_id' => $paymentId,
                    'error' => $e->getMessage(),
                ]);
            }
        });
    }

    /**
     * @return bool whether a receipt was sent
     */
    public function send(int $paymentId): bool
    {
        $payment = Payment::query()->withoutGlobalScopes()->with(['gym', 'user'])->find($paymentId);
        if (! $payment instanceof Payment || ! $this->shouldSend($payment)) {
            return false;
        }

        if (! $this->claim($payment)) {
            return false;
        }

        // The number is fixed now, so the email, the portal and the staff
        // screen all show the same one.
        $this->numbers->forPayment($payment);

        try {
            $payment->user->notify(new PaymentSuccessful($payment));
        } catch (\Throwable $e) {
            $this->release($payment);

            throw $e;
        }

        return true;
    }

    private function shouldSend(Payment $payment): bool
    {
        $gym = $payment->gym;
        $member = $payment->user;

        if ($gym === null || ! $member instanceof User) {
            return false;
        }

        if ($payment->status !== 'succeeded' || (float) $payment->amount <= 0 || PaymentService::isRefundEntry($payment)) {
            return false;
        }

        if (trim((string) data_get($payment->metadata, 'receipt_emailed_at', '')) !== '') {
            return false;
        }

        if (! self::canReceiveEmail((string) $member->email)) {
            return false;
        }

        if (! GymReceiptSettings::automaticReceipts($gym) || ! $this->emailSettings->enabled('payment_receipts')) {
            return false;
        }

        // The hub in the gym works from a copy of the database and sends no
        // email. A payment taken on the hub is not emailed later either: the
        // offline sync writes it to the cloud node without announcing a
        // payment, so this never runs for it there.
        try {
            return ! app(OfflineMode::class)->isHub();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * A real address. The till gives a member who has no email an address on
     * the reserved .invalid domain (till-<gym>-<random>@no-email.invalid),
     * which no mail server accepts; sending to it only fails and retries.
     */
    public static function canReceiveEmail(string $email): bool
    {
        $email = strtolower(trim($email));
        if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
            return false;
        }

        $domain = rtrim((string) substr($email, (int) strrpos($email, '@') + 1), '.');

        return $domain !== 'invalid' && ! str_ends_with($domain, '.invalid');
    }

    /**
     * Mark the payment as emailed under its row lock. False when another
     * send got there first.
     */
    private function claim(Payment $payment): bool
    {
        return DB::transaction(function () use ($payment): bool {
            $locked = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof Payment || trim((string) data_get($locked->metadata, 'receipt_emailed_at', '')) !== '') {
                return false;
            }

            $metadata = is_array($locked->metadata) ? $locked->metadata : [];
            $metadata['receipt_emailed_at'] = now()->toIso8601String();
            // Saved quietly: the payment's saved events clear the gym's report
            // figures, and marking a receipt as emailed changes none of them.
            $locked->timestamps = false;
            $locked->forceFill(['metadata' => $metadata])->saveQuietly();

            $payment->forceFill(['metadata' => $metadata])->syncOriginalAttribute('metadata');

            return true;
        });
    }

    private function release(Payment $payment): void
    {
        try {
            DB::transaction(function () use ($payment): void {
                $locked = Payment::query()
                    ->withoutGlobalScopes()
                    ->whereKey($payment->getKey())
                    ->lockForUpdate()
                    ->first();

                if (! $locked instanceof Payment) {
                    return;
                }

                $metadata = is_array($locked->metadata) ? $locked->metadata : [];
                unset($metadata['receipt_emailed_at']);
                $locked->timestamps = false;
                $locked->forceFill(['metadata' => $metadata])->saveQuietly();
            });
        } catch (\Throwable) {
            // Leaving the mark only means this payment is not emailed again.
        }
    }
}
