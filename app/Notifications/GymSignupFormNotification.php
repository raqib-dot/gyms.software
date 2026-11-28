<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GymSignupFormNotification extends Notification implements ForcesPlatformMailSender, ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Gym $gym,
        protected string $signupFormUrl
    ) {}

    /**
     * Get the notification's delivery channels.
     */
    public function via(object $notifiable): array
    {
        return ['mail'];
    }

    /**
     * Get the mail representation of the notification.
     */
    public function toMail(object $notifiable): MailMessage
    {
        $message = (new MailMessage)
            ->subject('Action required: complete your '.$this->gym->name.' setup')
            ->greeting('Hello '.($notifiable->first_name ?? $notifiable->name).',')
            ->line('To finalise onboarding for **'.$this->gym->name.'**, please complete the setup form.')
            ->line('This ensures your gym profile, plans, and key operational defaults are configured correctly.');

        if ($this->gym->trial_ends_at) {
            $message->line('**Trial ends:** '.$this->gym->trial_ends_at->format('F j, Y'));
        }

        return $message
            ->action('Complete Gym Setup', $this->signupFormUrl)
            ->line('If you have already completed the form, no further action is needed.');
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'gym_id' => $this->gym->id,
            'gym_name' => $this->gym->name,
            'type' => 'signup_form',
        ];
    }
}
