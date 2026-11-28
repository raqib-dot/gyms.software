<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Notifications\AddPaymentMethodNotification;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * How a member wants their rolling membership paid next time: taken
 * automatically from a card or Direct Debit, or paid at the gym when the
 * period is up. The portal, the kiosk prompt and the staff page all come
 * through here so the rules live in one place: contracts and plans the gym
 * has fixed cannot be changed, and switching to "at the gym" stops any
 * provider subscription that would otherwise keep collecting.
 */
class MembershipRenewalPreferenceService
{
    /** Kiosk "Not now" asks again after this many days. */
    public const ASK_AGAIN_DAYS = 7;

    public const SOURCE_KIOSK = 'kiosk';
    /** Answered while signing up at a kiosk, before the membership existed. */
    public const SOURCE_KIOSK_REGISTRATION = 'kiosk_registration';
    /** Answered on the sign-in kiosk while paying to renew. */
    public const SOURCE_KIOSK_RENEWAL = 'kiosk_renewal';
    public const SOURCE_KIOSK_POSTPONED = 'kiosk_postponed';
    public const SOURCE_MEMBER_PORTAL = 'member_portal';
    public const SOURCE_STAFF = 'staff';

    /** Subscription statuses that no longer collect (the same list the renewal charge service uses). */
    private const ENDED_SUBSCRIPTION_STATUSES = ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'];

    private const ONE_OFF_REASON = 'A day pass or single session does not renew.';

    public function __construct(
        private readonly MembershipBillingStateService $billingState,
        private readonly MembershipRenewalChargeService $charges,
    ) {}

    /**
     * Whether this membership's renewal mode is fixed by its plan (a contract
     * still inside its term, or a rolling plan the gym set to always
     * automatic / always at the gym).
     */
    public function isLocked(Membership $membership): bool
    {
        return $this->lockedReason($membership) !== null;
    }

    /**
     * A plain sentence saying why the mode cannot change, or null when it can.
     */
    public function lockedReason(Membership $membership): ?string
    {
        $membership->loadMissing('membershipPlan');
        $plan = $membership->membershipPlan;

        // A day pass or single session is paid for once and then ends.
        // Switching one to automatic took its end date away, which let a
        // lapsed pass holder back in until the nightly run caught up.
        //
        // A pass that is already on automatic (sold that way, or switched
        // before this was refused) is left unlocked so it can be moved to
        // paying at the gym: that is the only switch that stops the nightly
        // run charging it. setMode() refuses the automatic direction for
        // every pass, and once it is off it is locked here.
        if ($this->isOneOffPass($membership) && ! $membership->auto_renew) {
            return self::ONE_OFF_REASON;
        }

        if (! $plan) {
            return null;
        }

        if ($plan->isContract()) {
            if ($membership->isUnderContract()) {
                $until = $membership->minimumContractEndDate()?->format('j M Y');

                return $until
                    ? "This is a contract. It renews automatically until {$until}."
                    : 'This is a contract. It renews automatically until the term is up.';
            }

            if ($plan->endsAfterContract()) {
                return 'This contract ends when its term is up.';
            }
        }

        if ($plan->forcesAutomaticRenewal()) {
            return 'This plan is always paid automatically.';
        }

        if ($plan->forcesPayAtGym()) {
            return 'This plan is always paid at the gym.';
        }

        return null;
    }

