<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\StripePaymentFailure;
use App\Notifications\Concerns\DeliversToStaff;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * The gym's own subscription invoice to the platform failed to collect.
 * Sent from the platform, so a reply about the bill reaches us and not the
 * gym's own mailbox.
 */
class PlatformBillingFailedNotification extends Notification implements ForcesPlatformMailSender
{
    use DeliversToStaff, Queueable;

    public function __construct(public readonly StripePaymentFailure $failure)
    {
    }

    public function toDatabase(object $notifiable): array
    {
        return [
            'title' => 'Subscription payment failed',
            'message' => $this->summary(),
            'action_url' => route('settings.billing'),
            'severity' => 'warning',
            'gym_id' => $this->failure->gym_id,
            'entity' => [
                'type' => 'stripe_payment_failure',
                'id' => $this->failure->id,
            ],
        ];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Your subscription payment failed')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line($this->summary())
            ->line('Update your billing details to keep your plan active.')
            ->action('Go to Billing', route('settings.billing'));

        return $this->appendSupportContact($message);
    }

    public function smsText(): string
    {
        return $this->summary().' Update your billing details to keep your plan active.';
    }

    protected function summary(): string
    {
        $amount = $this->formattedAmount();

        $base = $amount
            ? sprintf('Your subscription payment of %s failed.', $amount)
            : 'Your subscription payment failed.';

        $reason = trim((string) $this->failure->failure_message);

        return $reason !== '' ? $base.' '.$reason : $base;
    }

    protected function formattedAmount(): ?string
    {
        $minor = $this->failure->amount_due_minor;

        if (! is_numeric($minor)) {
            return null;
        }

        $currency = strtoupper(trim((string) $this->failure->currency)) ?: 'GBP';
        $symbol = match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };

        return $symbol.number_format(((int) $minor) / 100, 2);
    }
}
