<?php

namespace App\Services;

use App\Exceptions\MembershipException;
use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Notifications\ContractFinishedNotification;
use GoCardlessPro\Core\Exception\InvalidApiUsageException;
use GoCardlessPro\Core\Exception\InvalidStateException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\Exception\InvalidRequestException;

/**
 * Takes the money for one membership that is due, and tries again later for
 * one whose last attempt failed.
 *
 * The nightly billing job calls this for every automatic membership whose due
 * date has arrived; the member portal calls it the moment a member adds a
 * card or Direct Debit while they owe a period. It knows about the two ways a
 * gym can take money without the member present — a GoCardless mandate and a
 * saved Stripe card — and hands the outcome to MembershipBillingStateService.
 */
class MembershipRenewalChargeService
{
    public const OUTCOME_CHARGED = 'charged';
    public const OUTCOME_FAILED = 'failed';
    public const OUTCOME_NO_METHOD = 'no_method';
    public const OUTCOME_DEFERRED = 'deferred';
    public const OUTCOME_ENDED = 'ended';
    public const OUTCOME_SKIPPED = 'skipped';

    /**
     * Billing profile metadata key: the Stripe subscription was told to
     * cancel at the end of the last period a contract owes. Its
     * customer.subscription.deleted webhook is then expected, and does not
     * ask the member for a new card.
     */
    public const PROFILE_STOPS_AT_CONTRACT_END = 'stops_at_contract_end';

    /** Why a GoCardless or Stripe subscription could not be stopped. */
    public const STOP_FAILED = 'failed';
    public const STOP_NOT_CONNECTED = 'not_connected';
    public const STOP_NOT_FOUND = 'not_found';

    public function __construct(
        private readonly MembershipBillingStateService $billingState,
        private readonly StripeMemberBillingService $stripe,
        private readonly ?GoCardlessService $goCardless = null,
    ) {}

    /**
     * Charge a membership whose next due date has arrived.
     */
    public function chargeDueMembership(Membership $membership): string
    {
        $membership->loadMissing(['membershipPlan', 'user', 'gym']);
        $plan = $membership->membershipPlan;

        if (! $plan instanceof MembershipPlan || ! $membership->auto_renew || $membership->status !== Membership::STATUS_ACTIVE) {
            return self::OUTCOME_SKIPPED;
        }

        // A member who still owes a period is not charged for the next one on
        // top; the retry sweep and the kiosk/portal payment paths own that.
        if ($membership->isPastDue()) {
            return self::OUTCOME_SKIPPED;
        }

        // Ended, or not ended because its subscription could not be stopped:
        // either way nothing is charged on top.
        $contractOutcome = $this->endContractIfFinished($membership, $plan);
        if ($contractOutcome !== null) {
            return $contractOutcome;
        }

        if ($this->holdContractToItsEnd($membership, $plan)) {
            return self::OUTCOME_SKIPPED;
        }

        // A member back from a pause whose new Direct Debit subscription has
        // not started yet. The request for it may have reached GoCardless
        // even though we never heard back, and that subscription would
        // collect as well, so the mandate is not charged here. The nightly
        // run's restart step has just tried to start it; this only reads,
        // so GoCardless is not asked a second time tonight.
        if (app(MembershipService::class)->subscriptionRestartHoldsCharges($membership)) {
            return self::OUTCOME_DEFERRED;
        }

        $dueDate = ($membership->next_billing_date ?? today())->copy()->startOfDay();
        [$periodStart, $periodEnd] = $plan->billingPeriodWindow($dueDate, MembershipPlan::billingDayFor($membership));

        $covering = $this->paymentCoveringDueDate($membership, $periodStart, $periodEnd);
        if ($covering !== null) {
            $this->advanceNextDue($membership, $this->coveredUntil($covering, $dueDate, $periodEnd), $periodStart);

            return self::OUTCOME_SKIPPED;
        }

        $method = $this->billingState->paymentMethodOnFile($membership);
        $this->mirrorProviderIdsOntoMembership($membership, $method);

        // A live provider subscription collects on its own schedule; we only
        // record what its webhooks tell us.
        if ($this->hasLiveProviderSubscription($membership, $method)) {
            return self::OUTCOME_DEFERRED;
        }

        if (self::renewalPrice($membership, $plan) <= 0) {
            $this->advanceNextDue($membership, $periodEnd, $periodStart);

            return self::OUTCOME_SKIPPED;
        }

        if ($method === null) {
            // Members whose due date is long gone were already being turned
            // away as overdue; only a fresh failure is worth an email.
            $notify = $dueDate->gte(today()->subDays(MembershipBillingStateService::QUIET_STALE_DAYS));
            $this->billingState->recordMissingPaymentMethod($membership, $periodStart, $periodEnd, $notify);

            return self::OUTCOME_NO_METHOD;
        }

        $payment = $this->createPendingPayment($membership, $plan, $periodStart, $periodEnd, $method, 1);

        return $this->attempt($membership, $payment, $method);
    }

    /**
     * Whether this membership's next period will be taken by itself, by card
     * (Stripe) or Direct Debit (GoCardless), with nobody at the kiosk or the
     * desk: the same tests chargeDueMembership() runs, read without charging
     * anything. The sign-in screen says "Renews on" only when this is true;
     * anything else is still an expiry date.
     */
    public function willChargeNextPeriodAutomatically(Membership $membership): bool
    {
        return $this->automaticPaymentProvider($membership) !== null;
    }

