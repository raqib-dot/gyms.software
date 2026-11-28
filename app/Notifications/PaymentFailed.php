<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PaymentFailed extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Payment $payment,
        protected ?string $reason = null
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $gymName = $this->payment->gym->name ?? 'Our Gym';
        $amount = number_format($this->payment->amount, 2);

        return (new MailMessage)
            ->subject("Payment Failed - Action Required")
            ->greeting("Hello {$notifiable->first_name},")
            ->line("Unfortunately, we were unable to process your payment.")
            ->line("**Payment Details:**")
            ->line("- Amount: £{$amount}")
            ->line("- Reference: {$this->payment->reference}")
            ->line("- Date: " . $this->payment->created_at->format('F j, Y \a\t g:i A'))
            ->when($this->reason, fn($mail) => $mail->line("- Reason: {$this->reason}"))
            ->line("Please update your payment details or try again to avoid any interruption to your membership.")
            ->action('Update Payment Method', url('/settings/billing'))
            ->line("If you need assistance, please contact our reception desk.")
            ->salutation("Best regards,\n{$gymName} Team");
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'payment_failed',
            'payment_id' => $this->payment->id,
            'amount' => $this->payment->amount,
            'reference' => $this->payment->reference,
            'reason' => $this->reason,
            'message' => "Payment of £" . number_format($this->payment->amount, 2) . " failed",
        ];
    }
}