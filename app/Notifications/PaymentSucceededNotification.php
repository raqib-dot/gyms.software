<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentSucceededNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Payment $payment)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Payment succeeded',
            'message' => $this->summary(),
            'action_url' => route('reports.revenue'),
            'severity' => 'info',
            'gym_id' => $this->payment->gym_id,
            'entity' => [
                'type' => 'payment',
                'id' => $this->payment->id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->payment;

        $message = (new MailMessage)
            ->subject('Payment received — '.($payment->formatted_amount ?? (string) $payment->amount))
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary())
            ->action('View revenue report', route('reports.revenue'));

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary();
    }

    protected function summary(): string
    {
        $payment = $this->payment->loadMissing('user');

        $amount = $payment->formatted_amount ?? (string) $payment->amount;
        $memberName = $this->includeMemberDetails()
            ? ($payment->user?->full_name ?? $payment->user?->name)
            : null;

        return $memberName
            ? sprintf('Payment received: %s from %s.', $amount, $memberName)
            : sprintf('Payment received: %s.', $amount);
    }
}
