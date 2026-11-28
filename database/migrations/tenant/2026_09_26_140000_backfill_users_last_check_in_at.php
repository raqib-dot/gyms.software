<?php

use App\Services\CheckInRepairService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Fill in users.last_check_in_at from the sign-ins already recorded, so
     * Reach's visit segments and the dormant members report are right for
     * members who signed in before sign-ins set it. See
     * CheckInRepairService::backfillLastCheckIn: it only moves a date
     * forward, logs every change, and running it again changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way. This
        // migration is still recorded as run, so it will not try again by
        // itself: the log line says how to run it by hand once fixed.
        try {
            app(CheckInRepairService::class)->backfillLastCheckIn();
        } catch (\Throwable $e) {
            Log::error('users.last_check_in_at backfill failed during migrate. It will not retry on the next migrate; fix the cause, then run php artisan check-ins:repair on this database.', [
                'connection' => DB::getDefaultConnection(),
                'database' => DB::connection()->getDatabaseName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were missing, not different.
     */
    public function down(): void
    {
    }
};
