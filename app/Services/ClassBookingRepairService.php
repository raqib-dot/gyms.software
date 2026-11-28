<?php

namespace App\Services;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * One-off repairs for class booking rows that older code left wrong.
 *
 * Both repairs read only the booking rows and write only what disagrees with
 * them, so running them twice changes nothing the second time. They use the
 * query builder on the default connection so the same code works in a
 * migration (including a tenant database) and in the artisan command.
 */
class ClassBookingRepairService
{
    /**
     * Clear the late flag on cancellations that were made in good time.
     *
     * Under Carbon 3 the old check measured from the class start back to now,
     * which is negative for every future class, so every cancellation was
     * marked late. A late cancellation keeps using the member's class credit,
     * so members who cancelled days ahead lost the credit anyway.
     *
     * A cancellation is late when it was made less than the class type's
     * cancellation_hours before the start, the same rule ClassBooking::cancel()
     * uses now. Only rows flagged late are looked at, and only ever cleared:
     * nothing here can make a member lose a credit.
     *
     * @return array<int, int> ids of the bookings that were changed
     */
    public function repairLateCancellations(bool $dryRun = false): array
    {
        if (! $this->tablesExist(['class_bookings', 'class_schedules', 'gym_classes'])) {
            return [];
        }

        $changed = [];
        $timezones = $this->gymTimezones();

        DB::table('class_bookings')
            ->join('class_schedules', 'class_schedules.id', '=', 'class_bookings.class_schedule_id')
            ->leftJoin('gym_classes', 'gym_classes.id', '=', 'class_schedules.gym_class_id')
            ->where('class_bookings.status', 'cancelled')
            ->where('class_bookings.late_cancellation', true)
            ->whereNotNull('class_bookings.cancelled_at')
            ->whereNotNull('class_schedules.starts_at')
            ->select([
                'class_bookings.id',
                'class_schedules.gym_id',
                'class_schedules.starts_at',
                'gym_classes.cancellation_hours',
            ])
            // cancelled_at is a TIMESTAMP column (stored in UTC) while
            // starts_at is a DATETIME holding the gym's wall-clock time.
            // Compare both as moments in time, or a gym ahead of UTC gets its
            // cancellations judged an hour or more out.
            ->selectRaw('UNIX_TIMESTAMP(class_bookings.cancelled_at) AS cancelled_epoch')
            ->orderBy('class_bookings.id')
            ->chunk(500, function ($rows) use (&$changed, $timezones) {
                foreach ($rows as $row) {
                    $timezone = $timezones[(int) $row->gym_id] ?? 'UTC';
                    $startsAt = Carbon::parse($row->starts_at, $timezone);
                    $hours = (int) ($row->cancellation_hours ?? 0);

                    // In good time when the member cancelled at or before
                    // (start - cancellation_hours).
                    if ((int) $row->cancelled_epoch <= $startsAt->copy()->subHours($hours)->getTimestamp()) {
                        $changed[] = (int) $row->id;
                    }
                }
            });

        if (! $dryRun) {
            foreach (array_chunk($changed, 500) as $ids) {
                DB::table('class_bookings')->whereIn('id', $ids)->update(['late_cancellation' => false]);
            }
        }

        if ($changed !== []) {
            Log::info('ClassBookingRepair: cleared the late flag on cancellations made in good time', [
                'dry_run' => $dryRun,
                'count' => count($changed),
                'booking_ids' => $changed,
            ]);
        }

        return $changed;
    }

    /**
     * Clear the late flag on bookings that were cancelled while still on the
     * waitlist.
     *
     * ClassBooking::cancel() marked any cancellation inside the gym's window
     * late, including a member leaving the waitlist. A late cancellation uses
     * a class credit, so those members lost a credit for a place they never
     * had, and their bookings page called it a late cancel.
     *
     * Such a row still carries its waitlist number (cancel() leaves it) and
     * was never confirmed (confirm() sets confirmed_at and clears the
     * number), so both must hold. Only ever clears the flag.
     *
     * @return array<int, int> ids of the bookings that were changed
     */
    public function repairWaitlistLateCancellations(bool $dryRun = false): array
    {
        if (! $this->tablesExist(['class_bookings'])) {
            return [];
        }

        $changed = DB::table('class_bookings')
            ->where('status', 'cancelled')
            ->where('late_cancellation', true)
            ->whereNull('confirmed_at')
            ->whereNotNull('waitlist_position')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if (! $dryRun) {
            foreach (array_chunk($changed, 500) as $ids) {
                DB::table('class_bookings')->whereIn('id', $ids)->update(['late_cancellation' => false]);
            }
        }

        if ($changed !== []) {
            Log::info('ClassBookingRepair: cleared the late flag on bookings cancelled from the waitlist', [
                'dry_run' => $dryRun,
                'count' => count($changed),
                'booking_ids' => $changed,
            ]);
        }

        return $changed;
    }

