<?php

namespace App\Services;

use App\Events\PaymentFailed;
use App\Events\PaymentSucceeded;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Notifications\MembershipPaymentFailedNotification;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Whether a membership is paid up, and what happens when it is not.
 *
 * Every place a recurring membership payment settles — the nightly billing
 * job, a GoCardless or Stripe webhook, a retry, a card charge from the member
 * portal, a payment taken at the kiosk or the desk — reports here rather than
 * poking the membership itself. A failure makes the membership past due
 * (which stops the member at the kiosk and tells the owner and the member); a
 * success clears it, moves the next due date on and withdraws any retries
 * still queued for the period that has now been paid.
 */
class MembershipBillingStateService
{
    public const REASON_NO_PAYMENT_METHOD = 'No card or Direct Debit on file';

    public const CODE_NO_PAYMENT_METHOD = 'NO_PAYMENT_METHOD';

    public const REASON_CANCELLED_BEFORE_COLLECTION = 'The Direct Debit was cancelled before the payment was taken.';

    public const CODE_CANCELLED_BEFORE_COLLECTION = 'cancelled';

    /**
     * Failures older than this on the first nightly run after release are
     * recorded quietly: those members were already being turned away as
     * overdue, so a fresh round of emails and owner alerts would only confuse.
     */
    public const QUIET_STALE_DAYS = 3;

    /**
     * GoCardless moves a collection due on a weekend or bank holiday to the
     * next working day: at most four days, over Christmas. A payment that
     * starts within this of another is for the same period, collected late.
     */
    private const SAME_PERIOD_SHIFT_DAYS = 4;

    /**
     * A recurring payment for this membership did not go through.
     *
     * Rolls the next due date back to the start of the unpaid period, so the
     * membership counts as overdue everywhere the app already checks for
     * that (kiosk renewal, staff "Pay & Renew", POS). Idempotent per payment:
     * webhook replays and retries do not tell the owner twice.
     *
     * Returns whether this call recorded the failure. False when it had
     * already been recorded, so a caller that tells people itself (with
     * $notify off) does not tell them a second time.
     */
    public function recordFailure(Payment $payment, ?string $reason = null, bool $notify = true): bool
    {
        $membership = $payment->membership;
        if (! $membership instanceof Membership) {
            return false;
        }

        $reason = $this->trimReason($reason ?: (string) $payment->failure_reason);
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $alreadyRecorded = ! empty($metadata['failure_recorded_at']);

        $this->markPastDue($membership, $reason, $payment->billing_period_start ?? $payment->scheduled_date);

        if ($alreadyRecorded) {
            return false;
        }

        $metadata['failure_recorded_at'] = now()->toIso8601String();
        $payment->forceFill(['metadata' => $metadata])->saveQuietly();

        if ($notify) {
            $this->notifyFailure($membership, $payment, $reason);
        }

        return true;
    }

    /**
     * The first payment of a checkout did not go through, for a membership
     * that renews by itself. That month is owed like a failed renewal, so
     * the payment is marked as a recurring one: paying at the gym or in the
     * portal only settles those. Left as it was, a member who paid at the
     * desk kept their due date on the day they joined and was turned away
     * as overdue, and the nightly run marked them unpaid again.
     *
     * Every path that records such a payment as failed calls this before
     * recordFailure: the failure webhook, a Direct Debit cancelled before it
     * was taken, and a checkout that completes after its payment failed.
     */
    public function markFirstPaymentAsOwed(Payment $payment): void
    {
        if ($payment->is_recurring
            || $payment->status !== 'failed'
            || $payment->billing_period_start === null
            || trim((string) data_get($payment->metadata, 'billing_intent_uuid', '')) === '') {
            return;
        }

        // Read now: a checkout saves the membership's auto_renew just before.
        $membership = $payment->membership()->first();
        if (! $membership instanceof Membership || ! $membership->auto_renew) {
            return;
        }

        $payment->forceFill(['is_recurring' => true])->save();
    }

    /**
     * Tell the owner and the member about a failure that was recorded with
     * $notify off, once whatever recorded it has been saved.
     */
    public function notifyRecordedFailure(Payment $payment, ?string $reason = null): void
    {
        $membership = $payment->membership;
        if (! $membership instanceof Membership) {
            return;
        }

        $this->notifyFailure($membership, $payment, $this->trimReason($reason ?: (string) $payment->failure_reason));
    }