    /**
     * cancellation_withdrawn is true when staff turned automatic renewal
     * back on for a membership cancelled at the end of its period, which
     * takes the cancellation back.
     *
     * @return array{mode: string, needs_payment_method: bool, message: string, cancellation_withdrawn: bool}
     *
     * @throws ValidationException when the mode is locked or a provider
     *   subscription could not be stopped.
     */
    public function setMode(Membership $membership, string $mode, string $source): array
    {
        $mode = $mode === Membership::RENEWAL_MODE_AT_GYM ? Membership::RENEWAL_MODE_AT_GYM : Membership::RENEWAL_MODE_AUTOMATIC;

        // Never onto automatic, whatever the pass is set to now: that takes
        // its end date away.
        if ($mode === Membership::RENEWAL_MODE_AUTOMATIC && $this->isOneOffPass($membership)) {
            throw ValidationException::withMessages(['mode' => [self::ONE_OFF_REASON]]);
        }

        // A plan that must renew automatically still lets staff take back an
        // end-of-period cancellation by turning automatic renewal on: that
        // puts back the mode the plan asks for.
        $withdrawingOnLockedPlan = $mode === Membership::RENEWAL_MODE_AUTOMATIC
            && $source === self::SOURCE_STAFF
            && $this->staffCanWithdrawCancellation($membership);

        if (($reason = $this->lockedReason($membership)) !== null && ! $withdrawingOnLockedPlan) {
            throw ValidationException::withMessages(['mode' => [$reason]]);
        }

        $endedMessage = $source === self::SOURCE_STAFF
            ? 'This membership has ended, so there is nothing to renew.'
            : __('member_portal.billing.renewal_ended');

        if ($membership->isCancelled() || $membership->status === Membership::STATUS_EXPIRED) {
            throw ValidationException::withMessages(['mode' => [$endedMessage]]);
        }

        $membership->loadMissing('membershipPlan');
        $plan = $membership->membershipPlan;

        $cancellationScheduled = $membership->hasScheduledCancellation();

        // Marked cancelled some other way (a GDPR erasure stamps the date and
        // leaves the status): not something a renewal choice should undo.
        if ($membership->hasCancellationDateOnly()) {
            throw ValidationException::withMessages(['mode' => [$endedMessage]]);
        }

        // Cancelled at the end of the period. Staff may have cancelled it for
        // a reason the member does not get to overrule, so only staff can
        // take the cancellation back (by turning automatic renewal on). The
        // member is told to ask at reception.
        if ($cancellationScheduled && $source !== self::SOURCE_STAFF) {
            throw ValidationException::withMessages(['mode' => [$this->cancelledNotice($membership)]]);
        }

        if ($mode === Membership::RENEWAL_MODE_AT_GYM) {
            // Cancelled at the end of the period: it already stops renewing
            // on its end date, and telling staff the member will pay at the
            // gym next time would not be true.
            if ($cancellationScheduled) {
                $endsOn = $membership->end_date?->format('j M Y');

                throw ValidationException::withMessages(['mode' => [$endsOn
                    ? "This membership has been cancelled and ends on {$endsOn}, so there is nothing to renew."
                    : 'This membership has been cancelled, so there is nothing to renew.']]);
            }

            // A payment is owed. Paying at the gym ends the membership the
            // day before the unpaid period, and money then paid for that
            // period (Pay now, a missed payment recorded at the desk) cleared
            // the debt without moving that end date: the member had paid and
            // was still turned away, then charged again to renew.
            if (($owed = $this->owedPaymentNotice($membership, $source)) !== null) {
                throw ValidationException::withMessages(['mode' => [$owed]]);
            }

            $this->stopProviderCollection($membership);

            // Whatever has been paid for runs to the same date; from then on
            // the member pays at the kiosk or reception. A membership already
            // paid at the gym is paid up to its end date: its
            // next_billing_date is the stale one from when it was created,
            // and ending it there turned away members who had paid at the
            // till for months since.
            $paidUntil = ! $membership->auto_renew && $membership->end_date !== null
                ? $membership->end_date->copy()->startOfDay()->addDay()
                : $membership->next_billing_date?->copy()->startOfDay();
            if ($paidUntil === null && $plan) {
                $anchor = ($membership->last_billing_date ?? $membership->start_date ?? today())->copy();
                $paidUntil = $plan->billingPeriodWindow($anchor)[1]->copy()->startOfDay()->addDay();
            }

            $membership->forceFill([
                'auto_renew' => false,
                'end_date' => $paidUntil?->copy()->subDay()->toDateString() ?? $membership->end_date,
                'next_billing_date' => null,
                'renewal_preference_asked_at' => now(),
                'renewal_preference_source' => $source,
            ])->save();

            $this->billingState->clearPaymentMethodRequired($membership->fresh() ?? $membership);

            return [
                'mode' => Membership::RENEWAL_MODE_AT_GYM,
                'needs_payment_method' => false,
                'message' => 'Done. You will pay at the gym when your membership is next due.',
                'cancellation_withdrawn' => false,
            ];
        }

        // Automatic: the next due date is where the fixed term was going to end.
        // A membership paid at the gym is paid up to its end date. Its
        // next_billing_date is the one written when it was created, because
        // renewing at the till only moves end_date. Charging from that stale
        // date would bill again for months already paid in cash.
        $nextDue = null;
        if (! $membership->auto_renew && $membership->end_date !== null) {
            $nextDue = $membership->end_date->copy()->startOfDay()->addDay();

            // Already run out (a lapsed member, or a cancellation whose end
            // date has passed): nothing covered the days since, and the
            // member was turned away for them, so they are not billed.
            if ($nextDue->lt(today())) {
                $nextDue = today();
            }
        }
        if ($nextDue === null) {
            $nextDue = $membership->next_billing_date?->copy()->startOfDay();
        }
        if ($nextDue === null) {
            $nextDue = $membership->end_date?->copy()->startOfDay()->addDay();
        }
        if ($nextDue === null) {
            $anchor = ($membership->last_billing_date ?? $membership->start_date ?? today())->copy();
            $nextDue = $plan
                ? $plan->billingPeriodWindow($anchor)[1]->copy()->startOfDay()->addDay()
                : today()->addMonthNoOverflow();
        }

        $updates = [
            'auto_renew' => true,
            'next_billing_date' => $nextDue->toDateString(),
            'end_date' => null,
            'renewal_preference_asked_at' => now(),
            'renewal_preference_source' => $source,
        ];

        // Cancelled at the end of the period, and staff now turn automatic
        // renewal back on: the member is staying. The nightly run never
        // charges a membership with a cancellation date, so leaving it in
        // place meant the payment was never taken and the member was turned
        // away as overdue the day after, with a card or mandate on file.
        $withdrawnCancellation = null;
        if ($cancellationScheduled) {
            $withdrawnCancellation = [
                'cancelled_at' => $membership->cancelled_at?->toIso8601String(),
                'cancellation_requested_at' => $membership->cancellation_requested_at?->toIso8601String(),
                'cancellation_reason' => $membership->cancellation_reason,
                'cancelled_by' => $membership->cancelled_by,
                'end_date' => $membership->end_date?->toDateString(),
            ];

            Log::info('Scheduled cancellation withdrawn: automatic renewal turned back on', [
                'membership_id' => $membership->id,
                'source' => $source,
            ] + $withdrawnCancellation);

            $updates += [
                'cancelled_at' => null,
                'cancellation_requested_at' => null,
                'cancellation_reason' => null,
                'cancelled_by' => null,
            ];
        }

        $membership->forceFill($updates)->save();

        if ($withdrawnCancellation !== null) {
            $this->recordWithdrawnCancellation($membership, $withdrawnCancellation);
        }

        $fresh = $membership->fresh(['membershipPlan', 'user', 'gym']) ?? $membership;
        $method = $this->billingState->paymentMethodOnFile($fresh);

        if ($method === null) {
            $this->billingState->markPaymentMethodRequired($fresh);
            $this->sendAddPaymentMethodEmail($fresh);

            return [
                'mode' => Membership::RENEWAL_MODE_AUTOMATIC,
                'needs_payment_method' => true,
                'message' => "Done. We've emailed you a link to add a card or Direct Debit so we can take the payment when it is due.",
                'cancellation_withdrawn' => $withdrawnCancellation !== null,
            ];
        }

        $this->billingState->clearPaymentMethodRequired($fresh);

        // Owed a period already? Take it now that there is something to charge.
        if ($fresh->isPastDue()) {
            $this->charges->retryOutstanding($fresh, force: true);
        }

        return [
            'mode' => Membership::RENEWAL_MODE_AUTOMATIC,
            'needs_payment_method' => false,
            'message' => "Done. We'll take your payment by {$method['label']} when it is due.",
            'cancellation_withdrawn' => $withdrawnCancellation !== null,
        ];
    }

