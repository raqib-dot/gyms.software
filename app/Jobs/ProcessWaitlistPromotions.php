<?php

namespace App\Jobs;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Notifications\WaitlistPromotedNotification;
use App\Services\ClassBookingService;
use App\Services\TenantContext;
use Carbon\CarbonImmutable;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Process waitlist promotions when class spots open up
 * 
 * Per spec: When a booking is cancelled, automatically promote 
 * the next person on the waitlist and notify them.
 */
class ProcessWaitlistPromotions implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    /**
     * The furthest any timezone is from UTC (UTC+14, Kiribati).
     */
    private const MAX_UTC_OFFSET_HOURS = 14;

    /**
     * Execute the job.
     */
    public function handle(): void
    {
        $promotedCount = 0;

        // Session times are the gym's wall-clock time, but this job runs in
        // the server's zone (UTC). Compared as they were, a session at a gym
        // ahead of UTC still looked "to come" for hours after it started, and
        // members were promoted into (and told about) a class already under
        // way. The query is widened by the largest UTC offset either way;
        // each session is then judged in its own gym's zone below.
        $previousTimezone = date_default_timezone_get();
        $timezones = [];
        $appliedTimezone = null;

        // Worked out once, in UTC, before any gym's zone is applied, so the
        // window cannot move with whichever gym was handled last.
        $nowUtc = CarbonImmutable::now('UTC');
        $from = $nowUtc->subHours(self::MAX_UTC_OFFSET_HOURS);
        $until = $nowUtc->addDays(7)->addHours(self::MAX_UTC_OFFSET_HOURS); // Only upcoming week

        try {
            ClassSchedule::query()
                ->where('starts_at', '>', $from)
                ->where('starts_at', '<', $until)
                ->where('status', 'scheduled')
                // Only sessions someone is waiting for. Every session in the
                // window used to switch the zone (config, PHP and a SET
                // time_zone on each connection) even with nobody to promote.
                ->whereExists(function ($query) {
                    $query->selectRaw('1')
                        ->from('class_bookings')
                        ->whereColumn('class_bookings.class_schedule_id', 'class_schedules.id')
                        ->where('class_bookings.status', 'waitlisted')
                        ->whereNull('class_bookings.deleted_at');
                })
                ->chunkById(50, function ($schedules) use (&$promotedCount, &$timezones, &$appliedTimezone) {
                    // Grouped by gym so the zone changes once per gym, not
                    // once per session.
                    foreach ($schedules->sortBy('gym_id') as $schedule) {
                        $gymId = (int) $schedule->gym_id;
                        $timezones[$gymId] ??= (string) Gym::query()->withoutGlobalScopes()->whereKey($gymId)->value('timezone');

                        // Moves PHP and the database session together, so the
                        // confirmed_at a promotion writes stays right too.
                        if ($appliedTimezone !== $timezones[$gymId]) {
                            TenantContext::applyGymTimezone($timezones[$gymId]);
                            $appliedTimezone = $timezones[$gymId];
                        }

                        $promotedCount += $this->processScheduleWaitlist($schedule);
                    }
                });
        } finally {
            TenantContext::applyGymTimezone($previousTimezone);
        }

        if ($promotedCount > 0) {
            Log::info('ProcessWaitlistPromotions: Completed', [
                'promoted_count' => $promotedCount,
            ]);
        }
    }

    /**
     * Process waitlist for a single schedule.
     *
     * A catch-all: editing a session's capacity and every new booking now
     * promote the people waiting first, but a place can still open with
     * nobody promoted there and then (the class type's capacity goes up, or
     * a member who could not take a place earlier renews). The promotion goes
     * through the booking service, the same as a cancellation does. This job
     * used to flip rows to
     * confirmed by hand, which left booked_count and waitlist_count where they
     * were: the class then sold the same places again to the next people to
     * book, and the waitlist looked full while it was not. It also skipped the
     * membership and class credit checks.
     */
    protected function processScheduleWaitlist(ClassSchedule $schedule): int
    {
        $hasWaiting = ClassBooking::where('class_schedule_id', $schedule->id)
            ->where('status', 'waitlisted')
            ->exists();

        if (! $hasWaiting) {
            return 0;
        }

        $bookings = app(ClassBookingService::class);

        /** @var array<int, ClassBooking> $promoted */
        $promoted = DB::transaction(function () use ($schedule, $bookings) {
            // Lock the session the way a booking does, so a member booking
            // at the same moment cannot take the place being handed out.
            $locked = ClassSchedule::query()
                ->with('gymClass')
                ->lockForUpdate()
                ->find($schedule->id);

            if (! $locked || ! $locked->isScheduled() || $locked->hasStarted()) {
                return [];
            }

            $promoted = [];

            // promoteFromWaitlist() stops when the class is full or nobody
            // waiting can still take a place.
            while ($booking = $bookings->promoteFromWaitlist($locked)) {
                $promoted[] = $booking;

                Log::info('ProcessWaitlistPromotions: Member promoted from waitlist', [
                    'booking_id' => $booking->id,
                    'user_id' => $booking->user_id,
                    'schedule_id' => $locked->id,
                    'class_name' => $locked->gymClass?->name,
                ]);
            }

            return $promoted;
        });

        // Told only once the places are saved. Sent from inside the
        // transaction, a rollback would leave a member told about a place
        // they do not have.
        foreach ($promoted as $booking) {
            $this->notifyPromotedMember($booking);
        }

        return count($promoted);
    }

    /**
     * Tell the member they now have a place. The booking is confirmed and
     * uses a class credit without them doing anything, so until now they
     * did not know to come: they lost the credit and could be marked a
     * no-show, while the place sat empty.
     */
    protected function notifyPromotedMember(ClassBooking $booking): void
    {
        try {
            $member = $booking->user;

            if (!$member) {
                return;
            }

            $member->notify(new WaitlistPromotedNotification($booking));
        } catch (\Throwable $e) {
            // The place is already theirs; a mail problem must not stop the
            // rest of the waitlist being handled.
            Log::error('ProcessWaitlistPromotions: Failed to notify member', [
                'booking_id' => $booking->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * The job failed to process.
     */
    public function failed(\Throwable $exception): void
    {
        Log::error('ProcessWaitlistPromotions: Job failed', [
            'error' => $exception->getMessage(),
        ]);
    }
}