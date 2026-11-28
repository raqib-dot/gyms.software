<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymReportSchedule;
use App\Services\Reports\GymScheduledReportSender;
use App\Services\TenantContext;
use Illuminate\Console\Command;

class SendGymScheduledReports extends Command
{
    protected $signature = 'reports:send-gym-scheduled';

    protected $description = 'Email gym report schedules that have come due';

    public function handle(GymScheduledReportSender $sender): int
    {
        // Only gyms this node hosts. A gym moved to a dedicated node leaves a
        // stale copy of its schedules here, which sent every report twice,
        // the second one built from data frozen at the move.
        $hostedGymIds = Gym::query()->hostedOnThisNode()->pluck('id')->all();

        $due = GymReportSchedule::query()
            ->withoutGymScope()
            ->whereIn('gym_id', $hostedGymIds)
            ->due()
            ->orderBy('next_run_at')
            ->get();

        if ($due->isEmpty()) {
            $this->info('No gym report schedules are due.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;
        $baseTimezone = (string) config('app.timezone', 'UTC');

        foreach ($due as $schedule) {
            if ($sender->send($schedule)) {
                $sent++;
            } else {
                $failed++;
            }
        }

        // The sender switches the process clock to each gym; put it back.
        TenantContext::applyGymTimezone($baseTimezone);

        $this->info("Sent {$sent} schedule(s), {$failed} failed.");

        return $failed === 0 ? self::SUCCESS : self::FAILURE;
    }
}
