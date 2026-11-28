<?php

use App\Services\ClassBookingRepairService;
use Illuminate\Database\Migrations\Migration;

return new class extends Migration
{
    /**
     * Put right the class booking rows older code left wrong, once, on
     * every node as it deploys.
     *
     * - Cancellations made in good time lose the late flag that Carbon 3
     *   put on every cancellation, so the member gets the class credit back.
     * - Upcoming sessions get booked_count and waitlist_count recounted from
     *   the bookings. The old waitlist job and cancelled no-shows left them
     *   out, so classes sold places that were not there or turned people
     *   away while places were free.
     *
     * Both steps only write what disagrees with the booking rows, and log
     * every row they change. Running them again does nothing. The command
     * classes:repair-bookings runs the same code by hand.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way: the rows
        // stay as wrong as they were, and classes:repair-bookings can be run
        // by hand once the cause is fixed.
        try {
            $repair = app(ClassBookingRepairService::class);

            $repair->repairLateCancellations();
            $repair->recountUpcomingSessions();
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Class booking repair failed during migrate; run classes:repair-bookings by hand.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
