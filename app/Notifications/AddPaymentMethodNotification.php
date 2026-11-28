<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The member asked for automatic renewal (at the kiosk or in the portal) but
 * has no card or Direct Debit we can charge. Sends them the link to add one.
 */
class AddPaymentMethodNotification extends Notification implements ShouldQueue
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
        $dueDate = $this->membership->next_billing_date?->format('j M Y');

        $mail = (new MailMessage)
            ->subject("Add a card or Direct Debit for your {$gymName} membership")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,')
            ->line("You asked for your {$planName} membership to renew automatically. To do that we need a card or a Direct Debit to take the payment from.");

        if ($dueDate) {
            $mail->line("Your next payment is due on {$dueDate}. If nothing is set up by then, you will need to pay at the gym.");
        }

        if ($gym) {
            $mail->action('Add a card or Direct Debit', MemberPortalUrl::billing($gym));
        }

        return $mail->salutation($gymName);
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'add_payment_method',
            'membership_id' => $this->membership->id,
            'message' => 'Add a card or Direct Debit so your membership renews automatically.',
        ];
    }
}
