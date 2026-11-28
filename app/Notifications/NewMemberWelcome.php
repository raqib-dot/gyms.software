<?php

namespace App\Notifications;

use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class NewMemberWelcome extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Gym $gym,
        protected ?string $pinCode = null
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
        $mail = (new MailMessage)
            ->subject("Welcome to {$this->gym->name}!")
            ->greeting("Welcome {$notifiable->first_name}!")
            ->line("We're thrilled to have you as a member of {$this->gym->name}!")
            ->line("Your account has been created successfully. Here are your details:")
            ->line("**Member Number:** {$notifiable->member_number}");

        if ($this->pinCode) {
            $mail->line("**Your PIN Code:** {$this->pinCode}")
                 ->line("Use this PIN at our self-service kiosks to check in.");
        }

        $mail->line("**What's Next?**")
             ->line("- Download our app to book classes and track your workouts")
             ->line("- Visit our facilities and take a tour")
             ->line("- Check out our class schedule and book your first session")
             ->action('View Class Schedule', url('/classes/schedule'))
             ->line("If you have any questions, our staff is always happy to help.")
             ->salutation("Welcome aboard!\n{$this->gym->name} Team");

        return $mail;
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'welcome',
            'gym_id' => $this->gym->id,
            'gym_name' => $this->gym->name,
            'message' => "Welcome to {$this->gym->name}!",
        ];
    }
}