    /**
     * Set booked_count and waitlist_count on upcoming sessions from the
     * booking rows, and number each waitlist 1, 2, 3 again.
     *
     * The old waitlist job confirmed people without moving either counter,
     * and a cancelled no-show never gave its place back. Booking and
     * promotion trust booked_count, so those sessions either sold places that
     * were not there or sent people to the waitlist while places were free.
     *
     * A place is held by a confirmed, attended or no-show booking: those are
     * the rows booked_count follows everywhere else (a no-show keeps its
     * place until it is cancelled). Only sessions still to come are touched;
     * past ones cannot take bookings any more and their figures feed reports.
     *
     * @return array<int, array{id: int, booked_from: int, booked_to: int, waitlist_from: int, waitlist_to: int}>
     */
    public function recountUpcomingSessions(bool $dryRun = false): array
    {
        if (! $this->tablesExist(['class_bookings', 'class_schedules'])) {
            return [];
        }

        $bookingsSoftDelete = Schema::hasColumn('class_bookings', 'deleted_at');
        $schedulesSoftDelete = Schema::hasColumn('class_schedules', 'deleted_at');

        $changed = [];
        $renumbered = [];

        $sessions = DB::table('class_schedules')
            ->where('status', 'scheduled')
            ->where('starts_at', '>', now())
            ->when($schedulesSoftDelete, fn ($query) => $query->whereNull('deleted_at'))
            ->select(['id', 'booked_count', 'waitlist_count'])
            ->orderBy('id');

        $sessions->chunk(500, function ($rows) use ($dryRun, $bookingsSoftDelete, &$changed, &$renumbered) {
            $ids = $rows->pluck('id')->all();

            $counts = DB::table('class_bookings')
                ->whereIn('class_schedule_id', $ids)
                ->when($bookingsSoftDelete, fn ($query) => $query->whereNull('deleted_at'))
                ->groupBy('class_schedule_id')
                ->selectRaw("class_schedule_id,
                    SUM(CASE WHEN status IN ('confirmed', 'attended', 'no_show') THEN 1 ELSE 0 END) AS holding,
                    SUM(CASE WHEN status = 'waitlisted' THEN 1 ELSE 0 END) AS waiting")
                ->get()
                ->keyBy('class_schedule_id');

            foreach ($rows as $row) {
                $booked = (int) ($counts[$row->id]->holding ?? 0);
                $waiting = (int) ($counts[$row->id]->waiting ?? 0);

                if ($booked !== (int) $row->booked_count || $waiting !== (int) $row->waitlist_count) {
                    $changed[] = [
                        'id' => (int) $row->id,
                        'booked_from' => (int) $row->booked_count,
                        'booked_to' => $booked,
                        'waitlist_from' => (int) $row->waitlist_count,
                        'waitlist_to' => $waiting,
                    ];

                    if (! $dryRun) {
                        DB::table('class_schedules')->where('id', $row->id)->update([
                            'booked_count' => $booked,
                            'waitlist_count' => $waiting,
                        ]);
                    }
                }

                if ($waiting > 0 && $this->renumberWaitlist((int) $row->id, $bookingsSoftDelete, $dryRun)) {
                    $renumbered[] = (int) $row->id;
                }
            }
        });

        if ($changed !== [] || $renumbered !== []) {
            Log::info('ClassBookingRepair: recounted places on upcoming sessions', [
                'dry_run' => $dryRun,
                'count' => count($changed),
                'sessions' => $changed,
                'waitlists_renumbered' => $renumbered,
            ]);
        }

        return $changed;
    }

    /**
     * Number the people waiting for one session 1, 2, 3 in their current
     * order. Returns whether any number was wrong.
     */
    private function renumberWaitlist(int $scheduleId, bool $bookingsSoftDelete, bool $dryRun): bool
    {
        $waiting = DB::table('class_bookings')
            ->where('class_schedule_id', $scheduleId)
            ->where('status', 'waitlisted')
            ->when($bookingsSoftDelete, fn ($query) => $query->whereNull('deleted_at'))
            ->orderByRaw('waitlist_position IS NULL')
            ->orderBy('waitlist_position')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get(['id', 'waitlist_position']);

        $wrong = false;
        $position = 1;

        foreach ($waiting as $booking) {
            if ((int) $booking->waitlist_position !== $position) {
                $wrong = true;

                if (! $dryRun) {
                    DB::table('class_bookings')->where('id', $booking->id)->update(['waitlist_position' => $position]);
                }
            }

            $position++;
        }

        return $wrong;
    }

    /**
     * Each gym's timezone by id, where this database holds the gyms table.
     * A gym's own database may not; its sessions are then read as UTC.
     *
     * @return array<int, string>
     */
    private function gymTimezones(): array
    {
        if (! Schema::hasTable('gyms') || ! Schema::hasColumn('gyms', 'timezone')) {
            return [];
        }

        $timezones = [];

        foreach (DB::table('gyms')->get(['id', 'timezone']) as $gym) {
            $candidate = trim((string) ($gym->timezone ?? ''));

            try {
                new \DateTimeZone($candidate);
                $timezones[(int) $gym->id] = $candidate;
            } catch (\Throwable) {
                // Blank or unknown: leave it to the UTC default.
            }
        }

        return $timezones;
    }

    /**
     * @param  array<int, string>  $tables
     */
    private function tablesExist(array $tables): bool
    {
        foreach ($tables as $table) {
            if (! Schema::hasTable($table)) {
                return false;
            }
        }

        return true;
    }
}
