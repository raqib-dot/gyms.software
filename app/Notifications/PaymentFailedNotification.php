<?php

namespace App\Notifications;

use App\Models\Payment;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentFailedNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly Payment $payment)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Payment failed',
            'message' => $this->summary(),
            'action_url' => route('reports.revenue'),
            'severity' => 'warning',
            'gym_id' => $this->payment->gym_id,
            'entity' => [
                'type' => 'payment',
                'id' => $this->payment->id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->payment->loadMissing('user');

        $message = (new MailMessage)
            ->subject('Payment failed — '.($payment->formatted_amount ?? (string) $payment->amount))
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary())
            ->line('Method: '.$payment->payment_method_display.' via '.$payment->provider_display.'.');

        if ($this->includeMemberDetails() && $payment->user_id) {
            $message->action('View member', route('members.show', $payment->user_id));
        } else {
            $message->action('View revenue report', route('reports.revenue'));
        }

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary();
    }

    protected function summary(): string
    {
        $payment = $this->payment->loadMissing('user', 'membership.membershipPlan');

        $amount = $payment->formatted_amount ?? (string) $payment->amount;
        $memberName = $this->includeMemberDetails()
            ? ($payment->user?->full_name ?? $payment->user?->name)
            : null;
        $reason = $payment->failure_reason ? (string) $payment->failure_reason : null;

        // A contract payment is worth naming as such: the member owes it for
        // the rest of the term, so the owner will want to chase it.
        $membership = $payment->membership;
        $plan = $membership?->membershipPlan;
        $isContract = (bool) ($plan?->isContract());
        $label = $isContract ? 'Contract payment failed' : 'Payment failed';

        $base = $memberName
            ? sprintf('%s: %s from %s.', $label, $amount, $memberName)
            : sprintf('%s: %s.', $label, $amount);

        if ($isContract && $plan) {
            $contractEnd = $membership?->minimumContractEndDate();
            $base .= sprintf(
                ' %s, %d-month contract%s.',
                (string) $plan->name,
                $plan->effectiveMinimumContractMonths(),
                $contractEnd ? ' to '.$contractEnd->format('j M Y') : ''
            );
        }

        return $reason ? ($base.' '.$reason) : $base;
    }
}