    /**
     * What takes this membership's next period by itself: 'gocardless' for
     * Direct Debit or 'stripe' for a card. Null when nothing will, so the
     * member pays at the gym, or when they are behind and owe a period, which
     * they can still pay in person.
     *
     * The kiosk, the till, the staff Pay & Renew and the member portal take
     * no money for a membership with one of these: the Direct Debit or card
     * collects the period anyway, so the member paid for it twice.
     */
    public function automaticPaymentProvider(Membership $membership): ?string
    {
        if (! $membership->auto_renew
            || $membership->status !== Membership::STATUS_ACTIVE
            || $membership->isPastDue()
            || $membership->next_billing_date === null) {
            return null;
        }

        // Read whole: kiosk paths load the plan with a handful of columns.
        $plan = MembershipPlan::query()->find((int) $membership->membership_plan_id);
        if (! $plan instanceof MembershipPlan || self::renewalPrice($membership, $plan) <= 0) {
            return null;
        }

        // A contract that ends at its term is closed, not charged, on the day.
        // A due date a short month or a time zone pulled a few days before
        // that day is not charged either (holdContractToItsEnd).
        if ($this->contractOwesNothingFrom($membership, $plan, $membership->next_billing_date)) {
            return null;
        }

        // Back from a pause with the Direct Debit subscription not started:
        // nothing takes the next period until it does, and it may keep
        // failing, so the member is not told it renews.
        if (app(MembershipService::class)->subscriptionRestartHoldsCharges($membership)) {
            return null;
        }

        // A saved card or a live mandate is charged by the sweep; a provider
        // subscription still running collects on its own.
        $method = $this->billingState->paymentMethodOnFile($membership);

        return $method['provider'] ?? $this->liveProviderSubscriptionProvider($membership, null);
    }

    /**
     * Why money for this membership is not taken at the till or the desk,
     * or null when it can be. Taking it switched a Direct Debit signup over
     * to paying at the gym while GoCardless went on collecting.
     */
    public function inPersonPaymentRefusal(Membership $membership): ?MembershipException
    {
        $provider = $this->automaticPaymentProvider($membership);

        return $provider === null ? null : MembershipException::paysAutomatically($provider);
    }

    /**
     * What one period costs this member. A member still inside a contract
     * pays no more than the price they signed at (price_paid): charging the
     * plan's current price meant an owner editing a plan from £30 to £35
     * raised contracts signed at £30 at their next due date. A price cut
     * still reaches them, and a plan made free stays free. Once the term is
     * up, and for rolling members, the plan's current price is charged, as
     * it always was. A membership with no price of its own (0, the column's
     * default) pays the plan's price.
     */
    public static function renewalPrice(Membership $membership, ?MembershipPlan $plan): float
    {
        $own = round((float) ($membership->price_paid ?? 0), 2);
        if (! $plan instanceof MembershipPlan) {
            return max(0.0, $own);
        }

        $planPrice = round((float) $plan->price, 2);

        if ($own > 0 && $plan->isContract() && $membership->hasMinimumContractTermRemaining()) {
            return min($own, $planPrice);
        }

        return $planPrice;
    }

    /**
     * Try again for a membership stuck on a failed payment whose retry clock
     * has run down, or which failed only because there was nothing to charge
     * and now there is. Returns null when there was nothing to retry.
     */
    public function retryOutstanding(Membership $membership, bool $force = false, ?Payment $only = null): ?string
    {
        $membership->loadMissing(['membershipPlan', 'user', 'gym']);

        if ($membership->status !== Membership::STATUS_ACTIVE || ! $membership->auto_renew) {
            return null;
        }

        // The ledger's Retry button names the row the owner pressed it on
        // (card charges only). Anything else (the nightly sweep, a card
        // saved in the portal, a switch to automatic renewal) leaves a
        // Direct Debit the member charged back alone: taking disputed money
        // again without asking invites another claim and another fee. The
        // member pays for that period at the gym or in the portal.
        $failed = $only !== null
            ? $this->billingState->openRecurringPayments($membership)
                ->first(fn (Payment $payment): bool => (int) $payment->id === (int) $only->id
                    && $payment->status === 'failed'
                    && $this->isOurAttempt($payment))
            : $this->billingState->openRecurringPayments($membership)
                ->first(fn (Payment $payment): bool => $payment->status === 'failed'
                    && $this->isOurAttempt($payment)
                    && ! $payment->wasChargedBack());

        if (! $failed) {
            return null;
        }

        if (! $force) {
            if ($failed->next_retry_at === null || $failed->next_retry_at->isFuture()) {
                return null;
            }

            if (! $failed->canBeRetried() && $failed->failure_code !== MembershipBillingStateService::CODE_NO_PAYMENT_METHOD) {
                return null;
            }
        }

        $method = $this->billingState->paymentMethodOnFile($membership);
        if ($method === null) {
            // Still nothing to charge. Push the clock on so the sweep does not
            // spin on it every night; the member has been told what to do.
            $failed->forceFill(['next_retry_at' => now()->addDay()])->saveQuietly();

            return self::OUTCOME_NO_METHOD;
        }

        $plan = $membership->membershipPlan;
        if (! $plan instanceof MembershipPlan) {
            return null;
        }

        $periodStart = $failed->billing_period_start?->copy()->startOfDay() ?? today();
        $periodEnd = $failed->billing_period_end ?? $plan->billingPeriodWindow($periodStart, MembershipPlan::billingDayFor($membership))[1];
        $attemptNumber = (int) $failed->retry_count + 1;

        // Claiming the failed row, making the new one and linking the two is
        // one step. If the insert failed after the claim, the only failed row
        // was left cancelled with nothing replacing it, and every retry path
        // (nightly, portal, ledger) stopped trying that period without a
        // word. The charge itself is made after this commits, so no
        // provider call is held inside the database transaction.
        $payment = DB::transaction(function () use ($membership, $plan, $periodStart, $periodEnd, $method, $attemptNumber, $failed): ?Payment {
            // Take the failed row out of play before charging, and only if it
            // is still failed. Two presses of Retry (or Retry racing the
            // nightly sweep) would otherwise each make a new row and each
            // charge the card.
            $claimed = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($failed->getKey())
                ->where('status', 'failed')
                ->update(['status' => 'cancelled', 'next_retry_at' => null]);

            if ($claimed === 0) {
                return null;
            }

            // Each attempt is its own row: Stripe's idempotency key follows
            // the row, and the failed row keeps its decline for the record.
            $payment = $this->createPendingPayment($membership, $plan, $periodStart, $periodEnd, $method, $attemptNumber, $failed);

            $failed->forceFill([
                'status' => 'cancelled',
                'next_retry_at' => null,
                'metadata' => array_merge(is_array($failed->metadata) ? $failed->metadata : [], [
                    'superseded_by_payment_id' => $payment->id,
                    'superseded_at' => now()->toIso8601String(),
                ]),
            ])->saveQuietly();

            return $payment;
        });

        if (! $payment instanceof Payment) {
            return null;
        }

        return $this->attempt($membership, $payment, $method);
    }

