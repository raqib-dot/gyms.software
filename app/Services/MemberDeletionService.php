<?php

namespace App\Services;

use App\Exceptions\MemberBillingStillActiveException;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\User;
use App\Support\PublicAvatarFile;
use GoCardlessPro\Core\Exception\InvalidApiUsageException;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\InvalidRequestException;

/**
 * Deleting a member or a membership from the staff screens.
 *
 * Deletes used to soft-delete our own rows and nothing else, so a member's
 * GoCardless or Stripe subscription kept collecting from someone who could
 * no longer check in, sign in, or be found by staff. Every staff delete path
 * now goes through here: the subscription is stopped at the provider first,
 * and if that fails nothing is deleted.
 *
 * A subscription the provider shows as already cancelled or finished counts
 * as stopped. Otherwise a missed webhook would leave the member impossible
 * to delete, because asking the provider to cancel it again always errors.
 *
 * A subscription the provider cannot find does NOT count as stopped. Both
 * GoCardless and Stripe keep cancelled subscriptions, so "not found" almost
 * always means it lives in another account: the gym reconnected a different
 * Stripe account or GoCardless organisation, or switched between sandbox
 * and live. That subscription may still be charging the member, so the
 * delete is refused and support marks it stopped once the gym has cancelled
 * it in the old account (members:mark-billing-stopped).
 */
class MemberDeletionService
{
    /** Subscription states where the provider has already stopped collecting. */
    private const STOPPED_STATUSES = ['cancelled', 'canceled', 'finished', 'expired', 'incomplete_expired'];

    /** Stripe subscription states that no longer collect. */
    private const STRIPE_STOPPED_STATUSES = ['canceled', 'incomplete_expired'];

    /**
     * Membership states that may still rely on the member's subscription.
     * Wider than the cancel flow on purpose: a membership bought with a card
     * subscription can sit pending until its start date, and a cancelled
     * GoCardless subscription cannot be restarted.
     */
    private const LIVE_MEMBERSHIP_STATUSES = [
        Membership::STATUS_PENDING,
        Membership::STATUS_ACTIVE,
        Membership::STATUS_PAUSED,
        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
    ];

    private const OUTCOME_CANCELLED = 'cancelled';

    private const OUTCOME_ALREADY_STOPPED = 'already_stopped';

    private const OUTCOME_NOT_FOUND = 'not_found';

    private const OUTCOME_FAILED = 'failed';

    /**
     * Subscriptions stopped during the current delete, so a later failure can
     * say that part of the member's billing has already changed.
     *
     * @var array<int, string>
     */
    private array $stopped = [];

    /**
     * Delete the member and all their memberships.
     *
     * @throws MemberBillingStillActiveException when a subscription could not be stopped
     */
    public function deleteMember(User $member): void
    {
        $this->stopped = [];

        // A member of a gym network can hold memberships (and a billing
        // profile) at more than one gym, and all of them go with the member.
        foreach ($this->memberGymIds($member) as $gymId) {
            $this->stopAt($gymId, (int) $member->id);
        }

        DB::transaction(function () use ($member) {
            // Not limited to the gyms the current staff user can see: a
            // deleted member must not keep a membership the renewal job
            // can still charge anywhere.
            Membership::query()
                ->withoutGlobalScope('gym')
                ->where('user_id', $member->id)
                ->delete();
            $member->delete();
        });

        // Only once the delete is saved: see releaseUpcomingBookings().
        $this->releaseUpcomingBookings($member);

        // Their profile picture is public to anyone with the link.
        PublicAvatarFile::forgetFor($member);
    }

