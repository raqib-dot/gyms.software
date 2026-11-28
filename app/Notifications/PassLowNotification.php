<?php

namespace App\Notifications;

use App\Models\Pass;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class PassLowNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Pass $pass,
        protected int $threshold = 3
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
        $gymName = $this->pass->gym->name ?? 'Our Gym';
        $passType = ucfirst($this->pass->type);
        $remaining = $this->pass->remaining;
        $total = $this->pass->total_quantity;
        $usagePercentage = $this->pass->usage_percentage;

        $subject = "Your {$passType} Pass is Running Low";

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$notifiable->first_name}!")
            ->line("Your {$passType} pass is running low on uses.")
            ->line("**Pass Details:**")
            ->line("- Pass Type: {$passType}")
            ->line("- Label: {$this->pass->label}")
            ->line("- Remaining Uses: {$remaining}")
            ->line("- Total Uses: {$total}")
            ->line("- Usage: {$usagePercentage}%")
            ->when($this->pass->expires_at, function ($mail) {
                return $mail->line("- Expires: {$this->pass->expires_at->format('F j, Y')}");
            })
            ->line("**Action Required:**")
            ->line("You have {$remaining} use(s) remaining. Consider purchasing additional passes to avoid interruption in your fitness routine.")
            ->action('Purchase More Passes', url('/passes/purchase'))
            ->line("Thank you for being a valued member of {$gymName}!")
            ->salutation("Best regards,\n{$gymName} Team");
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'pass_low',
            'pass_id' => $this->pass->id,
            'pass_type' => $this->pass->type,
            'pass_label' => $this->pass->label,
            'remaining' => $this->pass->remaining,
            'total_quantity' => $this->pass->total_quantity,
            'usage_percentage' => $this->pass->usage_percentage,
            'threshold' => $this->threshold,
            'expires_at' => $this->pass->expires_at?->toIso8601String(),
            'message' => "Your {$this->pass->type} pass has {$this->pass->remaining} uses remaining",
        ];
    }
}