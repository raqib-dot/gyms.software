<?php

namespace App\Listeners;

use App\Events\ClassAttendanceRecorded;
use App\Notifications\ClassAttendanceNotification;
use Illuminate\Support\Facades\Schema;

class SendTrainerClassAttendanceNotification
{
    public function handle(ClassAttendanceRecorded $event): void
    {
        if (!Schema::hasTable('notifications')) {
            return;
        }

        $booking = $event->booking->loadMissing(['user', 'classSchedule.gymClass', 'classSchedule.trainer', 'classSchedule.substituteTrainer']);
        $schedule = $booking->classSchedule;

        if (!$schedule) {
            return;
        }

        // Use substitute trainer if configured.
        $trainer = $schedule->getActiveTrainer();
        if (!$trainer) {
            return;
        }

        // The coach just marked it themselves; telling them again is noise.
        if ($event->recordedBy !== null && (int) $trainer->id === (int) $event->recordedBy) {
            return;
        }

        $trainer->notify(new ClassAttendanceNotification($booking, $event->status));
    }
}