    /**
     * Charges we started ourselves, as opposed to a provider subscription's.
     */
    private function isOurAttempt(Payment $payment): bool
    {
        return (string) data_get($payment->metadata, 'charge_mode') === StripeMemberBillingService::CHARGE_MODE_OFF_SESSION;
    }

    /**
     * @param array{provider: string, label: string, profile: MemberBillingProfile} $method
     */
    private function attempt(Membership $membership, Payment $payment, array $method): string
    {
        if ($method['provider'] === 'stripe') {
            if ($this->stripe->chargeSavedCard($membership, $payment, $method['profile'])) {
                // chargeSavedCard marks the row paid, and Payment::markAsSuccessful
                // already recorded it on the membership and sent the "payment
                // received" event. Sending it again here told the gym twice.
                $this->billingState->recordSuccess($membership, $payment->fresh() ?? $payment, fireEvent: false);

                return self::OUTCOME_CHARGED;
            }

            $fresh = $payment->fresh() ?? $payment;
            if ($fresh->status === 'failed') {
                $this->billingState->recordFailure($fresh, (string) $fresh->failure_reason);

                return self::OUTCOME_FAILED;
            }

            // Processing: leave it pending; the next sweep or a webhook settles it.
            $this->advanceNextDue($membership, $payment->billing_period_end, $payment->billing_period_start);

            return self::OUTCOME_CHARGED;
        }

        return $this->attemptDirectDebit($membership, $payment, $method['profile']);
    }

