<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MembershipExpiringSoon extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Membership $membership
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
        $this->membership->loadMissing('gym', 'membershipPlan');

        $daysRemaining = (int) now()->startOfDay()->diffInDays($this->membership->end_date->copy()->startOfDay(), false);
        $gym = $this->membership->gym;
        $gymName = $gym?->name ?? 'your gym';
        $planName = $this->membership->membershipPlan?->name ?? 'membership';
        $endsOn = $this->membership->end_date->format('j M Y');
        $firstName = trim((string) ($notifiable->first_name ?? $notifiable->name ?? ''));

        // Members who pay at the gym are not "expiring": their month is simply
        // up, and they pay next time they are in. The wording says so.
        $paysAtGym = ! $this->membership->auto_renew;

        $mail = (new MailMessage)
            ->subject($paysAtGym
                ? "Your {$gymName} membership is up on {$endsOn}"
                : "Your {$gymName} membership ends on {$endsOn}")
            ->greeting($firstName !== '' ? "Hello {$firstName}," : 'Hello,');

        if ($paysAtGym) {
            $mail->line($daysRemaining > 0
                ? "Your {$planName} membership is paid up to {$endsOn}, {$daysRemaining} ".($daysRemaining === 1 ? 'day' : 'days')." from now."
                : "Your {$planName} membership is paid up to {$endsOn}.")
                ->line('Pay at the sign-in kiosk or at reception next time you are in, or pay online, and it carries straight on.');
        } else {
            $mail->line("Your {$planName} membership at {$gymName} ends on {$endsOn}.")
                ->line('To keep training with us, renew before then.');
        }

        if ($gym) {
            $mail->action($paysAtGym ? 'Pay online' : 'Renew online', MemberPortalUrl::billing($gym));
        }

        return $mail->salutation($gymName);
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'membership_expiring',
            'membership_id' => $this->membership->id,
            'plan_name' => $this->membership->membershipPlan->name ?? 'Membership',
            'end_date' => $this->membership->end_date->toIso8601String(),
            'days_remaining' => now()->diffInDays($this->membership->end_date),
            'message' => "Your membership expires in " . now()->diffInDays($this->membership->end_date) . " days",
        ];
    }
}