<?php

use App\Services\Reports\GymReportScheduleAccess;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Removing or demoting a staff member left their scheduled report emails
     * running. Pause the schedules whose creator can no longer see reports,
     * and take removed staff off the rest, before their accounts can be
     * purged and their addresses look like outside ones. Running it again
     * changes nothing.
     */
    public function up(): void
    {
        if (! Schema::hasTable('gym_report_schedules') || ! Schema::hasTable('users')) {
            return;
        }

        // A repair that fails must not stop the deploy. The send-time check
        // in GymScheduledReportSender still stops these reports.
        try {
            $changed = app(GymReportScheduleAccess::class)->repairAll();

            if ($changed > 0) {
                Log::info('Paused or trimmed report schedules of staff who lost reports.', [
                    'schedules' => $changed,
                ]);
            }
        } catch (\Throwable $e) {
            Log::error('Report schedule access repair failed during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function down(): void
    {
        // Nothing to undo: those reports should not have been going out.
    }
};
