<?php

namespace App\Notifications;

use App\Contracts\ForcesPlatformMailSender;
use App\Models\Gym;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class GymWelcomeNotification extends Notification implements ForcesPlatformMailSender, ShouldQueue
{
    use Queueable;

    public function __construct(
        protected Gym $gym,
        protected ?string $signupFormUrl = null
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
        $billingUrl = route('settings.billing');

        $message = (new MailMessage)
            ->subject('Welcome to '.config('app.name', 'Gyms Software').' — activate your 1-month trial')
            ->greeting('Welcome, '.($notifiable->first_name ?? $notifiable->name).'!')
            ->line('Your gym account for **'.$this->gym->name.'** has been created successfully.')
            ->line('Your trial has not started yet. To enable your 1-month trial features, go to Billing and select **Trial Plan**.')
            ->action('Go to Billing and Start Trial', $billingUrl);

        $message->line('### What\'s Next?')
            ->line('To complete your gym setup, please fill out the signup form to provide all the required details for your gym profile.');

        if ($this->signupFormUrl) {
            $message->action('Complete Gym Setup', $this->signupFormUrl);
        }

        $message->line('### Getting Started')
            ->line('Here are some quick tips to get started:')
            ->line('• **Add your gym details** - Logo, address, contact information')
            ->line('• **Create membership plans** - Set up your pricing tiers')
            ->line('• **Invite your team** - Add staff members to help manage your gym')
            ->line('• **Set up kiosks** - Configure check-in kiosks for your members')
            ->line('')
            ->line('If you have any questions, our support team is here to help.');

        return $message;
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        return [
            'gym_id' => $this->gym->id,
            'gym_name' => $this->gym->name,
            'type' => 'gym_welcome',
        ];
    }
}
