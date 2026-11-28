<?php

namespace App\Notifications;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Support\EmailConsent;
use App\Models\GymClass;
use App\Support\MemberPortal\MemberPortalUrl;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

class ClassSessionCancelledNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        protected ClassSchedule $schedule,
        protected string $reason
    ) {}

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        // A member who switched off email notifications in the member portal
        // still sees this in the portal, just not by email.
        return EmailConsent::memberTurnedOffOptionalEmails($notifiable)
            ? ['database']
            : ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // The whole gym row, so MemberPortalUrl can build the gym's own address
        // and tell whether its custom domain is live yet.
        $schedule = $this->schedule->fresh(['gymClass:id,name,duration_minutes', 'trainer:id,first_name,last_name', 'gym']) ?? $this->schedule;
        $className = $this->className($schedule);
        $gymName = $schedule->gym?->name ?? 'Your gym';
        // This runs on the queue, where url() gives the node's own address.
        // Members can only sign in on their gym's host, so link there.
        $bookingsUrl = $schedule->gym instanceof Gym
            ? MemberPortalUrl::path($schedule->gym, '/member/bookings')
            : url('/member/bookings');
        $trainer = $schedule->trainer?->full_name ?? 'TBA';
        $startsAt = $schedule->starts_at?->format('l, F j, Y \a\t g:i A') ?? 'Scheduled time';
        $reason = trim($this->reason) !== '' ? trim($this->reason) : 'Cancelled by staff';

        return (new MailMessage)
            ->subject("Class Cancelled: {$className}")
            ->greeting("Hello {$notifiable->first_name}!")
            ->line("We're sorry, but your booked class has been cancelled.")
            ->line("**Class:** {$className}")
            ->line("**When:** {$startsAt}")
            ->line("**Trainer:** {$trainer}")
            ->line("**Reason:** {$reason}")
            ->action('View My Bookings', $bookingsUrl)
            ->salutation("Thanks,\n{$gymName} Team");
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(object $notifiable): array
    {
        $className = $this->className($this->schedule);
        $startsAt = $this->schedule->starts_at?->toIso8601String();
        $reason = trim($this->reason) !== '' ? trim($this->reason) : 'Cancelled by staff';

        return [
            'type' => 'class_session_cancelled',
            'class_schedule_id' => $this->schedule->id,
            'class_name' => $className,
            'starts_at' => $startsAt,
            'reason' => $reason,
            'message' => "{$className} has been cancelled.",
        ];
    }

    /**
     * The class name, even when the class type has been deleted. Deleting a
     * class type cancels its sessions and tells the members, so by the time
     * this runs on the queue the class type is already gone, and the email
     * only said "Class session".
     */
    private function className(ClassSchedule $schedule): string
    {
        $name = $schedule->gymClass?->name;

        if (($name === null || $name === '') && $schedule->gym_class_id !== null) {
            $name = GymClass::withTrashed()
                ->withoutGlobalScope('gym')
                ->whereKey($schedule->gym_class_id)
                ->value('name');
        }

        return is_string($name) && $name !== '' ? $name : 'Class session';
    }
}

