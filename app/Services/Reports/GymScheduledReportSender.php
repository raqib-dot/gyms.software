<?php

namespace App\Services\Reports;

use App\Mail\GymScheduledReportMail;
use App\Models\Gym;
use App\Models\GymReportSchedule;
use App\Services\ReportsOverviewPayload;
use App\Services\TenantContext;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

/**
 * Builds a gym's scheduled report and emails it to its recipients.
 *
 * Used by the reports:send-gym-scheduled command. Failures are recorded on
 * the schedule rather than thrown, so one broken schedule cannot stop the
 * rest of the run.
 */
class GymScheduledReportSender
{
    public const NO_REPORTS_ON_PLAN = 'Not sent because the gym\'s plan does not include reports.';

    public function __construct(
        private readonly GymReportCsv $csv,
        private readonly ReportsOverviewPayload $payload,
        private readonly GymReportScheduleAccess $access,
    ) {
    }

    /**
     * `$advance` is false for a manual send — it should not move the next
     * scheduled delivery.
     */
    public function send(GymReportSchedule $schedule, bool $advance = true): bool
    {
        // The report lists the gym's takings and members' emails. A manager
        // who set one up and was then removed or demoted kept getting it
        // every day, so it only goes out while its creator can still open
        // reports, and never to staff the gym has removed.
        $listed = array_values(array_filter((array) $schedule->recipients));

        try {
            $creatorLostAccess = $this->access->creatorLostAccess($schedule);
            $recipients = $creatorLostAccess ? [] : $this->access->allowedRecipients($schedule);
        } catch (\Throwable $exception) {
            // Who may get it is unknown, so nothing goes out this time.
            Log::error('Gym scheduled report recipient check failed.', [
                'schedule_id' => $schedule->id,
                'gym_id' => $schedule->gym_id,
                'message' => $exception->getMessage(),
            ]);

            $this->recordFailure($schedule, $exception->getMessage(), $advance);

            return false;
        }

        if ($creatorLostAccess) {
            $this->pause($schedule, GymReportScheduleAccess::CREATOR_LOST_ACCESS);

            return false;
        }

        if (count($recipients) !== count($listed)) {
            // Saved with the next write: once a removed account is purged its
            // address would look like an outside one and be sent to again.
            $schedule->recipients = $recipients;
        }

        if ($recipients === [] && $listed !== []) {
            $this->pause($schedule, GymReportScheduleAccess::NO_RECIPIENTS_LEFT);

            return false;
        }

        if ($recipients === []) {
            $this->recordFailure($schedule, 'The schedule has no recipients.', $advance);

            return false;
        }

        try {
            $gym = Gym::query()->findOrFail($schedule->gym_id);

            // Same rule as the Reports pages: no paid plan, or a plan without
            // reports, means no report. The emails went on after a gym stopped
            // paying, with its takings and member emails in them. The
            // schedule stays on, so it starts again once reports are back.
            if (! $gym->hasFeature('reports')) {
                $this->recordFailure($schedule, self::NO_REPORTS_ON_PLAN, $advance);

                return false;
            }

            // Report dates and day-grouping follow the gym's clock.
            TenantContext::applyGymTimezone($gym->timezone);

            [$from, $to] = $this->period($schedule);

            $csv = $this->csv->build(
                (string) $schedule->report_type,
                (int) $gym->id,
                $from,
                $to,
                $schedule->report_type === 'overview'
                    ? $this->payload->build($gym, [
                        'preset' => 'custom',
                        'from' => $from->toDateString(),
                        'to' => $to->toDateString(),
                    ])
                    : []
            );

            Mail::to($recipients)->send(new GymScheduledReportMail(
                scheduleName: (string) $schedule->name,
                gymName: (string) $gym->name,
                reportTitle: $this->payload->reportTitle((string) $schedule->report_type),
                cadence: $schedule->cadenceLabel(),
                periodFrom: $from->toDateString(),
                periodTo: $to->toDateString(),
                reportUrl: route('reports.index'),
                csv: $csv,
                csvFilename: sprintf(
                    '%s-%s-to-%s.csv',
                    str_replace(' ', '-', strtolower($this->payload->reportTitle((string) $schedule->report_type))),
                    $from->toDateString(),
                    $to->toDateString()
                ),
                gym: $gym,
            ));

            $schedule->forceFill([
                'last_run_at' => now(),
                'last_status' => 'sent',
                'last_error' => null,
                'next_run_at' => $advance ? $schedule->computeNextRunAt(now()) : $schedule->next_run_at,
            ])->save();

            return true;
        } catch (\Throwable $exception) {
            Log::error('Gym scheduled report send failed.', [
                'schedule_id' => $schedule->id,
                'gym_id' => $schedule->gym_id,
                'message' => $exception->getMessage(),
            ]);

            $this->recordFailure($schedule, $exception->getMessage(), $advance);

            return false;
        }
    }

    /**
     * The window a send covers: yesterday for daily, the last full week for
     * weekly, the previous calendar month for monthly.
     *
     * @return array{0: Carbon, 1: Carbon}
     */
    private function period(GymReportSchedule $schedule): array
    {
        return match ($schedule->frequency) {
            GymReportSchedule::FREQUENCY_DAILY => [
                today()->subDay()->startOfDay(),
                today()->subDay()->endOfDay(),
            ],
            GymReportSchedule::FREQUENCY_MONTHLY => [
                now()->subMonthNoOverflow()->startOfMonth(),
                now()->subMonthNoOverflow()->endOfMonth(),
            ],
            default => [
                today()->subDays(7)->startOfDay(),
                today()->subDay()->endOfDay(),
            ],
        };
    }

    /**
     * Stop the schedule rather than fail it again on every run. The reports
     * page shows it as paused, and it cannot be restarted until the reason
     * goes away (see GymReportScheduleAccess::resumeBlockedReason).
     */
    private function pause(GymReportSchedule $schedule, string $reason): void
    {
        Log::warning('Gym scheduled report paused.', [
            'schedule_id' => $schedule->id,
            'gym_id' => $schedule->gym_id,
            'reason' => $reason,
        ]);

        $schedule->forceFill([
            'is_active' => false,
            'last_run_at' => now(),
            'last_status' => 'failed',
            'last_error' => $reason,
        ])->save();
    }

    /**
     * A failed run still advances next_run_at so a broken schedule retries on
     * its normal cadence instead of firing on every pass of the command.
     */
    private function recordFailure(GymReportSchedule $schedule, string $error, bool $advance): void
    {
        $schedule->forceFill([
            'last_run_at' => now(),
            'last_status' => 'failed',
            'last_error' => mb_substr($error, 0, 2000),
            'next_run_at' => $advance ? $schedule->computeNextRunAt(now()) : $schedule->next_run_at,
        ])->save();
    }
}