    /**
     * The due date arrived and there was nothing to charge: no mandate, no
     * saved card. A failed Payment row is written for the period so the
     * usual failure path (owner notification, member email, retry once a
     * method turns up, settle at the kiosk) has something to work with.
     */
    public function recordMissingPaymentMethod(Membership $membership, Carbon $periodStart, Carbon $periodEnd, bool $notify = true): Payment
    {
        $membership->loadMissing('membershipPlan');
        $plan = $membership->membershipPlan;

        $payment = Payment::query()->create([
            'gym_id' => (int) $membership->gym_id,
            'membership_id' => (int) $membership->id,
            'user_id' => (int) $membership->user_id,
            'payment_method' => 'card',
            'payment_provider' => 'manual',
            'amount' => MembershipRenewalChargeService::renewalPrice($membership, $plan),
            'currency' => strtoupper((string) ($plan?->currency ?: $membership->currency ?: 'GBP')),
            'status' => 'failed',
            'failure_reason' => self::REASON_NO_PAYMENT_METHOD,
            'failure_code' => self::CODE_NO_PAYMENT_METHOD,
            'scheduled_date' => $periodStart->toDateString(),
            'is_recurring' => true,
            'billing_period_start' => $periodStart->copy()->startOfDay(),
            'billing_period_end' => $periodEnd,
            'retry_count' => 1,
            // Tried again by the nightly sweep once a method has been saved.
            'next_retry_at' => now()->addDay(),
            'metadata' => [
                'charge_mode' => StripeMemberBillingService::CHARGE_MODE_OFF_SESSION,
                'source' => 'process_billing',
            ],
        ]);

        $this->recordFailure($payment, self::REASON_NO_PAYMENT_METHOD, $notify);

        return $payment;
    }

    /**
     * Money arrived for this membership: clear the past-due state, note the
     * payment, move the next due date past the period it paid for, and
     * withdraw any other attempt still open for that period.
     */
    public function recordSuccess(Membership $membership, ?Payment $payment = null, bool $fireEvent = true): void
    {
        $updates = $this->clearedBillingAttributes();
        $updates['last_payment_date'] = $payment?->processed_at ?? now();

        $periodStart = $payment?->billing_period_start;
        $periodEnd = $payment?->billing_period_end;

        if ($periodStart instanceof Carbon) {
            $updates['last_billing_date'] = $periodStart->copy()->startOfDay();
        }

        // Withdraw the other attempts for this period before working out the
        // due date. A charge still open after that is for another period and
        // on its way, so the due date moves past it (firstDayNotPaidFor).
        $this->cancelOpenRecurringPayments($membership, $payment, keepEarlierPeriods: true);

        if ($periodEnd instanceof Carbon && $membership->auto_renew) {
            $nextDue = $this->firstDayNotPaidFor($membership, $periodEnd->copy()->startOfDay()->addDay());
            $currentNextDue = $membership->next_billing_date?->copy()->startOfDay();

            if ($currentNextDue === null || $nextDue->gt($currentNextDue)) {
                $updates['next_billing_date'] = $nextDue;
            }
        }

        $membership->forceFill($updates)->save();
        $this->syncProfileNextBillingDate($membership);

        // A "Pay at reception" bill the kiosk left for this debt is paid now.
        \App\Support\Kiosk\ReceptionRenewalBills::voidSettled($membership);

        if ($fireEvent && $payment instanceof Payment && $payment->is_recurring) {
            $this->dispatchQuietly(new PaymentSucceeded($payment));
        }
    }

    /**
     * A past-due period was paid some other way: at the kiosk, at reception,
     * on the POS, or from the portal. The new payment covers the period the
     * failed one was for, so the schedule is restored rather than re-anchored
     * to today, and every open attempt for that period is withdrawn.
     */
    public function settleOutOfBand(Membership $membership, Payment $settlingPayment): void
    {
        $failed = $this->latestOpenRecurringPayment($membership);

        if ($failed && $failed->billing_period_start && $failed->billing_period_end) {
            $settlingPayment->forceFill([
                'billing_period_start' => $failed->billing_period_start,
                'billing_period_end' => $failed->billing_period_end,
                'is_recurring' => true,
                'metadata' => array_merge(
                    is_array($settlingPayment->metadata) ? $settlingPayment->metadata : [],
                    ['settles_payment_id' => $failed->id]
                ),
            ])->save();
        }

        $this->recordSuccess($membership, $settlingPayment->fresh() ?? $settlingPayment, fireEvent: false);
    }

