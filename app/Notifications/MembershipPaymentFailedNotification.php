<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Models\Payment;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Told to the member the moment a recurring membership payment fails.
 */
class MembershipPaymentFailedNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Membership $membership,
        protected ?Payment $payment,
        protected string $reason,
    ) {}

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
        $amount = $this->amountLabel();
        $firstName = trim((string) ($notifiable->first_name ?? $notifiable->name ?? ''));

        $mail = (new MailMessage)
            ->subject("Your {$gymName} payment didn't go through")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,')
            ->line("We tried to take {$amount} for your {$planName} membership and it didn't go through.")
            ->line("Reason: {$this->reason}");

        if ($this->membership->isUnderContract() && $this->membership->minimumContractEndDate()) {
            $mail->line('Your contract runs until '.$this->membership->minimumContractEndDate()->format('j M Y').'. Once this payment is made, your membership carries on as normal.');
        }

        $mail->line('Until it is paid you will not be able to sign in at the gym.');

        if ($gym) {
            $mail->action('Pay now', MemberPortalUrl::billing($gym));
        }

        return $mail
            ->line('You can also pay at reception or at the sign-in kiosk next time you are in.')
            ->salutation("{$gymName}");
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'membership_payment_failed',
            'membership_id' => $this->membership->id,
            'payment_id' => $this->payment?->id,
            'amount' => $this->amountLabel(),
            'reason' => $this->reason,
            'message' => "Your payment of {$this->amountLabel()} didn't go through. {$this->reason}",
        ];
    }

    private function amountLabel(): string
    {
        $amount = $this->payment
            ? (float) $this->payment->amount
            : (float) ($this->membership->membershipPlan?->price ?? $this->membership->price_paid ?? 0);
        $currency = strtoupper((string) ($this->payment?->currency ?: $this->membership->currency ?: 'GBP'));

        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };

        return $symbol.number_format($amount, 2);
    }
}
