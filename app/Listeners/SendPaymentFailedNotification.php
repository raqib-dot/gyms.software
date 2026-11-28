<?php

namespace App\Listeners;

use App\Events\PaymentFailed;
use App\Notifications\PaymentFailedNotification;
use App\Services\GymStaffNotificationSettings;
use App\Services\GymStaffNotifier;

class SendPaymentFailedNotification
{
    public function __construct(protected GymStaffNotifier $notifier)
    {
    }

    public function handle(PaymentFailed $event): void
    {
        $payment = $event->payment->loadMissing('user');

        $this->notifier->send(
            $payment->gym_id,
            GymStaffNotificationSettings::paymentFailureKey($payment),
            new PaymentFailedNotification($payment)
        );
    }
}