    /**
     * Who chose the current renewal mode and when, for staff reading the
     * membership. Null when nobody has chosen (the plan's default stands) or
     * the member only said "not now".
     */
    public function sourceLabel(Membership $membership): ?string
    {
        $who = match ((string) $membership->renewal_preference_source) {
            self::SOURCE_KIOSK => 'Chosen by the member at the sign-in kiosk',
            self::SOURCE_KIOSK_REGISTRATION => 'Chosen by the member when joining at the kiosk',
            self::SOURCE_KIOSK_RENEWAL => 'Chosen by the member when renewing at the kiosk',
            self::SOURCE_MEMBER_PORTAL => 'Chosen by the member online',
            self::SOURCE_STAFF => 'Set by staff',
            default => null,
        };

        if ($who === null) {
            return null;
        }

        $on = $membership->renewal_preference_asked_at?->format('j M Y');

        return $on ? "{$who} on {$on}" : $who;
    }

    /**
     * The member said "not now" at the kiosk: remember that, and ask again in
     * a week.
     */
    public function postpone(Membership $membership): void
    {
        $membership->forceFill([
            'renewal_preference_asked_at' => now(),
            'renewal_preference_source' => self::SOURCE_KIOSK_POSTPONED,
        ])->save();
    }

    /**
     * Whether the kiosk should ask this member how they want to renew.
     */
    public function shouldAskAtKiosk(Membership $membership): bool
    {
        $membership->loadMissing('membershipPlan');
        $plan = $membership->membershipPlan;

        if (! $plan || ! $plan->memberChoosesRenewal() || (float) $plan->price <= 0) {
            return false;
        }

        if ($membership->status !== Membership::STATUS_ACTIVE || $membership->isPastDue()) {
            return false;
        }

        // A member who has cancelled is leaving; asking them how they want
        // to renew at the door is the wrong question.
        if ($membership->cancelled_at !== null || $membership->cancellation_requested_at !== null) {
            return false;
        }

        // Already renewing automatically with something on file: there is
        // nothing to ask.
        if ($membership->auto_renew && $this->billingState->hasPaymentMethodOnFile($membership)) {
            return false;
        }

        $askedAt = $membership->renewal_preference_asked_at;
        if ($askedAt === null) {
            return true;
        }

        // A real answer stands; "not now" comes back after a week.
        if ($membership->renewal_preference_source !== null && $membership->renewal_preference_source !== self::SOURCE_KIOSK_POSTPONED) {
            return false;
        }

        return $askedAt->lt(now()->subDays(self::ASK_AGAIN_DAYS));
    }

