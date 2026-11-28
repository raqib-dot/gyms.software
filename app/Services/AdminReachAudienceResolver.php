<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * AdminReachAudienceResolver
 *
 * Resolves audience segments for admin Reach campaigns targeting gym owners.
 * This is the admin equivalent of ReachAudienceResolver (which targets gym members).
 */
class AdminReachAudienceResolver
{
    /**
     * Chunk gym owners for a given admin Reach segment key.
     *
     * Pass $marketing = true for a campaign ticked "Marketing message": only
     * owners who said yes to marketing email are then included, the same rule
     * gym campaigns use for members (ReachAudienceResolver). Owners are asked
     * at sign-up and can change it in their settings; no recorded choice
     * counts as no. Announcements that are not marketing still reach everyone.
     *
     * @param callable(Collection<User>): void $callback
     */
    public function chunkGymOwners(string $segmentKey, callable $callback, int $chunkSize = 200, bool $marketing = false): void
    {
        $this->queryGymOwners($segmentKey)
            ->select(['id', 'email', 'first_name', 'last_name', 'gym_id', 'notification_preferences'])
            ->orderBy('id')
            ->chunkById($chunkSize, function (Collection $users) use ($callback, $marketing) {
                if ($marketing) {
                    // Filtered in PHP so any stored shape of the flag (true, 1, "1") counts.
                    $users = $users
                        ->filter(fn (User $user): bool => ReachAudienceResolver::hasMarketingConsent($user))
                        ->values();

                    if ($users->isEmpty()) {
                        return;
                    }
                }

                $callback($users);
            });
    }

    /**
     * Count gym owners currently matching a segment key. With $marketing the
     * count is only the owners a marketing campaign would actually go to.
     */
    public function countGymOwners(string $segmentKey, bool $marketing = false): int
    {
        if (! $marketing) {
            return $this->queryGymOwners($segmentKey)->count();
        }

        $count = 0;
        $this->chunkGymOwners($segmentKey, function (Collection $users) use (&$count): void {
            $count += $users->count();
        }, 500, true);

        return $count;
    }

    /**
     * Build the gym-owner query for a segment key.
     */
    public function queryGymOwners(string $segmentKey): Builder
    {
        $segmentKey = trim($segmentKey);

        $query = $this->baseGymOwnersQuery();

        switch ($segmentKey) {
            case 'all_gym_owners':
                // No additional filters - all approved gym owners
                break;

            case 'active_subscription':
                // Gym owners whose gyms have an active subscription
                $query->whereHas('gym', function (Builder $q) {
                    $q->where('subscription_status', 'active');
                });
                break;

            case 'trial_subscription':
                // Gym owners on trial subscription
                $query->whereHas('gym', function (Builder $q) {
                    $q->whereIn('subscription_status', ['trial', 'active_trial']);
                });
                break;

            case 'no_subscription':
                // Gym owners without active subscription (cancelled, expired, or none)
                $query->whereHas('gym', function (Builder $q) {
                    $q->whereIn('subscription_status', ['cancelled', 'expired'])
                        ->orWhereNull('subscription_status');
                });
                break;

            case 'registered_last_30_days':
                // Gym owners who registered in the last 30 days
                $query->where('created_at', '>=', now()->subDays(30));
                break;

            case 'no_login_14_days':
                // Gym owners who haven't logged in for 14+ days
                $threshold = now()->subDays(14);
                $query->where(function (Builder $q) use ($threshold) {
                    $q->whereNull('last_login_at')
                        ->orWhere('last_login_at', '<', $threshold);
                });
                break;

            default:
                // Unknown segment => no recipients
                $query->whereRaw('1 = 0');
                break;
        }

        return $query;
    }

    /**
     * Get available audience segment options for the admin Reach UI.
     */
    public static function audienceOptions(): array
    {
        return [
            'all_gym_owners' => 'All Gym Owners',
            'active_subscription' => 'Active Subscription',
            'trial_subscription' => 'Trial Subscription',
            'no_subscription' => 'No Active Subscription',
            'registered_last_30_days' => 'Registered in Last 30 Days',
            'no_login_14_days' => 'No Login in 14+ Days',
        ];
    }

    private function baseGymOwnersQuery(): Builder
    {
        return User::query()
            ->withoutGlobalScope('gym') // Admin scope - bypass gym tenant scoping
            ->where('role', 'gym_owner')
            ->where(function (Builder $query): void {
                $query->whereNotNull('email_verified_at')
                    ->orWhereNotNull('registration_email_otp_verified_at');
            })
            ->whereNotNull('approved_at') // Only approved gym owners
            ->where('is_active', true);
    }
}
