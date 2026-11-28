<?php

namespace App\Notifications;

use App\Models\ClassBooking;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Notification;

class ClassAttendanceNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly ClassBooking $booking,
        public readonly string $status
    ) {
    }

    public function via(object $notifiable): array
    {
        return ['database'];
    }

    public function toDatabase(object $notifiable): array
    {
        $booking = $this->booking->loadMissing(['user', 'classSchedule.gymClass']);
        $schedule = $booking->classSchedule;

        $memberName = $booking->user?->full_name ?? $booking->user?->name ?? 'Member';
        $className = $schedule?->gymClass?->name ?? 'Class';
        $start = $schedule?->starts_at?->format('D j M, H:i');

        $verb = match ($this->status) {
            'attended' => 'attended',
            'no_show' => 'no-show',
            default => $this->status,
        };

        $message = $start
            ? sprintf('%s: %s marked as %s.', $className . ' (' . $start . ')', $memberName, $verb)
            : sprintf('%s: %s marked as %s.', $className, $memberName, $verb);

        $severity = $this->status === 'no_show' ? 'warning' : 'info';

        return [
            'title' => 'Class attendance update',
            'message' => $message,
            'action_url' => $schedule ? route('classes.show-schedule', $schedule->id) : null,
            'severity' => $severity,
            'gym_id' => $booking->gym_id,
            'entity' => [
                'type' => 'class_booking',
                'id' => $booking->id,
            ],
        ];
    }
}