    /**
     * Whether staff can take back this membership's end-of-period
     * cancellation by turning automatic renewal on. A plan the member may
     * choose on always allows it. A plan that must renew automatically (an
     * "always automatic" plan, or a contract that rolls on after its term)
     * locks the renewal switch, but taking the cancellation back puts back
     * the automatic renewal the plan asks for, so it is allowed too. A plan
     * always paid at the gym, or a contract that ends with its term, has no
     * automatic renewal to go back to.
     */
    public function staffCanWithdrawCancellation(Membership $membership): bool
    {
        if (! $membership->hasScheduledCancellation() || $membership->status === Membership::STATUS_EXPIRED) {
            return false;
        }

        // A pass has no automatic renewal to go back to.
        if ($this->isOneOffPass($membership)) {
            return false;
        }

        if ($this->lockedReason($membership) === null) {
            return true;
        }

        $plan = $membership->membershipPlan;
        if (! $plan) {
            return false;
        }

        if ($plan->isContract() && ! $membership->isUnderContract() && $plan->endsAfterContract()) {
            return false;
        }

        return $plan->forcesAutomaticRenewal();
    }

    /**
     * Whether this membership is a day pass, single session or other one-off
     * plan. A plan the gym has since deleted still says what was sold.
     */
    private function isOneOffPass(Membership $membership): bool
    {
        $membership->loadMissing('membershipPlan');
        $sold = $membership->membershipPlan ?? $membership->membershipPlan()->withTrashed()->first();

        return (bool) $sold?->isOneOff();
    }

    /**
     * What a member reads in the portal or at the kiosk when their membership
     * has been cancelled at the end of the period, or null when it has not.
     */
    public function cancelledNotice(Membership $membership): ?string
    {
        if (! $membership->hasScheduledCancellation()) {
            return null;
        }

        return $membership->end_date
            ? __('member_portal.billing.renewal_cancelled_ends', ['date' => $membership->end_date->translatedFormat('j M Y')])
            : __('member_portal.billing.renewal_cancelled');
    }

