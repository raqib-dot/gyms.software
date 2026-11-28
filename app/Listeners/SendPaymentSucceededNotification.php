<?php

namespace App\Listeners;

use App\Events\PaymentSucceeded;
use App\Notifications\PaymentSucceededNotification;
use App\Services\GymStaffNotifier;
use App\Services\MemberPaymentReceiptMailer;
use Illuminate\Support\Facades\Log;

class SendPaymentSucceededNotification
{
    public function __construct(
        protected GymStaffNotifier $notifier,
        protected MemberPaymentReceiptMailer $receipts,
    ) {
    }

    public function handle(PaymentSucceeded $event): void
    {
        $payment = $event->payment->loadMissing('user');

        // The member's receipt email. It is sent from here, beside the
        // gym's own "payment received" email, because nothing else sent it.
        // Either one failing must not stop the other.
        try {
            $this->receipts->sendAfterCommit($payment);
        } catch (\Throwable $e) {
            Log::warning('Member payment receipt email could not be queued', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->notifier->send($payment->gym_id, 'payment_received', new PaymentSucceededNotification($payment));
    }
}
