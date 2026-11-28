<?php

namespace App\Notifications;

use App\Models\Membership;
use App\Support\EmailConsent;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class MemberReactivationNotification extends Notification implements ShouldQueue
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
        // A "come back" nudge is optional mail: a member who switched off
        // email notifications in the member portal does not get it.
        return EmailConsent::memberTurnedOffOptionalEmails($notifiable)
            ? ['database']
            : ['mail', 'database'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $gymName = $this->membership->gym->name ?? 'Our Gym';
        $planName = $this->membership->membershipPlan->name ?? 'Membership';

        return (new MailMessage)
            ->subject("We Miss You at {$gymName}!")
            ->greeting("Hello {$notifiable->first_name}!")
            ->line("We noticed you haven't visited {$gymName} for a while. Your {$planName} membership is still active, and we'd love to see you back!")
            ->line("**Membership Details:**")
            ->line("- Plan: {$planName}")
            ->line("- Status: Active")
            ->action('Visit Us Today', url('/dashboard'))
            ->line("If you have any questions or need assistance, please don't hesitate to contact us.")
            ->salutation("Best regards,\n{$gymName} Team");
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'member_reactivation',
            'membership_id' => $this->membership->id,
            'plan_name' => $this->membership->membershipPlan->name ?? 'Membership',
            'message' => "We'd love to see you back at the gym!",
        ];
    }
}