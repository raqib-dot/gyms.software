<?php

use App\Services\CheckInRepairService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

return new class extends Migration
{
    /**
     * Reopen the old visits a member's sign-out closed as made-up
     * twelve-hour visits, which the visit-length figures then counted as
     * real. See CheckInRepairService::reopenVisitsClosedBySignOutSweep: it
     * only touches rows carrying that exact mark, logs every one, and
     * running it again changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way. This
        // migration is still recorded as run, so it will not try again by
        // itself: the log line says how to run it by hand once fixed.
        try {
            app(CheckInRepairService::class)->reopenVisitsClosedBySignOutSweep();
        } catch (\Throwable $e) {
            Log::error('Reopening visits closed by the sign-out sweep failed during migrate. It will not retry on the next migrate; fix the cause, then run php artisan check-ins:repair on this database.', [
                'connection' => DB::getDefaultConnection(),
                'database' => DB::connection()->getDatabaseName(),
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the closing times were made up.
     */
    public function down(): void
    {
    }
};
