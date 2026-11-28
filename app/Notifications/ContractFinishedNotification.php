<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * A contract set to end when its term is up has reached that date. No more
 * payments will be taken.
 */
class ContractFinishedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(protected Membership $membership)
    {
    }

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $this->membership->loadMissing('gym', 'membershipPlan');

        $gym = $this->membership->gym;
        $gymName = (string) ($gym?->name ?? 'your gym');
        $planName = (string) ($this->membership->membershipPlan?->name ?? 'membership');
        $firstName = trim((string) ($notifiable->first_name ?? $notifiable->name ?? ''));
        $endedOn = ($this->membership->end_date ?? $this->membership->minimumContractEndDate())?->format('j M Y');

        $mail = (new MailMessage)
            ->subject("Your {$gymName} contract has finished")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,')
            ->line($endedOn
                ? "Your {$planName} contract finished on {$endedOn}. No more payments will be taken."
                : "Your {$planName} contract has finished. No more payments will be taken.")
            ->line('If you would like to keep training with us, pick a new membership at reception or on our website.');

        if ($gym) {
            $mail->action('View my membership', MemberPortalUrl::billing($gym));
        }

        return $mail->salutation($gymName);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'contract_finished',
            'membership_id' => $this->membership->id,
            'message' => 'Your contract has finished. No more payments will be taken.',
        ];
    }
}