    /**
     * Delete one membership, and the member too when it was their last one.
     *
     * The subscription belongs to the member's billing profile at that gym,
     * not to one membership. The Direct Debit is stopped when it is the one
     * this membership records and this membership is still live, and kept
     * when another membership records it. Otherwise a subscription is kept
     * while another live membership at that gym renews automatically.
     *
     * A plan still waiting to start is not left unpaid when the Direct Debit
     * goes: the mandate stays, so once that plan is active the nightly
     * renewal run charges it against the mandate.
     *
     * @throws MemberBillingStillActiveException when a subscription could not be stopped
     */
    public function deleteMembership(Membership $membership, ?User $member): void
    {
        $this->stopped = [];

        // Every other membership the member still holds, at any gym. A member
        // of a gym network who still belongs at a sister gym keeps their account.
        $others = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('user_id', $membership->user_id)
            ->whereKeyNot($membership->getKey());

        $deletesMember = $member !== null && $member->isMember() && ! (clone $others)->exists();

        if ($deletesMember) {
            foreach ($this->memberGymIds($member)->push((int) $membership->gym_id)->unique() as $gymId) {
                $this->stopAt($gymId, (int) $member->id);
            }
        } else {
            $gymId = (int) $membership->gym_id;
            $userId = (int) $membership->user_id;

            $othersHere = (clone $others)->where('gym_id', $gymId);
            $anotherStillRenewsHere = (clone $othersHere)
                ->whereIn('status', self::LIVE_MEMBERSHIP_STATUSES)
                ->where('auto_renew', true)
                ->exists();

            $this->stopAt(
                $gymId,
                $userId,
                goCardless: $this->directDebitGoesWith($membership, $othersHere, $anotherStillRenewsHere),
                stripe: ! $anotherStillRenewsHere,
            );
        }

        DB::transaction(function () use ($membership, $member, $deletesMember) {
            $membership->delete();

            if ($deletesMember) {
                $member->delete();
            }
        });

        if ($deletesMember) {
            $this->releaseUpcomingBookings($member);
            PublicAvatarFile::forgetFor($member);
        }
    }

