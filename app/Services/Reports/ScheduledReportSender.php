<?php

namespace App\Services\Reports;

use App\Mail\ScheduledReportMail;
use App\Models\ReportSchedule;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Builds a scheduled report and emails it to its recipients.
 *
 * Used by the reports:send-scheduled command and by "Send now" in the UI, so
 * both paths produce byte-identical output.
 */
class ScheduledReportSender
{
    public function __construct(private readonly GymReportBuilder $builder)
    {
    }

    /**
     * Send one schedule. Returns true when every recipient was handed to the
     * mailer. Failures are recorded on the schedule rather than thrown, so one
     * broken schedule cannot stop the rest of the run.
     *
     * `$advance` is false for "Send now" — a manual send should not move the
     * next scheduled delivery.
     */
    public function send(ReportSchedule $schedule, bool $advance = true): bool
    {
        $recipients = array_values(array_filter((array) $schedule->recipients));

        if ($recipients === []) {
            $this->recordFailure($schedule, 'The schedule has no recipients.', $advance);

            return false;
        }

        try {
            $filters = $this->builder->normaliseFilters((array) $schedule->filters);
            $payload = $this->builder->build($filters, exportAll: true);
            $csv = $this->builder->toCsv($payload);

            Mail::to($recipients)->send(new ScheduledReportMail(
                scheduleName: (string) $schedule->name,
                cadence: $schedule->cadenceLabel(),
                filterSummary: $this->builder->describeFilters($filters),
                periodFrom: (string) $filters['from'],
                periodTo: (string) $filters['to'],
                kpis: $payload['kpis'],
                rowCount: (int) $payload['table']['total'],
                reportUrl: route('admin.reports.gyms'),
                csv: $csv,
                csvFilename: sprintf('gym-reports-%s-to-%s.csv', $filters['from'], $filters['to']),
            ));

            $schedule->forceFill([
                'last_run_at' => now(),
                'last_status' => 'sent',
                'last_error' => null,
                'next_run_at' => $advance ? $schedule->computeNextRunAt(now()) : $schedule->next_run_at,
            ])->save();

            return true;
        } catch (\Throwable $exception) {
            Log::error('Scheduled report send failed.', [
                'schedule_id' => $schedule->id,
                'message' => $exception->getMessage(),
            ]);

            $this->recordFailure($schedule, $exception->getMessage(), $advance);

            return false;
        }
    }

    /**
     * A failed run still advances next_run_at so a broken schedule retries on
     * its normal cadence instead of firing on every pass of the command.
     */
    private function recordFailure(ReportSchedule $schedule, string $error, bool $advance): void
    {
        $schedule->forceFill([
            'last_run_at' => now(),
            'last_status' => 'failed',
            'last_error' => mb_substr($error, 0, 2000),
            'next_run_at' => $advance ? $schedule->computeNextRunAt(now()) : $schedule->next_run_at,
        ])->save();
    }
}