    /**
     * A renewal was paid some other way (kiosk, POS, staff). The membership
     * is no longer past due; dates were handled by the renewal itself.
     *
     * $paidBy is the payment that renewed it when that is itself still open
     * (a Direct Debit on its way). It is not withdrawn with the rest.
     */
    public function clearPastDue(Membership $membership, ?Payment $paidBy = null): void
    {
        if (! $membership->isPastDue()) {
            return;
        }

        $membership->forceFill($this->clearedBillingAttributes())->save();
        $this->cancelOpenRecurringPayments($membership, $paidBy);

        // A "Pay at reception" bill the kiosk left for this debt is paid now.
        \App\Support\Kiosk\ReceptionRenewalBills::voidSettled($membership);
    }

    /**
     * A Direct Debit we asked for was cancelled before any money moved,
     * because the member cancelled it at their bank or it stopped working.
     * The period it was for is still owed, so the charge counts as failed:
     * the member is marked unpaid (the gym's grace period applies), the owner
     * and the member are told, and the gym's retry rule applies as for any
     * failed payment. Left cancelled, the member kept a period nobody paid
     * for, and the next run only chased the one after it.
     *
     * The payment stays open as the failed one for its period, so paying at
     * the gym or in the portal settles that period and moves the due date
     * past it. That holds when the member was already unpaid and this was a
     * retry: with no open payment for the period, a member who paid was still
     * turned away as overdue.
     *
     * The member is told in our own words: GoCardless's description of a
     * cancellation is written for the gym.
     *
     * Returns whether the period was reopened.
     */
    public function reopenCancelledPeriod(Payment $payment, ?string $code = null): bool
    {
        $membership = $payment->membership;
        if (! $membership instanceof Membership
            || ! $membership->auto_renew
            || $membership->status !== Membership::STATUS_ACTIVE) {
            return false;
        }

        $periodStart = $this->toDate($payment->billing_period_start);
        $periodEnd = $this->toDate($payment->billing_period_end);
        $currentNextDue = $membership->next_billing_date?->copy()->startOfDay();
        if (! $periodStart || ! $periodEnd || ! $currentNextDue) {
            return false;
        }

        // Only while the due date still sits where this charge put it. A plan
        // change, a renewal or another payment that has moved it since knows
        // better than this does.
        if (! $currentNextDue->equalTo($periodEnd->copy()->addDay())) {
            return false;
        }

        $reason = self::REASON_CANCELLED_BEFORE_COLLECTION;

        // markAsFailed also sets the retry clock from the gym's rule.
        $payment->markAsFailed($reason, $code ?: self::CODE_CANCELLED_BEFORE_COLLECTION);

        $failed = $payment->fresh() ?? $payment;
        $this->markFirstPaymentAsOwed($failed);
        $this->recordFailure($failed->fresh() ?? $failed, $reason);

        return true;
    }

    /**
     * The member has asked for automatic renewal but has nothing on file to
     * charge. Not blocking; the next due date is where it turns into unpaid.
     */
    public function markPaymentMethodRequired(Membership $membership): void
    {
        if ($membership->isPastDue()) {
            return;
        }

        $membership->forceFill([
            'billing_state' => Membership::BILLING_PAYMENT_METHOD_REQUIRED,
        ])->save();
    }

    public function clearPaymentMethodRequired(Membership $membership): void
    {
        if (! $membership->needsPaymentMethod()) {
            return;
        }

        $membership->forceFill([
            'billing_state' => Membership::BILLING_OK,
        ])->save();
    }

    /**
     * Something we can charge without the member present: a GoCardless
     * mandate or a saved Stripe card.
     */
    public function hasPaymentMethodOnFile(Membership $membership): bool
    {
        return $this->paymentMethodOnFile($membership) !== null;
    }

    /**
     * @return array{provider: string, label: string, profile: MemberBillingProfile}|null
     */
    public function paymentMethodOnFile(Membership $membership): ?array
    {
        if (! MemberBillingProfile::storageReady()) {
            return null;
        }

        $mandate = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        if ($mandate && trim((string) $mandate->provider_mandate_id) !== '' && ! $this->mandateIsDead($mandate)) {
            return [
                'provider' => 'gocardless',
                'label' => 'Direct Debit',
                'profile' => $mandate,
            ];
        }

        $card = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
        if ($card && trim((string) data_get($card->metadata, 'payment_method_id', '')) !== '') {
            return [
                'provider' => 'stripe',
                'label' => 'your saved card',
                'profile' => $card,
            ];
        }

        // Memberships from before billing profiles existed carry the mandate
        // id themselves. It is still a mandate we can charge.
        $legacyMandate = trim((string) $membership->gocardless_mandate_id);
        if ($legacyMandate !== '' && ! $mandate) {
            $profile = new MemberBillingProfile([
                'gym_id' => (int) $membership->gym_id,
                'user_id' => (int) $membership->user_id,
                'provider' => 'gocardless',
                'payment_mode' => 'direct_debit',
                'provider_mandate_id' => $legacyMandate,
                // Without a profile row nothing tracks a subscription's
                // state, so a legacy subscription id is not taken as live.
                'provider_subscription_id' => null,
                'mandate_status' => 'active',
            ]);

            return [
                'provider' => 'gocardless',
                'label' => 'Direct Debit',
                'profile' => $profile,
            ];
        }

        return null;
    }