    /**
     * Give a deleted member's places on upcoming classes back to the class.
     *
     * Their bookings used to stay confirmed, so the class kept a place for
     * someone who could no longer come: other members saw it full or went on
     * the waitlist, and nobody waiting moved up. Each booking is cancelled
     * through the booking service, which lowers the count and promotes the
     * next person waiting. Classes already started stay as they are, because
     * they are the member's attendance history.
     *
     * This runs after the delete is saved, and each booking is cancelled in
     * its own transaction. By then the member's GoCardless or Stripe
     * subscription is already stopped, so a busy class (a lock wait or a
     * deadlock on the session) must not roll the delete back and leave live
     * memberships on a stopped subscription. A booking that cannot be
     * cancelled, including one whose class started a moment ago, is logged
     * and left for staff.
     */
    private function releaseUpcomingBookings(User $member): void
    {
        try {
            $bookings = ClassBooking::query()
                ->withoutGlobalScope('gym')
                ->where('user_id', $member->id)
                ->whereIn('status', ['confirmed', 'waitlisted'])
                ->whereIn('class_schedule_id', ClassSchedule::query()
                    ->withoutGlobalScope('gym')
                    ->select('id')
                    ->where('starts_at', '>', now()))
                ->get(['id', 'gym_id']);
        } catch (\Throwable $e) {
            Log::warning('Could not look up class places to give back when deleting a member', [
                'user_id' => $member->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        foreach ($bookings as $booking) {
            try {
                // Bookings at a sister gym are cancelled from that gym, as
                // the booking service looks them up within the current gym.
                $this->asGym((int) $booking->gym_id, function () use ($booking) {
                    app(ClassBookingService::class)->cancel((int) $booking->id, 'Member was deleted');
                });
            } catch (\Throwable $e) {
                Log::warning('Could not give back a class place when deleting a member', [
                    'user_id' => $member->id,
                    'booking_id' => $booking->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * Cancel any live GoCardless or Stripe subscription for this member at
     * this gym. Unlike the cancel flow, a failure is not swallowed: the caller
     * is about to hide the member, so a subscription we could not stop must
     * stop the delete instead.
     *
     * @throws MemberBillingStillActiveException
     */
    public function stopProviderCollection(int $gymId, int $userId): void
    {
        $this->stopped = [];

        $this->stopAt($gymId, $userId);
    }

    /**
     * Whether deleting this membership should stop the member's Direct Debit
     * at its gym.
     *
     * @param  \Illuminate\Database\Eloquent\Builder<Membership>  $othersHere
     */
    private function directDebitGoesWith(Membership $membership, $othersHere, bool $anotherStillRenewsHere): bool
    {
        if (! MemberBillingProfile::storageReady()) {
            return false;
        }

        $profile = $this->liveSubscriptionProfile((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        if (! $profile) {
            return false;
        }

        $subscriptionId = trim((string) $profile->provider_subscription_id);

        // The Direct Debit pays for this membership, so it goes with it even
        // when the member has another plan waiting. That plan is billed
        // against the mandate by the nightly renewal run instead.
        //
        // Only a live membership counts. A cancelled or expired row can still
        // carry the id: the cancel flow leaves it there when another plan
        // renews, and taking a payment copies the profile's id onto the plan
        // paid for. Staff tidying away that old row must not stop the Direct
        // Debit the current membership relies on, so it falls through to the
        // checks below.
        $deletingLive = in_array((string) $membership->status, self::LIVE_MEMBERSHIP_STATUSES, true);
        if ($deletingLive && trim((string) $membership->gocardless_subscription_id) === $subscriptionId) {
            return true;
        }

        // It pays for another membership the member keeps.
        if ((clone $othersHere)->where('gocardless_subscription_id', $subscriptionId)->exists()) {
            return false;
        }

        return ! $anotherStillRenewsHere;
    }

    /**
     * @return \Illuminate\Support\Collection<int, int>
     */
    private function memberGymIds(User $member)
    {
        $gymIds = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('user_id', $member->id)
            ->distinct()
            ->pluck('gym_id')
            ->push($member->gym_id);

        // A gym can still hold a live subscription for the member after all
        // their memberships there were removed, for example rows deleted
        // before deletes stopped billing. Going by memberships alone, the
        // member was deleted while that gym kept charging them.
        if (MemberBillingProfile::storageReady()) {
            $gymIds = $gymIds->merge(
                MemberBillingProfile::query()
                    ->withoutGlobalScope('gym')
                    ->where('user_id', $member->id)
                    ->whereIn('provider', ['gocardless', 'stripe'])
                    ->whereNotNull('provider_subscription_id')
                    ->where('provider_subscription_id', '!=', '')
                    ->where(fn ($query) => $query->whereNull('subscription_status')
                        ->orWhereNotIn('subscription_status', self::STOPPED_STATUSES))
                    ->distinct()
                    ->pluck('gym_id')
            );
        }

        return $gymIds
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->unique()
            ->values();
    }

    /**
     * @throws MemberBillingStillActiveException
     */
    private function stopAt(int $gymId, int $userId, bool $goCardless = true, bool $stripe = true): void
    {
        if (! $goCardless && ! $stripe) {
            return;
        }

        if (! MemberBillingProfile::storageReady()) {
            return;
        }

        $gym = Gym::query()->withoutGlobalScopes()->find($gymId);
        if (! $gym instanceof Gym) {
            return;
        }

        // The provider connection lookups are scoped to the current gym, so a
        // subscription at a sister gym is cancelled from that gym's context.
        $this->asGym($gymId, function () use ($gym, $gymId, $userId, $goCardless, $stripe) {
            if ($goCardless) {
                $this->stopGoCardless($gym, $gymId, $userId);
            }
            if ($stripe) {
                $this->stopStripe($gym, $gymId, $userId);
            }
        });
    }

    private function stopGoCardless(Gym $gym, int $gymId, int $userId): void
    {
        $mandate = $this->liveSubscriptionProfile($gymId, $userId, 'gocardless');
        if (! $mandate) {
            return;
        }

        $subscriptionId = trim((string) $mandate->provider_subscription_id);
        $outcome = self::OUTCOME_CANCELLED;

        try {
            app(GoCardlessBillingService::class)->cancelSubscriptionForProfile($gym, $mandate);
        } catch (\Throwable $e) {
            $outcome = $this->goCardlessOutcome($e);

            if ($outcome !== self::OUTCOME_ALREADY_STOPPED) {
                Log::warning('Member delete refused: GoCardless subscription could not be cancelled', [
                    'gym_id' => $gymId,
                    'user_id' => $userId,
                    'subscription_id' => $subscriptionId,
                    'not_found_in_connected_account' => $outcome === self::OUTCOME_NOT_FOUND,
                    'already_stopped' => $this->stopped,
                    'error' => $e->getMessage(),
                ]);

                $earlierStop = $this->stopped !== [];

                throw match (true) {
                    ! $this->isConnected($gymId, 'gocardless') => MemberBillingStillActiveException::goCardlessNotConnected($earlierStop),
                    $outcome === self::OUTCOME_NOT_FOUND => MemberBillingStillActiveException::goCardlessNotFound($earlierStop),
                    default => MemberBillingStillActiveException::goCardless($earlierStop),
                };
            }
        }

        $alreadyStopped = $outcome === self::OUTCOME_ALREADY_STOPPED;

        // cancelSubscriptionForProfile marks the profile itself; a
        // subscription GoCardless had already stopped is marked here.
        $mandate->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

        // Older code reads the subscription id off the membership row.
        Membership::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->where('gocardless_subscription_id', $subscriptionId)
            ->update(['gocardless_subscription_id' => null]);

        $this->stopped[] = 'gocardless '.$subscriptionId;

        Log::info($alreadyStopped
            ? 'GoCardless subscription was already stopped when deleting a member'
            : 'GoCardless subscription cancelled before deleting a member', [
                'gym_id' => $gymId,
                'user_id' => $userId,
                'subscription_id' => $subscriptionId,
            ]);
    }

    private function stopStripe(Gym $gym, int $gymId, int $userId): void
    {
        $card = $this->liveSubscriptionProfile($gymId, $userId, 'stripe');
        if (! $card) {
            return;
        }

        $subscriptionId = trim((string) $card->provider_subscription_id);
        $outcome = self::OUTCOME_CANCELLED;

        try {
            app(StripeMemberBillingService::class)->cancelSubscription($gym, $subscriptionId);
        } catch (\Throwable $e) {
            $outcome = $this->stripeOutcome($gym, $subscriptionId, $e);

            if ($outcome !== self::OUTCOME_ALREADY_STOPPED) {
                Log::warning('Member delete refused: Stripe subscription could not be cancelled', [
                    'gym_id' => $gymId,
                    'user_id' => $userId,
                    'subscription_id' => $subscriptionId,
                    'not_found_in_connected_account' => $outcome === self::OUTCOME_NOT_FOUND,
                    'already_stopped' => $this->stopped,
                    'error' => $e->getMessage(),
                ]);

                $earlierStop = $this->stopped !== [];

                throw match (true) {
                    ! $this->isConnected($gymId, 'stripe') => MemberBillingStillActiveException::stripeNotConnected($earlierStop),
                    $outcome === self::OUTCOME_NOT_FOUND => MemberBillingStillActiveException::stripeNotFound($earlierStop),
                    default => MemberBillingStillActiveException::stripe($earlierStop),
                };
            }
        }

        $alreadyStopped = $outcome === self::OUTCOME_ALREADY_STOPPED;

        $card->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

        $this->stopped[] = 'stripe '.$subscriptionId;

        Log::info($alreadyStopped
            ? 'Stripe subscription was already stopped when deleting a member'
            : 'Stripe subscription cancelled before deleting a member', [
                'gym_id' => $gymId,
                'user_id' => $userId,
                'subscription_id' => $subscriptionId,
            ]);
    }

    /**
     * GoCardless refuses to cancel a subscription that is already cancelled
     * or finished (cancellation_failed), so it is not collecting. A 404 is
     * reported separately: GoCardless keeps cancelled subscriptions, so it
     * means the subscription is in another organisation or environment.
     */
    private function goCardlessOutcome(\Throwable $e): string
    {
        if ($e instanceof InvalidStateException) {
            return in_array('cancellation_failed', $this->goCardlessReasons($e), true)
                ? self::OUTCOME_ALREADY_STOPPED
                : self::OUTCOME_FAILED;
        }

        if ($e instanceof InvalidApiUsageException
            && ((int) $e->getCode() === 404 || in_array('resource_not_found', $this->goCardlessReasons($e), true))) {
            return self::OUTCOME_NOT_FOUND;
        }

        return self::OUTCOME_FAILED;
    }

    /**
     * @return array<int, string>
     */
    private function goCardlessReasons(InvalidStateException|InvalidApiUsageException $e): array
    {
        $errors = $e->getErrors();
        if (! is_iterable($errors)) {
            return [];
        }

        $reasons = [];
        foreach ($errors as $error) {
            $reasons[] = strtolower(trim((string) data_get($error, 'reason', '')));
        }

        return $reasons;
    }

    /**
     * Stripe errors when asked to cancel a subscription that is already
     * cancelled. It only counts as stopped once Stripe shows it cancelled on
     * the connected account. Stripe keeps cancelled subscriptions, so one it
     * cannot find is in another account and is reported separately.
     */
    private function stripeOutcome(Gym $gym, string $subscriptionId, \Throwable $e): string
    {
        if (! $e instanceof InvalidRequestException) {
            return self::OUTCOME_FAILED;
        }

        // Stripe may answer a cancel of a subscription that is already
        // cancelled with a 404, the same answer it gives for one held in a
        // different account. Only a read of the subscription on this account
        // tells the two apart, so a 404 here is never enough on its own.
        try {
            $subscription = app(StripeMemberBillingService::class)
                ->retrieveForDisplay($gym, 'subscriptions', $subscriptionId);
        } catch (InvalidRequestException $lookup) {
            return $this->stripeResourceMissing($lookup) ? self::OUTCOME_NOT_FOUND : self::OUTCOME_FAILED;
        } catch (\Throwable) {
            return self::OUTCOME_FAILED;
        }

        $status = strtolower(trim((string) ($subscription->status ?? '')));

        return in_array($status, self::STRIPE_STOPPED_STATUSES, true)
            ? self::OUTCOME_ALREADY_STOPPED
            : self::OUTCOME_FAILED;
    }

    private function stripeResourceMissing(InvalidRequestException $e): bool
    {
        return strtolower(trim((string) $e->getStripeCode())) === 'resource_missing'
            || (int) $e->getHttpStatus() === 404;
    }

    private function isConnected(int $gymId, string $provider): bool
    {
        return GymPaymentConnection::findForGym($gymId, $provider, 'connected') !== null;
    }

    /**
     * Run with the given gym as the current tenant, then switch back.
     *
     * The callback must only act on the Gym it was given. The cancel paths
     * take the Gym as a parameter; the switch is there so the gym-scoped
     * provider connection lookup finds that gym's connection. The cached
     * current gym model is dropped on each switch so it follows along.
     */
    private function asGym(int $gymId, callable $callback): void
    {
        $current = app()->has('current_gym') ? app('current_gym') : null;
        $currentId = is_object($current) ? (int) $current->id : (is_numeric($current) ? (int) $current : null);

        if ($currentId === null || $currentId === $gymId) {
            $callback();

            return;
        }

        TenantContext::setCurrentGym($gymId);
        app()->forgetInstance('current_gym_model');

        try {
            $callback();
        } finally {
            TenantContext::setCurrentGym($currentId);
            app()->forgetInstance('current_gym_model');
        }
    }

    private function liveSubscriptionProfile(int $gymId, int $userId, string $provider): ?MemberBillingProfile
    {
        $profile = MemberBillingProfile::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('user_id', $userId)
            ->where('provider', $provider)
            ->first();

        if (! $profile || trim((string) $profile->provider_subscription_id) === '') {
            return null;
        }

        $status = strtolower(trim((string) $profile->subscription_status));

        return in_array($status, self::STOPPED_STATUSES, true) ? null : $profile;
    }
}
