<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Models\User;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A member whose last membership payment failed has just tried to sign in
 * at the kiosk and was stopped. Staff can go and speak to them.
 */
class UnpaidMemberAtDoorNotification extends Notification
{
    use DeliversToStaff, Queueable;

    public function __construct(
        public readonly User $member,
        public readonly Membership $membership,
        public readonly bool $stopped = true,
    ) {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Unpaid member at the door',
            'message' => $this->summary(),
            'action_url' => route('members.show', $this->member->id),
            'severity' => 'warning',
            'gym_id' => $this->membership->gym_id,
            'entity' => [
                'type' => 'member',
                'id' => $this->member->id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Unpaid member at the door')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary());

        if ($this->includeMemberDetails()) {
            $message->action('View member', route('members.show', $this->member->id));
        }

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        // Texts go to every owner and manager phone, so they carry the least
        // needed to act on: who, and that they were stopped.
        $name = $this->includeMemberDetails()
            ? trim((string) ($this->member->first_name ?: $this->member->name ?: 'A member'))
            : 'A member';

        return "{$name} is at the kiosk with an unpaid membership and was stopped. Check the members page.";
    }

    protected function summary(): string
    {
        $this->membership->loadMissing('membershipPlan');

        $name = $this->includeMemberDetails()
            ? ($this->member->full_name ?? $this->member->name ?? 'A member')
            : 'A member';
        $amount = $this->amountLabel();
        $plan = (string) ($this->membership->membershipPlan?->name ?? 'membership');
        $failedOn = $this->membership->past_due_since?->format('j M');
        $reason = trim((string) $this->membership->last_payment_failure_reason);
        $isContract = (bool) $this->membership->membershipPlan?->isContract();

        $what = $isContract ? "{$amount} {$plan} contract payment" : "{$amount} {$plan} membership payment";
        $when = $failedOn ? " on {$failedOn}" : '';
        $why = $reason !== '' ? " ({$reason})" : '';
        $outcome = $this->stopped ? 'They were stopped at the kiosk.' : 'They were let in for now under your grace period.';

        return "{$name} is at the gym. Their {$what} failed{$when}{$why}. {$outcome}";
    }

    private function amountLabel(): string
    {
        $amount = (float) ($this->membership->membershipPlan?->price ?? $this->membership->price_paid ?? 0);
        $currency = strtoupper((string) ($this->membership->currency ?: 'GBP'));

        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };

        return $symbol.number_format($amount, 2);
    }
}