    /**
     * The GoCardless console and the member portal read the profile's next
     * due date; keep it in step with the membership's.
     */
    private function syncProfileNextBillingDate(Membership $membership): void
    {
        if (! MemberBillingProfile::storageReady()) {
            return;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        if (! $profile || ! $profile->exists || trim((string) $profile->provider_subscription_id) !== '') {
            return;
        }

        $profile->forceFill(['next_billing_date' => $membership->next_billing_date?->toDateString()])->saveQuietly();
    }

    /**
     * The failed or still-pending recurring payment the membership is
     * currently stuck on, newest first.
     */
    public function latestOpenRecurringPayment(Membership $membership): ?Payment
    {
        $open = $this->openRecurringPayments($membership);

        // A member stuck on a failed payment can also have the next period's
        // Direct Debit on its way (a GoCardless subscription keeps
        // collecting). Settling the pending one instead withdrew it and left
        // the failed period written off.
        return $open->firstWhere('status', 'failed') ?? $open->first();
    }

    /**
     * Failed and pending recurring payments for this membership that nobody
     * has settled or withdrawn yet.
     *
     * @return \Illuminate\Database\Eloquent\Collection<int, Payment>
     */
    public function openRecurringPayments(Membership $membership): \Illuminate\Database\Eloquent\Collection
    {
        return Payment::query()
            ->where('membership_id', (int) $membership->id)
            ->where('is_recurring', true)
            ->whereIn('status', ['failed', 'pending', 'processing'])
            ->orderByDesc('billing_period_start')
            ->orderByDesc('id')
            ->get();
    }

    /**
     * Withdraw every other open attempt for a membership once one payment
     * has made it good, so neither our retry sweep nor a queued provider
     * collection charges the same period twice.
     *
     * $keepEarlierPeriods is for a payment that pays one period. A charge
     * still on its way for an earlier period is then left to be collected,
     * for example a weekly member's Success+ retry of last week when this
     * week's charge confirms first. A renewal paid with the member present
     * (clearPastDue) settles whatever they owed, so it withdraws those too.
     */
    private function cancelOpenRecurringPayments(Membership $membership, ?Payment $except, bool $keepEarlierPeriods = false): void
    {
        $open = $this->openRecurringPayments($membership)
            ->reject(fn (Payment $payment): bool => $except !== null && (int) $payment->id === (int) $except->id)
            // A charge already on its way for a later period is still owed.
            // The nightly run takes a weekly Direct Debit before last week's
            // has confirmed, and it has moved the due date past that period,
            // so withdrawing it gave the member the period free. A failed
            // one is still withdrawn: the nightly run charges that period
            // again from the due date, and leaving it open as well could
            // take it twice.
            ->reject(fn (Payment $payment): bool => $except !== null
                && in_array($payment->status, ['pending', 'processing'], true)
                && ($this->isForLaterPeriod($payment, $except)
                    || ($keepEarlierPeriods && $this->isForEarlierPeriod($payment, $except))));

        foreach ($open as $payment) {
            $metadata = is_array($payment->metadata) ? $payment->metadata : [];
            $metadata['superseded_by_payment_id'] = $except?->id;
            $metadata['superseded_at'] = now()->toIso8601String();

            $payment->forceFill([
                'status' => 'cancelled',
                'next_retry_at' => null,
                'metadata' => $metadata,
            ])->saveQuietly();

            $this->withdrawProviderAttempt($membership, $payment);
        }
    }

    /**
     * Best effort: ask the provider to stop collecting an attempt we have
     * just withdrawn. GoCardless can cancel a payment that has not been
     * submitted yet; Stripe can void an open subscription invoice.
     */
    private function withdrawProviderAttempt(Membership $membership, Payment $payment): void
    {
        $providerPaymentId = trim((string) $payment->provider_payment_id);
        $gym = $membership->gym;
        if ($providerPaymentId === '' || ! $gym) {
            return;
        }

        $withdraw = static function () use ($gym, $payment, $providerPaymentId): void {
            try {
                if ($payment->payment_provider === 'gocardless' && str_starts_with($providerPaymentId, 'PM')) {
                    app(GoCardlessBillingService::class)->cancelPendingPayment($gym, $providerPaymentId);
                } elseif ($payment->payment_provider === 'stripe' && str_starts_with($providerPaymentId, 'in_')) {
                    app(StripeMemberBillingService::class)->voidOpenInvoice($gym, $providerPaymentId);
                }
            } catch (\Throwable $e) {
                // The member has paid for this period another way, so this
                // attempt can still charge them a second time. Cancel it by
                // hand in the provider's dashboard.
                Log::warning('Could not withdraw a superseded provider payment attempt; it may still be collected', [
                    'gym_id' => $gym->id,
                    'payment_id' => $payment->id,
                    'provider' => $payment->payment_provider,
                    'provider_payment_id' => $providerPaymentId,
                    'error' => $e->getMessage(),
                ]);
            }
        };

        // Callers such as the Pay now recorder hold the membership row locked
        // while they get here. A slow GoCardless or Stripe call must not keep
        // that lock (the member's other request would wait on it), so the
        // call goes out once the change is saved, and not at all when it is
        // rolled back. Outside a transaction it runs straight away.
        try {
            DB::connection($membership->getConnectionName())->afterCommit($withdraw);
        } catch (\Throwable) {
            $withdraw();
        }
    }

    /**
     * Whether $open pays for a period that starts after the one $paid
     * covers. A payment with no dates counts as the same period, which is
     * how every open attempt used to be treated.
     */
    private function isForLaterPeriod(Payment $open, Payment $paid): bool
    {
        $openStart = $this->toDate($open->billing_period_start ?? $open->scheduled_date);
        if ($openStart === null) {
            return false;
        }

        $paidEnd = $this->toDate($paid->billing_period_end);
        if ($paidEnd !== null && $openStart->gt($paidEnd)) {
            return true;
        }

        // The same period collected late never starts more than a few days
        // after the paid one.
        $paidStart = $this->toDate($paid->billing_period_start ?? $paid->scheduled_date ?? $paid->processed_at ?? $paid->created_at);
        if ($paidStart === null || ! $openStart->gt($paidStart->copy()->addDays(self::SAME_PERIOD_SHIFT_DAYS))) {
            return false;
        }

        // A window worked out from a collection GoCardless moved on runs a
        // few days into the next period, so next week's charge can start
        // just before it ends. One starting well inside the paid window is
        // treated as the same period, as before, so it cannot be taken twice.
        return $paidEnd === null || $openStart->gte($paidEnd->copy()->subDays(self::SAME_PERIOD_SHIFT_DAYS));
    }

    /**
     * Whether $open pays for a period that ended before the one $paid
     * covers starts. Both need their dates: without them it counts as the
     * same period and is withdrawn, as before.
     */
    private function isForEarlierPeriod(Payment $open, Payment $paid): bool
    {
        $paidStart = $this->toDate($paid->billing_period_start);
        $openStart = $this->toDate($open->billing_period_start ?? $open->scheduled_date);
        $openEnd = $this->toDate($open->billing_period_end);
        if ($paidStart === null || $openStart === null || $openEnd === null) {
            return false;
        }

        if ($openEnd->lt($paidStart)) {
            return true;
        }

        // The same allowance as isForLaterPeriod, the other way round: a
        // window worked out from a collection moved past a bank holiday runs
        // a few days into the next period.
        return $paidStart->gt($openStart->copy()->addDays(self::SAME_PERIOD_SHIFT_DAYS))
            && $paidStart->gte($openEnd->copy()->subDays(self::SAME_PERIOD_SHIFT_DAYS));
    }

    /**
     * The first day from $nextDue that no payment pays for, counting money
     * already taken and renewal charges still on their way.
     *
     * A charge-back or a late failure of an old period puts the due date
     * back to that period even when later ones are paid. Paying for it at
     * the gym then moved the due date one period on, onto a period already
     * paid, and the member was turned away as overdue until the nightly run
     * caught up, one period a night.
     *
     * A renewal charge still on its way counts as paying its period, as it
     * does for the nightly run (paymentCoveringDueDate in
     * MembershipRenewalChargeService). Otherwise a member who paid a failed
     * period while the next one was being collected was turned away as
     * overdue and offered a renewal, which took that next period twice. If
     * the charge then fails, or the member cancels it, recordFailure and
     * reopenCancelledPeriod put the due date back to its period.
     *
     * Call it once the other attempts for the paid period are withdrawn, so
     * one of those cannot move the date on.
     */
    private function firstDayNotPaidFor(Membership $membership, Carbon $nextDue): Carbon
    {
        // Each step moves at least a day; the cap only guards against bad
        // data.
        for ($step = 0; $step < 60; $step++) {
            $covering = Payment::query()
                ->where('membership_id', (int) $membership->id)
                ->where(function ($query): void {
                    $query->where('status', 'succeeded')
                        ->orWhere(function ($query): void {
                            $query->where('is_recurring', true)
                                ->whereIn('status', ['pending', 'processing']);
                        });
                })
                ->whereDate('billing_period_start', '<=', $nextDue->toDateString())
                ->whereDate('billing_period_end', '>=', $nextDue->toDateString())
                ->orderByDesc('billing_period_end')
                ->first();

            $coveredTo = $covering?->billing_period_end?->copy()->startOfDay()->addDay();
            if (! $coveredTo instanceof Carbon || ! $coveredTo->gt($nextDue)) {
                break;
            }

            $nextDue = $coveredTo;
        }

        return $nextDue;
    }

    private function mandateIsDead(MemberBillingProfile $profile): bool
    {
        $status = strtolower(trim((string) $profile->mandate_status));

        // Blocked and consumed mandates never collect again, and one the
        // payer has suspended (PayTo) collects nothing until they resume it.
        // Charging any of them only failed at GoCardless, marked the member
        // unpaid and emailed everyone, while the portal kept saying Direct
        // Debit was set up so nobody was asked for a new one.
        return in_array($status, ['cancelled', 'failed', 'expired', 'blocked', 'consumed', 'suspended_by_payer'], true);
    }

    private function markPastDue(Membership $membership, string $reason, mixed $unpaidPeriodStart): void
    {
        $updates = [
            'billing_state' => Membership::BILLING_PAST_DUE,
            'last_payment_failure_reason' => $reason,
        ];

        if (! $membership->past_due_since) {
            $updates['past_due_since'] = now();
        }

        // The unpaid period started on the day the charge was due. Putting the
        // next due date back there is what makes isOverdue() true, and a
        // settlement restores the schedule from the paid period's end.
        $unpaidPeriodStart = $this->toDate($unpaidPeriodStart) ?? today()->subDay();
        $currentNextDue = $membership->next_billing_date?->copy()->startOfDay();
        if ($membership->auto_renew && ($currentNextDue === null || $unpaidPeriodStart->lt($currentNextDue))) {
            $updates['next_billing_date'] = $unpaidPeriodStart;
        }

        $membership->forceFill($updates)->save();
        $this->syncProfileNextBillingDate($membership);
    }

    private function notifyFailure(Membership $membership, Payment $payment, string $reason): void
    {
        $this->dispatchQuietly(new PaymentFailed($payment));

        $member = $membership->user;
        if ($member && is_string($member->email) && trim($member->email) !== '') {
            try {
                $member->notify(new MembershipPaymentFailedNotification($membership, $payment, $reason));
            } catch (\Throwable $e) {
                Log::warning('Member payment-failed email failed', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function clearedBillingAttributes(): array
    {
        return [
            'billing_state' => Membership::BILLING_OK,
            'past_due_since' => null,
            'last_payment_failure_reason' => null,
            'unpaid_reminder_sent_at' => null,
            'unpaid_reminder_count' => 0,
            'unpaid_door_alert_sent_at' => null,
        ];
    }

    private function dispatchQuietly(object $event): void
    {
        try {
            event($event);
        } catch (\Throwable $e) {
            Log::warning('Billing state event dispatch failed', [
                'event' => $event::class,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function toDate(mixed $value): ?Carbon
    {
        if ($value instanceof \DateTimeInterface) {
            return Carbon::instance($value)->startOfDay();
        }

        $normalized = trim((string) $value);
        if ($normalized === '') {
            return null;
        }

        try {
            return Carbon::parse($normalized)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function trimReason(string $reason): string
    {
        $reason = trim(preg_replace('/\s+/', ' ', $reason) ?? $reason);

        return $reason === '' ? 'Payment failed' : mb_substr($reason, 0, 250);
    }
}
