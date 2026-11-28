<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Move report send times the old scheduler saved shifted by the gym's
     * UTC offset back to the right time, so no gym gets an early or duplicate
     * report after this deploy. See RepairGymReportScheduleTimes, which is
     * safe to run more than once and logs every row it changes.
     */
    public function up(): void
    {
        if (! Schema::hasTable('gym_report_schedules')) {
            return;
        }

        // A repair that fails must not stop the deploy half way: the send
        // times stay as they were, and the command can be run by hand.
        try {
            Artisan::call('reports:repair-schedule-times');
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Report schedule repair failed during migrate; run reports:repair-schedule-times by hand.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: the old times were wrong.
    }
};
