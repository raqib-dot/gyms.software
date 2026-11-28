<?php

use App\Services\ClassBookingService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Give back class places still held by deleted members.
     *
     * Deleting a member left their bookings on upcoming classes confirmed,
     * so the class kept a place for someone who could no longer come and
     * nobody on the waitlist moved up. Deletes now cancel those bookings.
     * This cancels the ones left by earlier deletes, through the booking
     * service, so the class count drops and the next person waiting moves
     * up. Classes already started are left alone.
     *
     * Users live on the central database, so this only runs here, and only
     * finds bookings kept on this database. A gym on its own database
     * (multi_db) keeps its bookings there, so it is not covered: staff cancel
     * those places on the class roster. Running it twice changes nothing: a
     * cancelled booking is not picked up again.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('class_bookings') || ! Schema::hasTable('class_schedules') || ! Schema::hasTable('users')) {
                return;
            }

            $bookingIds = DB::table('class_bookings')
                ->join('class_schedules', 'class_schedules.id', '=', 'class_bookings.class_schedule_id')
                ->join('users', 'users.id', '=', 'class_bookings.user_id')
                ->whereNotNull('users.deleted_at')
                ->whereNull('class_bookings.deleted_at')
                ->whereIn('class_bookings.status', ['confirmed', 'waitlisted'])
                ->where('class_schedules.starts_at', '>', now())
                ->orderBy('class_bookings.id')
                ->pluck('class_bookings.id');

            $released = 0;

            foreach ($bookingIds as $bookingId) {
                try {
                    app(ClassBookingService::class)->cancel((int) $bookingId, 'Member was deleted');
                    $released++;
                } catch (\Throwable $e) {
                    Log::warning('Could not give back a class place held by a deleted member during migrate.', [
                        'booking_id' => (int) $bookingId,
                        'error' => $e->getMessage(),
                    ]);
                }
            }

            if ($released > 0) {
                Log::info('Gave back class places held by deleted members.', ['bookings' => $released]);
            }
        } catch (\Throwable $e) {
            Log::error('Could not give back class places held by deleted members during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: those members were deleted and cannot come.
     */
    public function down(): void
    {
    }
};
