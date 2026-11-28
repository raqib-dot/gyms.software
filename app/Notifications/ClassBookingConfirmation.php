<?php

namespace App\Notifications;

use App\Models\ClassBooking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ClassBookingConfirmation extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected ClassBooking $booking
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
        $schedule = $this->booking->classSchedule;
        $class = $schedule->gymClass;
        $gymName = $this->booking->gym->name ?? 'Our Gym';
        
        $startTime = $schedule->start_time->format('l, F j, Y \a\t g:i A');
        $trainer = $schedule->trainer?->full_name ?? 'TBA';

        return (new MailMessage)
            ->subject("Class Booking Confirmed: {$class->name}")
            ->greeting("Hello {$notifiable->first_name}!")
            ->line("Your class booking has been confirmed.")
            ->line("**Class Details:**")
            ->line("- Class: {$class->name}")
            ->line("- Date & Time: {$startTime}")
            ->line("- Duration: {$class->duration_minutes} minutes")
            ->line("- Instructor: {$trainer}")
            ->line("- Location: {$schedule->location}")
            ->line("**Important:**")
            ->line("- Please arrive 5-10 minutes before the class starts")
            ->line("- Bring water and a towel")
            ->line("- Wear appropriate workout attire")
            ->action('View My Bookings', url('/classes/my-bookings'))
            ->line("If you need to cancel, please do so at least 2 hours before the class.")
            ->salutation("See you there!\n{$gymName} Team");
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        $schedule = $this->booking->classSchedule;
        $class = $schedule->gymClass;

        return [
            'type' => 'class_booking',
            'booking_id' => $this->booking->id,
            'class_name' => $class->name,
            'start_time' => $schedule->start_time->toIso8601String(),
            'message' => "Booking confirmed for {$class->name}",
        ];
    }
}