    /**
     * What a member or staff read when a switch to paying at the gym is
     * refused because a payment is owed, or null when nothing is owed.
     */
    public function owedPaymentNotice(Membership $membership, string $source = self::SOURCE_MEMBER_PORTAL): ?string
    {
        if (! $membership->isPastDue()) {
            return null;
        }

        return $source === self::SOURCE_STAFF
            ? 'This membership has a missed payment. Record that payment first, then switch it to pay at the gym.'
            : __('member_portal.billing.renewal_pay_missed_first');
    }

    /**
     * The cancellation's reason and who made it are cleared from the
     * membership, so the audit log keeps them, with who took it back.
     *
     * @param  array<string, mixed>  $cancellation
     */
    private function recordWithdrawnCancellation(Membership $membership, array $cancellation): void
    {
        try {
            AuditLog::log(
                $membership,
                AuditLog::EVENT_MEMBERSHIP_CHANGE,
                $cancellation,
                [
                    'cancelled_at' => null,
                    'cancellation_requested_at' => null,
                    'cancellation_reason' => null,
                    'cancelled_by' => null,
                    'auto_renew' => true,
                    'next_billing_date' => $membership->next_billing_date?->toDateString(),
                ],
                'Cancellation withdrawn: automatic renewal was turned back on by staff.',
            );
        } catch (\Throwable $e) {
            Log::warning('Could not write the audit entry for a withdrawn cancellation', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function stopProviderCollection(Membership $membership): void
    {
        $subscriptionIdOnMembership = $membership->gocardless_subscription_id;

        try {
            $this->charges->cancelProviderSubscriptions($membership);
            $stillCollecting = $this->providersStillCollecting($membership);
        } catch (\Throwable $e) {
            $stillCollecting = ['error: ' . $e->getMessage()];
        }

        // cancelProviderSubscriptions() is best effort and swallows a failed
        // GoCardless or Stripe call, so check what is still running. Telling
        // the member "you will pay at the gym" while the provider keeps
        // collecting would charge them twice.
        if ($stillCollecting !== []) {
            Log::warning('Could not stop provider collection on switch to pay-at-gym', [
                'membership_id' => $membership->id,
                'still_collecting' => $stillCollecting,
            ]);

            // Keep the id on the membership so the GoCardless console still
            // shows the subscription that is collecting.
            if ($subscriptionIdOnMembership && ! $membership->gocardless_subscription_id) {
                $membership->forceFill(['gocardless_subscription_id' => $subscriptionIdOnMembership])->save();
            }

            throw ValidationException::withMessages([
                'mode' => ['Your payments are set to renew automatically and we could not stop that just now. Ask at reception to change it.'],
            ]);
        }
    }

    /**
     * The providers whose subscription for this member is still running.
     *
     * @return list<string>
     */
    public function providersStillCollecting(Membership $membership): array
    {
        if (! MemberBillingProfile::storageReady()) {
            return [];
        }

        $live = [];
        foreach (['gocardless', 'stripe'] as $provider) {
            $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, $provider);
            if (! $profile || trim((string) $profile->provider_subscription_id) === '') {
                continue;
            }

            $status = strtolower(trim((string) $profile->subscription_status));
            if (! in_array($status, self::ENDED_SUBSCRIPTION_STATUSES, true)) {
                $live[] = $provider;
            }
        }

        return $live;
    }

    /**
     * At most one "add a card or Direct Debit" email a day, however many
     * times the member is asked.
     */
    private function sendAddPaymentMethodEmail(Membership $membership): void
    {
        $member = $membership->user;
        if (! $member || ! is_string($member->email) || trim($member->email) === '') {
            return;
        }

        try {
            $recentlyNotified = $member->notifications()
                ->where('type', AddPaymentMethodNotification::class)
                ->where('created_at', '>=', now()->subDay())
                ->exists();
        } catch (\Throwable) {
            $recentlyNotified = false;
        }

        if ($recentlyNotified) {
            return;
        }

        try {
            $member->notify(new AddPaymentMethodNotification($membership));
        } catch (\Throwable $e) {
            Log::warning('Add payment method email failed', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
