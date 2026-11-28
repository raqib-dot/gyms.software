<?php

namespace App\Notifications;

use App\Models\ClassBooking;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ClassReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected ClassBooking $booking,
        protected int $hoursBefore = 24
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

        $startTime = $schedule->starts_at->format('l, F j, Y \a\t g:i A');
        $trainer = $schedule->getActiveTrainer()?->full_name ?? 'TBA';
        $hoursUntil = now()->diffInHours($schedule->starts_at, false);

        $subject = "Class Reminder: {$class->name} in {$hoursUntil} hours";

        return (new MailMessage)
            ->subject($subject)
            ->greeting("Hello {$notifiable->first_name}!")
            ->line("This is a friendly reminder about your upcoming class booking.")
            ->line("**Class Details:**")
            ->line("- Class: {$class->name}")
            ->line("- Date & Time: {$startTime}")
            ->line("- Duration: {$class->duration_minutes} minutes")
            ->line("- Instructor: {$trainer}")
            ->line("- Location: {$schedule->location}")
            ->line("- Booking Reference: {$this->booking->booking_reference}")
            ->line("**Important Reminders:**")
            ->line("- Please arrive 5-10 minutes before the class starts")
            ->line("- Bring water and a towel")
            ->line("- Wear appropriate workout attire")
            ->when($class->equipment_needed, function ($mail) use ($class) {
                return $mail->line("- Equipment needed: {$class->equipment_needed}");
            })
            ->when($schedule->notes, function ($mail) use ($schedule) {
                return $mail->line("- Additional notes: {$schedule->notes}");
            })
            ->action('View Class Details', url("/classes/booking/{$this->booking->uuid}"))
            ->line("If you need to cancel, please do so at least {$class->cancellation_hours} hours before the class.")
            ->line("We look forward to seeing you there!")
            ->salutation("Best regards,\n{$gymName} Team");
    }

    /**
     * Get the array representation of the notification.
     */
    public function toArray(object $notifiable): array
    {
        $schedule = $this->booking->classSchedule;
        $class = $schedule->gymClass;

        return [
            'type' => 'class_reminder',
            'booking_id' => $this->booking->id,
            'class_schedule_id' => $schedule->id,
            'class_name' => $class->name,
            'starts_at' => $schedule->starts_at->toIso8601String(),
            'location' => $schedule->location,
            'trainer_name' => $schedule->getActiveTrainer()?->full_name ?? 'TBA',
            'hours_before' => $this->hoursBefore,
            'booking_reference' => $this->booking->booking_reference,
            'message' => "Reminder: {$class->name} starts {$schedule->starts_at->format('l, F j \a\t g:i A')}",
        ];
    }
}