    private function attemptDirectDebit(Membership $membership, Payment $payment, MemberBillingProfile $profile): string
    {
        $gym = $membership->gym;
        $mandateId = trim((string) $profile->provider_mandate_id);

        if (! $this->goCardless || ! $gym || $mandateId === '') {
            $payment->markAsFailed('Direct Debit is not available for this gym.', 'GOCARDLESS_UNAVAILABLE');
            $this->billingState->recordFailure($payment, 'Direct Debit is not available for this gym.');

            return self::OUTCOME_FAILED;
        }

        try {
            $result = $this->goCardless->createPaymentForMandate(
                $gym,
                $mandateId,
                (float) $payment->amount,
                'Membership - ' . (string) ($membership->membershipPlan?->name ?? 'renewal'),
                (int) $membership->user_id,
                (int) $payment->id,
                array_filter([
                    'provider_customer_id' => $profile->provider_customer_id,
                    'payment_uuid' => $payment->uuid,
                ], static fn ($value): bool => $value !== null && $value !== ''),
                (string) ($payment->currency ?: ''),
                'renewal:' . $payment->uuid,
            );

            $providerId = is_object($result) ? (string) ($result->id ?? '') : (string) ($result['id'] ?? '');

            $payment->forceFill([
                'status' => 'pending',
                'provider_payment_id' => $providerId !== '' ? $providerId : null,
                'provider_customer_id' => $profile->provider_customer_id,
                'provider_mandate_id' => $mandateId,
            ])->save();

            // The Direct Debit will settle in a few days; the due date moves on
            // now and comes back if GoCardless reports a failure.
            $this->advanceNextDue($membership, $payment->billing_period_end, $payment->billing_period_start);

            return self::OUTCOME_CHARGED;
        } catch (\Throwable $e) {
            Log::warning('GoCardless membership charge failed', [
                'membership_id' => $membership->id,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);

            $payment->markAsFailed('Direct Debit could not be set up: ' . $e->getMessage(), 'GOCARDLESS_ERROR');
            $this->billingState->recordFailure($payment, 'Direct Debit could not be set up: ' . $e->getMessage());

            return self::OUTCOME_FAILED;
        }
    }

    /**
     * @param array{provider: string, label: string, profile: MemberBillingProfile} $method
     */
    private function createPendingPayment(
        Membership $membership,
        MembershipPlan $plan,
        Carbon $periodStart,
        Carbon $periodEnd,
        array $method,
        int $attemptNumber,
        ?Payment $retryOf = null,
    ): Payment {
        $profile = $method['profile'];
        $isCard = $method['provider'] === 'stripe';

        return Payment::query()->create([
            'gym_id' => (int) $membership->gym_id,
            'membership_id' => (int) $membership->id,
            'user_id' => (int) $membership->user_id,
            'payment_method' => $isCard ? 'card' : 'direct_debit',
            'payment_provider' => $isCard ? 'stripe' : 'gocardless',
            'provider_customer_id' => $profile->provider_customer_id,
            'provider_mandate_id' => $isCard ? null : $profile->provider_mandate_id,
            'amount' => (float) ($retryOf?->amount ?? self::renewalPrice($membership, $plan)),
            'currency' => strtoupper((string) ($retryOf?->currency ?: $plan->currency ?: 'GBP')),
            'status' => 'pending',
            'scheduled_date' => $periodStart->toDateString(),
            'is_recurring' => true,
            'billing_period_start' => $periodStart->copy()->startOfDay(),
            'billing_period_end' => $periodEnd,
            'retry_count' => max(0, $attemptNumber - 1),
            'metadata' => array_filter([
                'charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION,
                'source' => 'process_billing',
                'attempt' => $attemptNumber,
                'retry_of_payment_id' => $retryOf?->id,
                'plan_name' => (string) $plan->name,
            ], static fn ($value): bool => $value !== null && $value !== ''),
        ]);
    }

    /**
     * A contract set to end when its term is up has reached that date: stop
     * charging, end the membership and tell the member.
     *
     * The membership ends only once the member's GoCardless or Stripe
     * subscription has stopped. Ending it while the subscription could not
     * be stopped turned the member away as expired while a payment was
     * still taken every month, and nothing tried to stop it again: the
     * nightly run never picks up an expired membership. Left active, it
     * comes back here on each run while it is due, and the stop is tried
     * again. A payment that arrives meanwhile moves the due date on, and
     * stopCollectingAfterLastContractPayment() tries the stop when it is
     * recorded. Staff are told once in the membership's history.
     *
     * Left active, the membership keeps auto_renew on and cannot be
     * cancelled by staff until the subscription stops, the same as the
     * cancel and pause flows. The door still refuses the member once their
     * paid time runs out. When the gym's account is not connected, support
     * marks the subscription stopped (members:mark-billing-stopped)
     * after the gym cancels it in GoCardless or Stripe.
     *
     * @return string|null OUTCOME_ENDED, OUTCOME_DEFERRED while a subscription
     *                     still collects, or null when the contract has not
     *                     reached its end
     */
    private function endContractIfFinished(Membership $membership, MembershipPlan $plan): ?string
    {
        if (! $plan->endsAfterContract()) {
            return null;
        }

        $contractEnd = $membership->minimumContractEndDate();
        if (! $contractEnd instanceof Carbon || $contractEnd->gt(today())) {
            return null;
        }

        $subscriptionIdOnMembership = $membership->gocardless_subscription_id;
        $failures = [];

        try {
            $failures = $this->cancelProviderSubscriptions($membership);
            $stillCollecting = app(MembershipRenewalPreferenceService::class)->providersStillCollecting($membership);
        } catch (\Throwable $e) {
            Log::warning('Could not stop the subscription at the end of a contract', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
            $stillCollecting = ['error'];
        }

        // Stripe was already told to stop at the end of the last period the
        // contract owes, so it raises no further invoice even when tonight's
        // cancel did not get through.
        $stillCollecting = array_values(array_filter(
            $stillCollecting,
            fn (string $provider): bool => ! ($provider === 'stripe' && $this->stripeStopsAtContractEnd($membership)),
        ));

        if ($stillCollecting !== []) {
            // cancelProviderSubscriptions() clears this even when the cancel
            // failed. Put back while the Direct Debit is still collecting (or
            // we could not tell), so staff can see which one it is. Not when
            // only Stripe is left: a stopped Direct Debit is not collecting.
            $directDebitMayCollect = in_array('gocardless', $stillCollecting, true) || in_array('error', $stillCollecting, true);
            if ($directDebitMayCollect && $subscriptionIdOnMembership && ! $membership->gocardless_subscription_id) {
                $membership->forceFill(['gocardless_subscription_id' => $subscriptionIdOnMembership])->save();
            }

            $provider = in_array($stillCollecting[0], ['gocardless', 'stripe'], true) ? $stillCollecting[0] : null;

            Log::warning('Contract not ended: the member\'s subscription is still collecting', [
                'membership_id' => $membership->id,
                'contract_ends_at' => $contractEnd->toDateString(),
                'still_collecting' => $stillCollecting,
                'why' => $failures,
            ]);

            $this->recordContractNotEnded(
                $membership,
                $contractEnd,
                $provider,
                $provider !== null ? ($failures[$provider] ?? self::STOP_FAILED) : self::STOP_FAILED,
            );

            return self::OUTCOME_DEFERRED;
        }

        // The day the membership stopped. That is the contract end, unless
        // the member had paid past it (a Direct Debit subscription that took
        // one more payment), when they kept the time they paid for and the
        // membership stopped when it ran out.
        $endedOn = $contractEnd->copy();
        $paidUntil = $membership->next_billing_date?->copy()->startOfDay();
        if ($paidUntil instanceof Carbon && $paidUntil->gt($endedOn)) {
            $endedOn = $paidUntil->min(today());
        }

        $membership->forceFill([
            'status' => Membership::STATUS_EXPIRED,
            'expired_at' => now(),
            'end_date' => $endedOn->toDateString(),
            'next_billing_date' => null,
            'auto_renew' => false,
            'billing_state' => Membership::BILLING_OK,
        ])->save();

        $membership->membershipPlan?->decrementMemberCount();

        $member = $membership->user;
        if ($member && is_string($member->email) && trim($member->email) !== '') {
            try {
                $member->notify(new ContractFinishedNotification($membership));
            } catch (\Throwable $e) {
                Log::warning('Contract finished email failed', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        Log::info('Contract membership ended at term', [
            'membership_id' => $membership->id,
            'contract_ends_at' => $contractEnd->toDateString(),
        ]);

        return self::OUTCOME_ENDED;
    }

    /**
     * stopCollectingAfterLastContractPayment() set the member's Stripe
     * subscription to cancel at the end of the last period the contract
     * owes, and it is still that subscription.
     */
    private function stripeStopsAtContractEnd(Membership $membership): bool
    {
        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
        $subscriptionId = trim((string) $profile?->provider_subscription_id);

        return $subscriptionId !== ''
            && (string) data_get($profile->metadata, self::PROFILE_STOPS_AT_CONTRACT_END.'.subscription_id') === $subscriptionId;
    }

    /**
     * One entry in the membership's history, the first night a contract
     * could not be ended, saying what staff can do. Later tries add no
     * other.
     */
    private function recordContractNotEnded(Membership $membership, Carbon $contractEnd, ?string $provider, string $why): void
    {
        try {
            $alreadyRecorded = AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
                ->where('new_values->contract_end_blocked', true)
                ->exists();

            if ($alreadyRecorded) {
                return;
            }

            $service = match ($provider) {
                'gocardless' => 'GoCardless',
                'stripe' => 'Stripe',
                default => 'GoCardless or Stripe',
            };
            $payments = match ($provider) {
                'gocardless' => 'Direct Debit',
                'stripe' => 'card subscription',
                default => 'Direct Debit or card subscription',
            };

            $notes = 'The contract ended on '.$contractEnd->format('j M Y').", but we could not stop the member's {$payments} with {$service}, so the membership has not been ended. "
                .match ($why) {
                    self::STOP_NOT_CONNECTED => "{$service} is not connected. Reconnect it in Settings, or cancel the {$payments} in your {$service} account and ask our support team to mark it as stopped. ",
                    self::STOP_NOT_FOUND => "It may have been set up in a different {$service} account. Cancel it there and ask our support team to mark it as stopped. ",
                    default => '',
                }
                .'We keep trying to stop it, and end the membership once it has stopped.';

            AuditLog::query()->create([
                'gym_id' => $membership->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => AuditLog::EVENT_MEMBERSHIP_CHANGE,
                'old_values' => ['status' => $membership->status],
                'new_values' => [
                    'status' => $membership->status,
                    'contract_end_blocked' => true,
                    'contract_ends_at' => $contractEnd->toDateString(),
                    'still_collecting' => $provider,
                    'gocardless_subscription_id' => $membership->gocardless_subscription_id,
                ],
                'user_agent' => 'System: nightly billing run',
                'notes' => $notes,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record a contract that could not be ended', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * A contract that ends when its term is up, due on a date a short month
     * pulled forward: a member who joined on the 31st was moved to the 28th in
     * February and stayed there, so the charge on 28 Jan would be a 13th
     * payment for a 12-month contract ending on 31 Jan. Put back on the
     * billing day, that due date is the contract end, so nothing more is
     * owed. The same goes for a due date the day before the end
     * (contractOwesNothingFrom). The member keeps coming in until the
     * contract end, and the run on that day ends it the usual way.
     */
    private function holdContractToItsEnd(Membership $membership, MembershipPlan $plan): bool
    {
        if (! $plan->endsAfterContract() || ! $membership->next_billing_date instanceof Carbon) {
            return false;
        }

        $contractEnd = $membership->minimumContractEndDate();
        if (! $contractEnd instanceof Carbon) {
            return false;
        }

        $due = $membership->next_billing_date->copy()->startOfDay();
        $billingDay = MembershipPlan::billingDayFor($membership);
        if ($due->gte($contractEnd) || ! $this->contractOwesNothingFrom($membership, $plan, $due)) {
            return false;
        }

        // Already paid for. A Direct Debit subscription set up before this
        // rule counted a 13th collection, and GoCardless takes it on the
        // 28th whatever we do here. Held back to the contract end, the
        // member would be let go on the 31st with the month they paid for
        // still to run. The usual path keeps them in until the paid period
        // ends, and the contract is closed then.
        [$periodStart, $periodEnd] = $plan->billingPeriodWindow($due, $billingDay);
        if ($this->paymentCoveringDueDate($membership, $periodStart, $periodEnd) !== null) {
            return false;
        }

        $membership->forceFill(['next_billing_date' => $contractEnd->toDateString()])->save();

        Log::info('Contract not charged for a period that starts after its term', [
            'membership_id' => $membership->id,
            'due_date' => $due->toDateString(),
            'contract_ends_at' => $contractEnd->toDateString(),
        ]);

        return true;
    }

    /**
     * Whether this member's contract, if it ends at its term, owes nothing
     * for a period that starts on $due (MembershipPlan::contractOwesNothingFrom).
     */
    private function contractOwesNothingFrom(Membership $membership, MembershipPlan $plan, ?Carbon $due): bool
    {
        $contractEnd = $membership->minimumContractEndDate();

        return $due instanceof Carbon
            && $contractEnd instanceof Carbon
            && $plan->contractOwesNothingFrom($due, $contractEnd, MembershipPlan::billingDayFor($membership));
    }

    /**
     * A contract that ends at its term has just been paid for the last
     * period it owes: stop the member's card or Direct Debit subscription
     * from taking anything after it. Called by the Stripe and GoCardless
     * webhooks once a payment is recorded.
     *
     * Stripe is told to cancel at the end of the period just paid. The member
     * keeps the time they paid for, and Stripe raises no further invoice.
     * Waiting for the nightly run to cancel it on the contract end date was
     * not enough: Stripe renews at the time of day the member signed up, and
     * that can come before the run (a gym west of UTC, or a sign-up just
     * after midnight UTC), so a 12-month contract paid 13 times.
     *
     * A Direct Debit subscription is cancelled. The payment just confirmed is
     * kept, and GoCardless cancels a later payment it has made and not yet
     * sent to the bank: the 13th payment of a subscription set up before
     * collections were counted on the billing day.
     *
     * Nothing is stopped while a payment for a period the contract still
     * owes is open. GoCardless makes a subscription's payments before their
     * charge dates, and cancelling the subscription would cancel that one
     * too.
     *
     * Best effort: a failure is logged. It is tried again after the next
     * payment, and the nightly run tries on the contract's end date and
     * ends the contract once nothing is collecting.
     */
    public function stopCollectingAfterLastContractPayment(Membership $membership, string $provider): void
    {
        try {
            $membership->loadMissing(['membershipPlan', 'gym']);
            $plan = $membership->membershipPlan;
            $gym = $membership->gym;

            if (! $plan instanceof MembershipPlan
                || ! $gym instanceof Gym
                || ! in_array($provider, ['stripe', 'gocardless'], true)
                || $membership->status !== Membership::STATUS_ACTIVE
                || ! $membership->auto_renew
                || ! MemberBillingProfile::storageReady()
                || ! $this->contractOwesNothingFrom($membership, $plan, $membership->next_billing_date)) {
                return;
            }

            $profile = MemberBillingProfile::findForGymMember((int) $gym->id, (int) $membership->user_id, $provider);
            $subscriptionId = trim((string) $profile?->provider_subscription_id);
            $status = strtolower(trim((string) $profile?->subscription_status));
            if (! $profile || $subscriptionId === '' || in_array($status, ['cancelled', 'canceled', 'expired', 'finished', 'incomplete_expired'], true)) {
                return;
            }

            $stillOwed = $this->billingState->openRecurringPayments($membership)
                ->first(function (Payment $payment) use ($membership, $plan): bool {
                    $periodStart = $payment->billing_period_start ?? $payment->scheduled_date;
                    $periodStart = $periodStart instanceof \DateTimeInterface ? Carbon::instance($periodStart) : null;

                    return ! $this->contractOwesNothingFrom($membership, $plan, $periodStart);
                });
            if ($stillOwed instanceof Payment) {
                Log::info('Subscription left running at the end of a contract: a payment it owes is still open', [
                    'membership_id' => $membership->id,
                    'provider' => $provider,
                    'payment_id' => $stillOwed->id,
                ]);

                return;
            }

            $contractEnd = $membership->minimumContractEndDate();

            if ($provider === 'stripe') {
                if ((string) data_get($profile->metadata, self::PROFILE_STOPS_AT_CONTRACT_END . '.subscription_id') === $subscriptionId) {
                    return;
                }

                $this->stripe->cancelSubscriptionAtPeriodEnd($gym, $subscriptionId);

                $metadata = is_array($profile->metadata) ? $profile->metadata : [];
                $metadata[self::PROFILE_STOPS_AT_CONTRACT_END] = [
                    'subscription_id' => $subscriptionId,
                    'membership_id' => (int) $membership->id,
                    'contract_ends_at' => $contractEnd?->toDateString(),
                    'at' => now()->toIso8601String(),
                ];
                $profile->forceFill(['metadata' => $metadata])->save();
            } else {
                if ($this->stopGoCardlessSubscription($gym, $profile, $membership) !== null) {
                    return;
                }

                $this->dropCollectionsCancelledWithSubscription($membership, $subscriptionId);
            }

            Log::info('Subscription stopped after the last payment a contract owes', [
                'membership_id' => $membership->id,
                'provider' => $provider,
                'subscription_id' => $subscriptionId,
                'contract_ends_at' => $contractEnd?->toDateString(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not stop a subscription after the last payment a contract owes; the nightly run ends the contract on its date', [
                'membership_id' => $membership->id,
                'provider' => $provider,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Stop whatever the providers have running for this member. Best effort:
     * a failure is logged and returned, not thrown. Callers that must not go
     * on while money is still being taken check what is still running
     * afterwards.
     *
     * A subscription the provider says is already cancelled or finished is
     * not collecting, so it is marked stopped here. Otherwise one the gym
     * cancelled in its own GoCardless or Stripe account while the webhook
     * was missed could never be stopped from the app, and the membership
     * could never be cancelled.
     *
     * @return array<string, string> provider => why it is still running (a STOP_* value)
     */
    public function cancelProviderSubscriptions(Membership $membership): array
    {
        return $this->stopProviderSubscriptions($membership)['failures'];
    }

    /**
     * cancelProviderSubscriptions(), also saying which subscriptions
     * GoCardless or Stripe reported as already cancelled or finished, so
     * nothing was stopped by this call. A missed webhook looks the same as a
     * subscription that was still collecting until the call is made.
     *
     * @return array{failures: array<string, string>, already_stopped: list<string>}
     */
    public function stopProviderSubscriptions(Membership $membership): array
    {
        $failures = [];
        $alreadyStopped = [];

        $gym = $membership->gym;
        if (! $gym || ! MemberBillingProfile::storageReady()) {
            return ['failures' => $failures, 'already_stopped' => $alreadyStopped];
        }

        $mandate = MemberBillingProfile::findForGymMember((int) $gym->id, (int) $membership->user_id, 'gocardless');
        if ($mandate && trim((string) $mandate->provider_subscription_id) !== '') {
            $wasStopped = false;
            $why = $this->stopGoCardlessSubscription($gym, $mandate, $membership, $wasStopped);
            if ($why !== null) {
                $failures['gocardless'] = $why;
            } elseif ($wasStopped) {
                $alreadyStopped[] = 'gocardless';
            }
        }

        $card = MemberBillingProfile::findForGymMember((int) $gym->id, (int) $membership->user_id, 'stripe');
        if ($card && trim((string) $card->provider_subscription_id) !== '') {
            $wasStopped = false;
            $why = $this->stopStripeSubscription($gym, $card, $membership, $wasStopped);
            if ($why !== null) {
                $failures['stripe'] = $why;
            } elseif ($wasStopped) {
                $alreadyStopped[] = 'stripe';
            }
        }

        if ($membership->gocardless_subscription_id) {
            $membership->forceFill(['gocardless_subscription_id' => null])->save();
        }

        return ['failures' => $failures, 'already_stopped' => $alreadyStopped];
    }

    /**
     * GoCardless cancels a subscription's payments that have not gone to the
     * bank when the subscription is cancelled. After the last payment a
     * contract owes, those are for time after the contract, so they pay for
     * nothing: they are marked cancelled here, and a due date they had moved
     * on (a payment on its way counts as paid) comes back to where the first
     * of them started. The nightly run then holds it to the contract end and
     * ends the contract. One already sent to the bank is left alone: it is
     * still collected, and the member keeps the month it buys.
     */
    private function dropCollectionsCancelledWithSubscription(Membership $membership, string $subscriptionId): void
    {
        $dropped = Payment::query()
            ->where('membership_id', (int) $membership->id)
            ->where('payment_provider', 'gocardless')
            ->where('is_recurring', true)
            ->whereIn('status', ['pending', 'processing'])
            ->get()
            ->filter(fn (Payment $payment): bool => in_array((string) data_get($payment->metadata, 'gocardless_status', ''), ['pending_submission', 'pending_customer_approval'], true)
                && (string) data_get($payment->metadata, 'provider_subscription_id', '') === $subscriptionId);

        $firstStart = null;
        foreach ($dropped as $payment) {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $metadata['cancelled_with_subscription_at_contract_end'] = now()->toIso8601String();
            $payment->forceFill([
                'status' => 'cancelled',
                'next_retry_at' => null,
                'metadata' => $metadata,
            ])->save();

            $start = $payment->billing_period_start ?? $payment->scheduled_date;
            if ($start instanceof \DateTimeInterface) {
                $start = Carbon::instance($start)->startOfDay();
                $firstStart = $firstStart === null || $start->lt($firstStart) ? $start : $firstStart;
            }
        }

        if ($firstStart instanceof Carbon && $membership->next_billing_date instanceof Carbon && $membership->next_billing_date->gt($firstStart)) {
            $membership->forceFill(['next_billing_date' => $firstStart->toDateString()])->save();
        }
    }

    /**
     * Cancel the member's GoCardless subscription and mark it stopped on
     * their billing profile. One GoCardless says is already cancelled or
     * finished counts as stopped.
     *
     * @param  bool|null  $alreadyStopped  set to true when GoCardless said it
     *                                    was already cancelled or finished
     * @return string|null null once it is stopped (now or earlier), otherwise
     *                     why it is still running (a STOP_* value)
     */
    private function stopGoCardlessSubscription(Gym $gym, MemberBillingProfile $mandate, Membership $membership, ?bool &$alreadyStopped = null): ?string
    {
        $alreadyStopped = false;

        try {
            app(GoCardlessBillingService::class)->cancelSubscriptionForProfile($gym, $mandate);
        } catch (\Throwable $e) {
            if (! $this->goCardlessAlreadyStopped($e)) {
                $why = $this->stopFailure((int) $gym->id, 'gocardless', $this->goCardlessNotFound($e));

                Log::warning('GoCardless subscription cancel failed', [
                    'membership_id' => $membership->id,
                    'why' => $why,
                    'error' => $e->getMessage(),
                ]);

                return $why;
            }

            $mandate->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();
            $alreadyStopped = true;

            Log::info('GoCardless subscription was already stopped', [
                'membership_id' => $membership->id,
                'subscription_id' => $mandate->provider_subscription_id,
            ]);
        }

        return null;
    }

    /**
     * Stop the member's Stripe card subscription and mark it stopped on
     * their billing profile. Cancelling a membership and pausing one both
     * come through here, so a subscription Stripe has already cancelled (a
     * missed webhook) counts as stopped for both, and one that is not in the
     * connected account is told apart from Stripe being out of reach.
     *
     * @param  bool|null  $alreadyStopped  set to true when Stripe said it was
     *                                    already cancelled
     * @return string|null null once it is stopped (now or earlier), otherwise
     *                     why it is still running (a STOP_* value)
     */
    public function stopStripeSubscription(Gym $gym, MemberBillingProfile $card, ?Membership $membership = null, ?bool &$alreadyStopped = null): ?string
    {
        $alreadyStopped = false;
        $subscriptionId = trim((string) $card->provider_subscription_id);
        if ($subscriptionId === '') {
            return null;
        }

        try {
            $this->stripe->cancelSubscription($gym, $subscriptionId);
        } catch (\Throwable $e) {
            $outcome = $this->stripeStopOutcome($gym, $subscriptionId, $e);

            if ($outcome !== 'already_stopped') {
                $why = $this->stopFailure((int) $gym->id, 'stripe', $outcome === 'not_found');

                Log::warning('Stripe subscription cancel failed', [
                    'membership_id' => $membership?->id,
                    'subscription_id' => $subscriptionId,
                    'why' => $why,
                    'error' => $e->getMessage(),
                ]);

                return $why;
            }

            $alreadyStopped = true;

            Log::info('Stripe subscription was already stopped', [
                'membership_id' => $membership?->id,
                'subscription_id' => $subscriptionId,
            ]);
        }

        // Read again: the caller may have saved the card on this profile
        // since it was loaded.
        ($card->fresh() ?? $card)
            ->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])
            ->save();

        return null;
    }

    /**
     * Why a call to Stripe about a member's subscription failed, as a STOP_*
     * value: the gym is not connected to Stripe, the subscription is not in
     * the account connected now, or Stripe could not be reached.
     */
    public function stripeFailureReason(Gym $gym, \Throwable $e): string
    {
        $notFound = $e instanceof InvalidRequestException
            && (strtolower(trim((string) $e->getStripeCode())) === 'resource_missing' || (int) $e->getHttpStatus() === 404);

        return $this->stopFailure((int) $gym->id, 'stripe', $notFound);
    }

    /**
     * Why GoCardless would not cancel a member's subscription, as a STOP_*
     * value, or null when it refused because the subscription is already
     * cancelled or finished there, so it is not collecting. Pausing a
     * membership needs the same answer a cancel gets here.
     */
    public function goCardlessStopFailure(Gym $gym, \Throwable $e): ?string
    {
        if ($this->goCardlessAlreadyStopped($e)) {
            return null;
        }

        return $this->stopFailure((int) $gym->id, 'gocardless', $this->goCardlessNotFound($e));
    }

    /**
     * GoCardless refuses to cancel a subscription that is already cancelled
     * or finished (cancellation_failed), so it is not collecting.
     */
    private function goCardlessAlreadyStopped(\Throwable $e): bool
    {
        return $e instanceof InvalidStateException
            && in_array('cancellation_failed', $this->goCardlessReasons($e), true);
    }

    /**
     * GoCardless keeps cancelled subscriptions, so one it cannot find was set
     * up in another GoCardless account. It is not treated as stopped.
     */
    private function goCardlessNotFound(\Throwable $e): bool
    {
        return $e instanceof InvalidApiUsageException
            && ((int) $e->getCode() === 404 || in_array('resource_not_found', $this->goCardlessReasons($e), true));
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
     * Stripe answers a cancel of a subscription that is already cancelled
     * with an error, and one held in another account with the same kind of
     * error. Only a read of the subscription on this account tells them
     * apart: cancelled there counts as stopped, missing there does not.
     *
     * @return 'already_stopped'|'not_found'|'failed'
     */
    private function stripeStopOutcome(Gym $gym, string $subscriptionId, \Throwable $e): string
    {
        if (! $e instanceof InvalidRequestException) {
            return 'failed';
        }

        try {
            $subscription = $this->stripe->retrieveForDisplay($gym, 'subscriptions', $subscriptionId);
        } catch (InvalidRequestException $lookup) {
            return strtolower(trim((string) $lookup->getStripeCode())) === 'resource_missing' || (int) $lookup->getHttpStatus() === 404
                ? 'not_found'
                : 'failed';
        } catch (\Throwable) {
            return 'failed';
        }

        $status = strtolower(trim((string) ($subscription->status ?? '')));

        return in_array($status, ['canceled', 'incomplete_expired'], true) ? 'already_stopped' : 'failed';
    }

    private function stopFailure(int $gymId, string $provider, bool $notFound): string
    {
        if (GymPaymentConnection::findForGym($gymId, $provider, 'connected') === null) {
            return self::STOP_NOT_CONNECTED;
        }

        return $notFound ? self::STOP_NOT_FOUND : self::STOP_FAILED;
    }

    /**
     * @param array{provider: string, label: string, profile: MemberBillingProfile}|null $method
     */
    private function hasLiveProviderSubscription(Membership $membership, ?array $method): bool
    {
        return $this->liveProviderSubscriptionProvider($membership, $method) !== null;
    }

    /**
     * The provider whose subscription is still collecting for this member,
     * or null when none is.
     *
     * @param array{provider: string, label: string, profile: MemberBillingProfile}|null $method
     */
    private function liveProviderSubscriptionProvider(Membership $membership, ?array $method): ?string
    {
        $profiles = [];
        if ($method) {
            $profiles[] = $method['profile'];
        }

        if (MemberBillingProfile::storageReady()) {
            foreach (['gocardless', 'stripe'] as $provider) {
                $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, $provider);
                if ($profile) {
                    $profiles[] = $profile;
                }
            }
        }

        foreach ($profiles as $profile) {
            if (trim((string) $profile->provider_subscription_id) === '') {
                continue;
            }

            $status = strtolower(trim((string) $profile->subscription_status));
            if (! in_array($status, ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'], true)) {
                return (string) $profile->provider;
            }
        }

        return null;
    }

    /**
     * The GoCardless console and some older code read the mandate and
     * subscription ids off the membership row; keep them in step with the
     * billing profile.
     *
     * @param array{provider: string, label: string, profile: MemberBillingProfile}|null $method
     */
    private function mirrorProviderIdsOntoMembership(Membership $membership, ?array $method): void
    {
        if (! $method || $method['provider'] !== 'gocardless' || ! $method['profile']->exists) {
            return;
        }

        $profile = $method['profile'];
        $updates = [];

        if ($profile->provider_mandate_id && $membership->gocardless_mandate_id !== $profile->provider_mandate_id) {
            $updates['gocardless_mandate_id'] = $profile->provider_mandate_id;
        }

        if ($profile->provider_subscription_id && $membership->gocardless_subscription_id !== $profile->provider_subscription_id) {
            $updates['gocardless_subscription_id'] = $profile->provider_subscription_id;
        }

        if ($updates !== []) {
            $membership->forceFill($updates)->saveQuietly();
        }
    }

    /**
     * A live payment that already pays for the period starting on the due
     * date, or null.
     *
     * Matching only this exact window missed payments a GoCardless or Stripe
     * subscription made just before it was stopped for a plan change: their
     * window was worked out from the charge date under the old plan, so a
     * change of cycle, or a charge moved off a weekend or bank holiday, gave
     * a different window and the new price was charged on top.
     */
    private function paymentCoveringDueDate(Membership $membership, Carbon $periodStart, Carbon $periodEnd): ?Payment
    {
        $due = $periodStart->toDateString();
        // GoCardless moves a collection due on a weekend or bank holiday to
        // the next working day: at most four days, over Christmas.
        $latestShiftedCharge = $periodStart->copy()->addDays(4)->toDateString();

        return Payment::query()
            ->where('membership_id', (int) $membership->id)
            ->whereIn('status', ['pending', 'processing', 'succeeded'])
            ->where(function ($query) use ($due, $periodEnd, $latestShiftedCharge): void {
                // The same window: our own earlier attempt.
                $query->where(function ($query) use ($due, $periodEnd): void {
                    $query->whereDate('billing_period_start', $due)
                        ->whereDate('billing_period_end', $periodEnd->toDateString());
                })
                    // A period that has started by the due date and runs past it.
                    ->orWhere(function ($query) use ($due): void {
                        $query->whereDate('billing_period_start', '<=', $due)
                            ->whereDate('billing_period_end', '>', $due);
                    })
                    // A provider's own collection for this due date, moved a
                    // few days on. Weekly is the shortest cycle a provider
                    // subscription has, so the next period's charge is never
                    // this close.
                    ->orWhere(function ($query) use ($due, $latestShiftedCharge): void {
                        $query->whereIn('metadata->source', ['gocardless_webhook', 'stripe_connect_invoice'])
                            ->whereDate('scheduled_date', '>=', $due)
                            ->whereDate('scheduled_date', '<=', $latestShiftedCharge);
                    });
            })
            ->orderByDesc('billing_period_end')
            ->first();
    }

    /**
     * The last day a covering payment pays for.
     *
     * A payment that runs past this window (an old plan's longer period)
     * keeps the member paid up to its own end. A GoCardless or Stripe
     * subscription's own collection ends where the provider's period ends:
     * GoCardless collects on the 28th at the latest, so for a member who
     * pays on the 31st the window here runs to the 30th, but the bank takes
     * the next payment on the 28th. The member was told "Renews on 31 Mar"
     * for money taken on 28 Mar.
     */
    private function coveredUntil(Payment $covering, Carbon $dueDate, Carbon $periodEnd): Carbon
    {
        $paidTo = $covering->billing_period_end;
        if (! $paidTo instanceof Carbon) {
            return $periodEnd;
        }

        if ($paidTo->gt($periodEnd)) {
            return $paidTo;
        }

        $source = (string) data_get($covering->metadata, 'source', '');
        if (in_array($source, ['gocardless_webhook', 'stripe_connect_invoice'], true) && $paidTo->copy()->startOfDay()->gte($dueDate)) {
            return $paidTo;
        }

        return $periodEnd;
    }

    private function advanceNextDue(Membership $membership, ?Carbon $periodEnd, ?Carbon $periodStart): void
    {
        if (! $periodEnd instanceof Carbon) {
            return;
        }

        $membership->forceFill([
            'next_billing_date' => $periodEnd->copy()->startOfDay()->addDay(),
            'last_billing_date' => $periodStart?->copy()->startOfDay() ?? $membership->last_billing_date,
        ])->save();
    }
}
