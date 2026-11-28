<?php

namespace App\Console\Commands;

use App\Models\ReportSchedule;
use App\Services\Reports\ScheduledReportSender;
use Illuminate\Console\Command;

class SendScheduledReports extends Command
{
    protected $signature = 'reports:send-scheduled
                            {--schedule= : Send one schedule by id, whether or not it is due}
                            {--dry-run : List what would be sent without emailing anything}';

    protected $description = 'Email any admin report schedules that are due';

    public function handle(ScheduledReportSender $sender): int
    {
        $query = ReportSchedule::query();

        if ($id = $this->option('schedule')) {
            $query->whereKey((int) $id);
        } else {
            $query->due();
        }

        $schedules = $query->orderBy('next_run_at')->get();

        if ($schedules->isEmpty()) {
            $this->info('No report schedules are due.');

            return self::SUCCESS;
        }

        $sent = 0;
        $failed = 0;

        foreach ($schedules as $schedule) {
            $recipients = implode(', ', (array) $schedule->recipients);

            if ($this->option('dry-run')) {
                $this->line(sprintf('[dry-run] %s → %s (due %s)', $schedule->name, $recipients, $schedule->next_run_at?->toIso8601String() ?? 'n/a'));

                continue;
            }

            if ($sender->send($schedule)) {
                $sent++;
                $this->line(sprintf('Sent "%s" to %s. Next run %s.', $schedule->name, $recipients, $schedule->fresh()->next_run_at?->toIso8601String() ?? 'n/a'));
            } else {
                $failed++;
                $this->error(sprintf('Failed "%s": %s', $schedule->name, $schedule->fresh()->last_error ?? 'unknown error'));
            }
        }

        if (! $this->option('dry-run')) {
            $this->info(sprintf('%d sent, %d failed.', $sent, $failed));
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
