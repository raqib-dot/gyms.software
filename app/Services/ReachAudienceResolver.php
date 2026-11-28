<?php

namespace App\Services;

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Pass;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

class ReachAudienceResolver
{
    /**
     * Chunk members in the active gym for a given Reach segment key.
     *
     * Pass $marketing = true for a campaign ticked "Marketing message": only
     * members who said yes to marketing email (notification_preferences.
     * marketing_opt_in = true) are then included. Announcements that are not
     * marketing still reach everyone.
     *
     * @param callable(Collection<User>): void $callback
     */
    public function chunkMembers(string $segmentKey, callable $callback, int $chunkSize = 200, bool $marketing = false): void
    {
        $segmentKey = trim($segmentKey);

        if ($marketing) {
            $callback = $this->onlyMembersWhoConsentedToMarketing($callback);
        }

        if ($segmentKey === 'trial_membership') {
            $this->chunkTrialMembers($callback, $chunkSize);
            return;
        }

        $query = $this->baseMembersQuery();

        $now = now();

        switch ($segmentKey) {
            case 'all_members':
                break;

            case 'all_male':
                $query->where('gender', 'Male');
                break;

            case 'student':
                $query->where('is_student', true);
                break;

            case 'visited_last_7_days':
                $query->where('last_check_in_at', '>=', $now->copy()->subDays(7));
                break;

            case 'no_visits_14_days':
                $threshold = $now->copy()->subDays(14);
                $query->where(function (Builder $q) use ($threshold) {
                    $q->whereNull('last_check_in_at')
                        ->orWhere('last_check_in_at', '<', $threshold);
                });
                break;

            case 'no_visits_30_days':
                $threshold = $now->copy()->subDays(30);
                $query->where(function (Builder $q) use ($threshold) {
                    $q->whereNull('last_check_in_at')
                        ->orWhere('last_check_in_at', '<', $threshold);
                });
                break;

            default:
                // Unknown segment => no recipients.
                $query->whereRaw('1 = 0');
                break;
        }

        $query
            ->select(['id', 'email', 'notification_preferences'])
            ->orderBy('id')
            ->chunkById($chunkSize, function (Collection $users) use ($callback) {
                // Ensure we pass a collection of User objects (not plain arrays)
                $callback($users);
            });
    }

    /**
     * @param callable(Collection<User>): void $callback
     */
    private function chunkTrialMembers(callable $callback, int $chunkSize): void
    {
        // Gyms sell trials as membership plans ("7 Day Trial", "Trial
        // Week"); there is no trial flag, so the plan's name is what says it.
        // Reading only trial Passes reached nobody: nothing in the app
        // creates them. Any still made through the API are kept.
        //
        // Passes may sit on a different connection from users, so their user
        // ids are read on their own first rather than joined.
        $passUserIds = Pass::query()
            ->active()
            ->where('type', 'trial')
            ->whereNotNull('user_id')
            ->pluck('user_id')
            ->filter(fn ($v) => is_numeric($v))
            ->map(fn ($v) => (int) $v)
            ->unique()
            ->values()
            ->all();

        // "Trial" as a word of its own: "7 Day Trial" and "Trial Week", not
        // "Industrial Estate Corporate". Read in PHP because word matching
        // differs between database engines; a gym has a handful of plans.
        $trialPlanIds = MembershipPlan::query()
            ->withTrashed()
            ->whereRaw('LOWER(name) LIKE ?', ['%trial%'])
            ->get(['id', 'name'])
            ->filter(fn (MembershipPlan $plan): bool => preg_match('/\btrials?\b/i', (string) $plan->name) === 1)
            ->map(fn (MembershipPlan $plan): int => (int) $plan->id)
            ->values()
            ->all();

        $today = now()->startOfDay();

        // One query over users, so a member with both a trial pass and a
        // trial membership is sent the campaign once.
        $this->baseMembersQuery()
            ->where(function (Builder $query) use ($passUserIds, $trialPlanIds, $today): void {
                if ($trialPlanIds === []) {
                    $query->whereRaw('1 = 0');
                } else {
                    $query->whereHas('memberships', function (Builder $membership) use ($trialPlanIds, $today): void {
                        // On the trial now: switched on, with a last day that
                        // has not passed. A trial plan that renews by itself
                        // has no last day, and its members would stay in this
                        // audience for as long as they paid.
                        $membership->where('status', Membership::STATUS_ACTIVE)
                            ->whereIn('membership_plan_id', $trialPlanIds)
                            ->whereNotNull('end_date')
                            ->where('end_date', '>=', $today->toDateString());
                    });
                }

                if ($passUserIds !== []) {
                    $query->orWhereIn('id', $passUserIds);
                }
            })
            ->select(['id', 'email', 'notification_preferences'])
            ->orderBy('id')
            ->chunkById($chunkSize, function (Collection $users) use ($callback) {
                $callback($users);
            });
    }

    /**
     * Wrap a chunk callback so only members who said yes to marketing email
     * reach it.
     *
     * Rule: marketing email needs a recorded yes (marketing_opt_in true).
     * A member with no recorded choice (imported, or signed up before the
     * question was asked) is treated as a no. That matches what the member
     * portal and the staff screens show them ("Marketing updates: off" when
     * nothing is stored), and UK PECR needs consent for marketing email, so
     * silence cannot count as a yes. Announcements that are not ticked as
     * marketing still reach everyone.
     *
     * Filtering in PHP rather than SQL keeps it working whatever shape the
     * stored flag has (true, 1, "1").
     *
     * @param callable(Collection<User>): void $callback
     * @return callable(Collection<User>): void
     */
    private function onlyMembersWhoConsentedToMarketing(callable $callback): callable
    {
        return function (Collection $users) use ($callback): void {
            $users = $users
                ->filter(fn (User $user): bool => self::hasMarketingConsent($user))
                ->values();

            if ($users->isEmpty()) {
                return;
            }

            $callback($users);
        };
    }

    /**
     * Whether the person said yes to marketing email. It is the rule for
     * members on gym campaigns and also for gym owners on platform (admin)
     * campaigns (AdminReachAudienceResolver): no recorded choice counts as
     * no for both. The campaign send job asks again just before sending, so
     * someone who turns marketing off after a campaign was queued is not
     * sent it.
     *
     * For an owner whose gym runs on a client node, the admin node reads its
     * own copy of the owner, which the cluster user directory sync keeps up
     * to date (ClusterUserDirectorySyncService).
     */
    public static function hasMarketingConsent(User $user): bool
    {
        $preferences = $user->notification_preferences;

        if (!is_array($preferences) || !array_key_exists('marketing_opt_in', $preferences)) {
            return false;
        }

        return filter_var($preferences['marketing_opt_in'], FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) === true;
    }

    private function baseMembersQuery(): Builder
    {
        return User::query()
            ->members()
            ->active()
            ->where(function (Builder $query): void {
                $query->whereNotNull('email_verified_at')
                    ->orWhereNotNull('registration_email_otp_verified_at');
            });
    }
}
