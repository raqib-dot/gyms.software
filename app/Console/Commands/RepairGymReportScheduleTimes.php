<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymReportSchedule;
use App\Services\TenantContext;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Log;

/**
 * Puts back the send times the old scheduler stored shifted by the gym's UTC
 * offset.
 *
 * Before the fix, next_run_at was written as a UTC clock time while the DB
 * session was on the gym's offset, so MySQL stored it offset-hours early for
 * gyms east of UTC (every UK gym in summer) and late for gyms west of it.
 * Left alone, each of those rows sends one report at the wrong time after
 * deploy: an early one that can cover the wrong day, week or month.
 *
 * For each active schedule:
 * - a time that already falls on the schedule's day and send time is left
 *   alone, so running this twice changes nothing;
 * - a time that lands on the schedule once the gym's offset is added back is
 *   moved there. That keeps the report the old row stood for: an overdue one
 *   (gyms west of UTC) stays due and goes out on the next run, instead of
 *   being skipped;
 * - anything else gets the next send time. An overdue one gets the first
 *   send time after its stored time, so a missed report stays due and is
 *   sent rather than skipped (see fallback()).
 *
 * Run from the 2026_09_26_130000 migration on deploy. Safe to run again by hand.
 */
class RepairGymReportScheduleTimes extends Command
{
    protected $signature = 'reports:repair-schedule-times {--dry-run : List what would change without saving}';

    protected $description = 'Move gym report send times that were saved shifted by the gym timezone back to the right time';

    public function handle(): int
    {
        // Read and write at +00:00 in a UTC process, so the stored instants
        // come back as they are and the fixed ones are written as meant.
        $previousTimezone = date_default_timezone_get();
        TenantContext::applyGymTimezone('UTC');

        $dryRun = (bool) $this->option('dry-run');
        $checked = 0;
        $changed = 0;

        try {
            $gymTimezones = Gym::query()->withoutGlobalScopes()->pluck('timezone', 'id');

            GymReportSchedule::query()
                ->withoutGymScope()
                ->where('is_active', true)
                ->whereNotNull('next_run_at')
                ->chunkById(200, function ($schedules) use ($gymTimezones, $dryRun, &$checked, &$changed): void {
                    foreach ($schedules as $schedule) {
                        $checked++;

                        $stored = $schedule->next_run_at->copy()->utc();
                        if ($schedule->isSendMoment($stored)) {
                            continue;
                        }

                        $repaired = $this->unshifted($schedule, $stored, $gymTimezones[$schedule->gym_id] ?? null)
                            ?? $this->fallback($schedule, $stored);

                        $changed++;
                        $this->line(sprintf(
                            'Schedule %d (gym %d): %s -> %s',
                            $schedule->id,
                            $schedule->gym_id,
                            $stored->toIso8601String(),
                            $repaired->copy()->utc()->toIso8601String()
                        ));

                        if ($dryRun) {
                            continue;
                        }

                        Log::info('Gym report schedule send time repaired.', [
                            'schedule_id' => $schedule->id,
                            'gym_id' => $schedule->gym_id,
                            'from' => $stored->toIso8601String(),
                            'to' => $repaired->copy()->utc()->toIso8601String(),
                        ]);

                        // Only this column, so updated_at and the rest stay as they were.
                        GymReportSchedule::query()
                            ->withoutGymScope()
                            ->whereKey($schedule->id)
                            ->toBase()
                            ->update(['next_run_at' => $schedule->inSessionOffset($repaired)]);
                    }
                });
        } finally {
            TenantContext::applyGymTimezone($previousTimezone);
        }

        $this->info(sprintf(
            '%s %d of %d active schedule(s).',
            $dryRun ? 'Would repair' : 'Repaired',
            $changed,
            $checked
        ));

        return self::SUCCESS;
    }

    /**
     * A send time for a row whose stored time cannot be read either way.
     *
     * An overdue row (after a long cron outage, or a time edited by hand) is
     * waiting for a report. It gets the first send time at or after the
     * stored one: when that has passed too, the row stays due and the report
     * goes out on the next run instead of being skipped. Otherwise that is
     * the next send time from now anyway. A row still in the future gets the
     * next send time from now.
     */
    private function fallback(GymReportSchedule $schedule, Carbon $stored): Carbon
    {
        return $stored->lessThan(now())
            ? $schedule->computeNextRunAt($stored->copy()->subSecond())
            : $schedule->computeNextRunAt(now());
    }

    /**
     * The send time the old code meant, if adding the gym's offset back to the
     * stored value lands exactly on the schedule.
     *
     * The offset in play was the one in force when the row was saved, which
     * is normally the offset at updated_at. The offset at the stored time and
     * now are tried too, for rows saved just before a clock change.
     */
    private function unshifted(GymReportSchedule $schedule, Carbon $stored, ?string $gymTimezone): ?Carbon
    {
        $zones = [];
        foreach ([$gymTimezone, $schedule->timezone] as $zone) {
            try {
                if (is_string($zone) && $zone !== '') {
                    $zones[$zone] = new \DateTimeZone($zone);
                }
            } catch (\Throwable) {
                // An unknown zone name cannot say which offset was used.
            }
        }

        $moments = array_filter([$schedule->updated_at, $stored, now()]);

        $offsets = [];
        foreach ($zones as $zone) {
            foreach ($moments as $moment) {
                $offset = $moment->copy()->setTimezone($zone)->getOffset();
                if ($offset !== 0) {
                    $offsets[$offset] = true;
                }
            }
        }

        foreach (array_keys($offsets) as $offset) {
            $candidate = $stored->copy()->addSeconds($offset);
            if ($schedule->isSendMoment($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
