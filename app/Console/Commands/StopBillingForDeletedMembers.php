<?php

namespace App\Console\Commands;

use App\Exceptions\MemberBillingStillActiveException;
use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\User;
use App\Services\MemberDeletionService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

/**
 * Members deleted before deletes stopped their billing.
 *
 * Deleting a member used to soft-delete our rows and nothing else, so their
 * GoCardless or Stripe subscription kept collecting. The browser API delete
 * also left their memberships live, which the nightly renewal job still
 * charged. This finds deleted members at gyms hosted on this node who still
 * have either, lists them, and with --apply stops the subscription and
 * removes the leftover memberships the same way a delete now does.
 *
 * Safe to run again: a stopped subscription is marked cancelled and a removed
 * membership is soft-deleted, so neither is picked up a second time.
 */
class StopBillingForDeletedMembers extends Command
{
    protected $signature = 'members:stop-billing-for-deleted
        {--gym= : only this gym id}
        {--user= : only this member (user id)}
        {--apply : cancel the subscriptions and remove the memberships (without it, only lists them)}';

    protected $description = 'Stop Direct Debits, card subscriptions and renewals still running for deleted members';

    private const STOPPED_STATUSES = ['cancelled', 'canceled', 'finished', 'expired', 'incomplete_expired'];

    /** Memberships the renewal job can still charge or a member could still use. */
    private const LIVE_MEMBERSHIP_STATUSES = [
        Membership::STATUS_PENDING,
        Membership::STATUS_ACTIVE,
        Membership::STATUS_PAUSED,
        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
    ];

    public function handle(MemberDeletionService $deletions): int
    {
        $apply = (bool) $this->option('apply');
        $gymIds = Gym::query()
            ->hostedOnThisNode()
            ->when($this->option('gym') !== null, fn ($query) => $query->whereKey((int) $this->option('gym')))
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        if ($gymIds === []) {
            $this->info('No gyms on this node to check.');

            return self::SUCCESS;
        }

        $rows = [];
        $failed = 0;

        $onlyUser = $this->option('user') !== null ? (int) $this->option('user') : null;

        foreach ($this->deletedMembersStillBilled($gymIds, $onlyUser) as [$gymId, $userId]) {
            $subscriptions = $this->liveSubscriptions($gymId, $userId);
            $memberships = Membership::query()
                ->withoutGlobalScopes()
                ->whereNull('deleted_at')
                ->where('gym_id', $gymId)
                ->where('user_id', $userId)
                ->whereIn('status', self::LIVE_MEMBERSHIP_STATUSES)
                ->pluck('id')
                ->all();

            $outcome = 'listed';

            if ($apply) {
                try {
                    $deletions->stopProviderCollection($gymId, $userId);

                    if ($memberships !== []) {
                        Membership::query()->withoutGlobalScopes()->whereKey($memberships)->get()
                            ->each(fn (Membership $membership) => $membership->delete());
                    }

                    $outcome = 'stopped';
                    Log::info('Stopped billing left running for a deleted member', [
                        'gym_id' => $gymId,
                        'user_id' => $userId,
                        'subscriptions' => $subscriptions,
                        'memberships_removed' => $memberships,
                    ]);
                } catch (MemberBillingStillActiveException $e) {
                    $failed++;
                    $outcome = 'FAILED: '.$e->getMessage();
                }
            }

            $rows[] = [$gymId, $userId, implode(', ', $subscriptions) ?: '-', implode(', ', $memberships) ?: '-', $outcome];
        }

        if ($rows === []) {
            $this->info('No deleted members are still being billed.');

            return self::SUCCESS;
        }

        $this->table(['Gym', 'Member', 'Live subscriptions', 'Live memberships', 'Result'], $rows);

        if (! $apply) {
            $this->line('Nothing was changed. Run again with --apply to stop these.');
            $this->line('Check the list first. A member deleted on purpose before a restore or a CSV re-import would come back with no membership and no subscription. Use --user= to repair one member at a time.');
        }

        if ($failed > 0) {
            $this->warn('Some subscriptions could not be stopped. If the gym is no longer connected, or the result says the subscription is not in the account connected now, cancel it in the right GoCardless or Stripe account, run members:mark-billing-stopped for that member, then run this again.');
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }

    /**
     * @param  array<int, int>  $gymIds
     * @return array<int, array{0: int, 1: int}>
     */
    private function deletedMembersStillBilled(array $gymIds, ?int $onlyUser): array
    {
        $deletedMembers = User::query()
            ->withoutGlobalScopes()
            ->whereNotNull('deleted_at')
            ->whereIn('gym_id', $gymIds)
            ->when($onlyUser !== null, fn ($query) => $query->whereKey($onlyUser))
            ->where('role', User::ROLE_MEMBER)
            ->select('id');

        $pairs = [];

        if (MemberBillingProfile::storageReady()) {
            MemberBillingProfile::query()
                ->withoutGlobalScopes()
                ->whereIn('gym_id', $gymIds)
                ->whereIn('provider', ['gocardless', 'stripe'])
                ->whereIn('user_id', $deletedMembers)
                ->whereNotNull('provider_subscription_id')
                ->where('provider_subscription_id', '!=', '')
                ->where(fn ($query) => $query->whereNull('subscription_status')
                    ->orWhereNotIn('subscription_status', self::STOPPED_STATUSES))
                ->get(['gym_id', 'user_id'])
                ->each(function ($profile) use (&$pairs) {
                    $pairs[$profile->gym_id.':'.$profile->user_id] = [(int) $profile->gym_id, (int) $profile->user_id];
                });
        }

        Membership::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->whereIn('gym_id', $gymIds)
            ->whereIn('user_id', $deletedMembers)
            ->whereIn('status', self::LIVE_MEMBERSHIP_STATUSES)
            ->get(['gym_id', 'user_id'])
            ->each(function ($membership) use (&$pairs) {
                $pairs[$membership->gym_id.':'.$membership->user_id] = [(int) $membership->gym_id, (int) $membership->user_id];
            });

        return array_values($pairs);
    }

    /**
     * @return array<int, string>
     */
    private function liveSubscriptions(int $gymId, int $userId): array
    {
        if (! MemberBillingProfile::storageReady()) {
            return [];
        }

        return MemberBillingProfile::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '')
            ->where(fn ($query) => $query->whereNull('subscription_status')
                ->orWhereNotIn('subscription_status', self::STOPPED_STATUSES))
            ->get(['provider', 'provider_subscription_id'])
            ->map(fn ($profile) => $profile->provider.' '.$profile->provider_subscription_id)
            ->all();
    }
}
