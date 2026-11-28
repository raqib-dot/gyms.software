<?php

namespace App\Services\Reports;

use App\Models\GymReportSchedule;
use App\Models\User;

/**
 * Who a gym's emailed reports may still go to.
 *
 * A scheduled report carries the gym's takings and every member's email, so
 * it follows the same rule as the Reports page: once the person who set a
 * schedule up can no longer open reports (removed, or moved to a role
 * without them) the schedule stops. Removed staff are also taken off the
 * recipient list, because the owner cannot see that list to do it by hand.
 */
class GymReportScheduleAccess
{
    public const CREATOR_LOST_ACCESS = 'Paused because the person who set it up can no longer see reports.';

    public const NO_RECIPIENTS_LEFT = 'Paused because nobody on it can get reports any more.';

    private const STAFF_ROLES = [
        User::ROLE_GYM_OWNER,
        User::ROLE_GYM_MANAGER,
        User::ROLE_GYM_FRONT_DESK,
        User::ROLE_GYM_COACH,
    ];

    public function canSeeReports(?User $user, int $gymId): bool
    {
        if (! $user instanceof User || $user->trashed()) {
            return false;
        }

        if ($user->isSoftwareAdmin()) {
            return true;
        }

        return (int) $user->gym_id === $gymId && $user->hasDashboardCapability('reports.view');
    }

    /**
     * A schedule with no recorded creator is judged on its recipients alone.
     */
    public function creatorLostAccess(GymReportSchedule $schedule): bool
    {
        if ($schedule->created_by === null) {
            return false;
        }

        // Without global scopes: the cron has no tenant, and a removed
        // creator is soft deleted.
        $creator = User::query()->withoutGlobalScopes()->find($schedule->created_by);

        return ! $this->canSeeReports($creator, (int) $schedule->gym_id);
    }

    /**
     * Why a paused schedule may not be started again, or null when it may.
     */
    public function resumeBlockedReason(GymReportSchedule $schedule): ?string
    {
        if ($this->creatorLostAccess($schedule)) {
            return 'The person who set up this schedule can no longer see reports, so it cannot be restarted. Delete it and set up a new one.';
        }

        if ((array) $schedule->recipients !== [] && $this->allowedRecipients($schedule) === []) {
            return 'Nobody on this schedule can get reports any more. Delete it and set up a new one.';
        }

        return null;
    }

    /**
     * The schedule's recipients without the addresses of staff this gym has
     * removed. Kept: any address a current staff account uses, and any
     * outside address (an accountant, say), which the owner typed on purpose.
     *
     * @return list<string>
     */
    public function allowedRecipients(GymReportSchedule $schedule): array
    {
        $recipients = [];
        foreach ((array) $schedule->recipients as $recipient) {
            $recipient = is_string($recipient) ? trim($recipient) : '';
            if ($recipient !== '') {
                $recipients[] = $recipient;
            }
        }

        if ($recipients === []) {
            return [];
        }

        $keys = array_values(array_unique(array_map('mb_strtolower', $recipients)));

        $accounts = User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $schedule->gym_id)
            ->whereIn('role', self::STAFF_ROLES)
            ->whereRaw('LOWER(email) IN ('.implode(',', array_fill(0, count($keys), '?')).')', $keys)
            ->get(['id', 'email', 'deleted_at']);

        $removed = [];
        $current = [];
        foreach ($accounts as $account) {
            $key = mb_strtolower(trim((string) $account->email));
            if ($account->trashed()) {
                $removed[$key] = true;
            } else {
                $current[$key] = true;
            }
        }

        return array_values(array_filter(
            $recipients,
            function (string $recipient) use ($removed, $current): bool {
                $key = mb_strtolower($recipient);

                return ! isset($removed[$key]) || isset($current[$key]);
            }
        ));
    }

    /**
     * Staff member removed, or moved to a role without reports: take their
     * address off every schedule of the gym and pause the ones they set up,
     * so the owner sees them stop now rather than at the next send.
     *
     * @return int schedules changed
     */
    public function retireFor(User $user): int
    {
        $gymId = (int) $user->gym_id;
        if ($gymId <= 0) {
            return 0;
        }

        $email = mb_strtolower(trim((string) $user->email));
        $changed = 0;

        $schedules = GymReportSchedule::query()
            ->withoutGymScope()
            ->where('gym_id', $gymId)
            ->get();

        foreach ($schedules as $schedule) {
            $listed = (array) $schedule->recipients;
            $kept = $email === ''
                ? $listed
                : array_values(array_filter(
                    $listed,
                    fn ($recipient): bool => mb_strtolower(trim((string) $recipient)) !== $email
                ));

            if (count($kept) !== count($listed)) {
                $schedule->recipients = $kept;
            }

            $reason = null;
            if ((int) $schedule->created_by === (int) $user->id) {
                $reason = self::CREATOR_LOST_ACCESS;
            } elseif ($kept === [] && $listed !== []) {
                $reason = self::NO_RECIPIENTS_LEFT;
            }

            if ($reason !== null && $schedule->is_active) {
                $schedule->is_active = false;
                $schedule->last_error = $reason;
            }

            if ($schedule->isDirty()) {
                $schedule->save();
                $changed++;
            }
        }

        return $changed;
    }

    /**
     * One pass over schedules saved before these checks existed: pause the
     * ones whose creator can no longer see reports and take removed staff
     * off the rest. Running it again changes nothing.
     *
     * @return int schedules changed
     */
    public function repairAll(): int
    {
        $changed = 0;

        GymReportSchedule::query()
            ->withoutGymScope()
            ->where('is_active', true)
            ->lazyById(200)
            ->each(function (GymReportSchedule $schedule) use (&$changed): void {
                $listed = array_values(array_filter((array) $schedule->recipients));
                $kept = $this->allowedRecipients($schedule);

                if (count($kept) !== count($listed)) {
                    $schedule->recipients = $kept;
                }

                $reason = null;
                if ($this->creatorLostAccess($schedule)) {
                    $reason = self::CREATOR_LOST_ACCESS;
                } elseif ($kept === [] && $listed !== []) {
                    $reason = self::NO_RECIPIENTS_LEFT;
                }

                if ($reason !== null) {
                    $schedule->is_active = false;
                    $schedule->last_error = $reason;
                }

                if ($schedule->isDirty()) {
                    $schedule->save();
                    $changed++;
                }
            });

        return $changed;
    }
}
