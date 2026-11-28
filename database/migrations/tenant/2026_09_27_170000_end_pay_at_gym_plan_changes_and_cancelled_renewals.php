<?php

use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Services\MembershipBillingStateService;
use App\Services\MembershipRenewalPreferenceService;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

return new class extends Migration
{
    /**
     * Marks the history entries this repair writes, so running it again does
     * not write them twice.
     */
    private const REPAIR = '2026_09_27_170000_end_pay_at_gym_plan_changes_and_cancelled_renewals';

    /**
     * Days a member moved onto a pay-at-the-gym plan long ago gets before
     * they are asked to pay. Nobody told them, so they are not turned away
     * the next morning.
     */
    private const GRACE_DAYS = 7;

    /**
     * Put right two kinds of membership row older code left wrong, once, on
     * every node as it deploys.
     *
     * - A member who renewed automatically and was moved by staff onto a
     *   plan always paid at the gym kept no end date. Nothing bills a
     *   membership that does not renew by itself, so they got in for ever
     *   without paying. Their paid period now ends the day before the date
     *   they were next due, as a plan change does today, and never less than
     *   a week from today: nobody warned them, so they get time to pay at
     *   the kiosk or reception. A plan that costs nothing (a complimentary
     *   plan staff moved someone onto) is left alone and logged, since
     *   access for nothing may be what the gym meant. Code older than 26 Sep
     *   2026 did not stop the Direct Debit or card subscription on this
     *   move, so a row whose subscription is still running, or which has
     *   been paid for since the move, is left alone too, with a note for
     *   staff: ending it would turn the member away while the money is
     *   still taken.
     * - A membership cancelled at the end of its period whose automatic
     *   renewal was then turned back on was never charged (the nightly run
     *   skips anything with a cancellation date) and turned the member away
     *   as overdue once the date passed.
     *   Where staff turned it back on after the cancellation and the due date
     *   has not passed, that was the gym's latest decision: the member is
     *   staying. The cancellation is withdrawn, as turning auto-renew on
     *   does now, and the nightly run charges on the due date the member was
     *   already given. With no card or Direct Debit on file, the membership
     *   is marked as needing one, so the member portal asks for it first.
     *   Any other such row (turned back on by the member, at the kiosk or by
     *   a plan change, or whose due date has passed) goes back to ending on
     *   its last paid day. Nothing is charged to catch up. A row whose Direct
     *   Debit or card subscription is still running, or which has been paid
     *   for since the cancellation, is left alone: the member may be paying,
     *   and ending it would turn them away while the money is still taken.
     *
     * Every row changed or left for staff to check gets an entry in the
     * membership's history on the membership page, not only in the log.
     * Only rows that are still wrong are touched, and running it again does
     * nothing.
     *
     * This is the copy for a gym on its own database: tenant:migrate runs it
     * against the gym's schema, where its memberships and payments live. That
     * schema has no renewal_collection column, so the first repair finds
     * nothing to do there, and no renewal_preference_source column, so the
     * second repair never withdraws a cancellation there.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way: the rows
        // stay as wrong as they were.
        try {
            $this->endPayAtGymPlanChanges();
        } catch (\Throwable $e) {
            Log::error('Repair of pay-at-gym plan changes with no end date failed during migrate.', ['error' => $e->getMessage()]);
        }

        try {
            $this->repairCancelledMembershipsTurnedBackToAutomatic();
        } catch (\Throwable $e) {
            Log::error('Repair of cancelled memberships turned back to automatic failed during migrate.', ['error' => $e->getMessage()]);
        }
    }

    private function endPayAtGymPlanChanges(): void
    {
        if (! Schema::hasTable('memberships')
            || ! Schema::hasTable('membership_plans')
            || ! Schema::hasColumn('memberships', 'plan_changed_at')
            || ! Schema::hasColumn('membership_plans', 'renewal_collection')) {
            return;
        }

        $atGymPlans = MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('renewal_collection', MembershipPlan::RENEWAL_COLLECTION_AT_GYM)
            ->where(fn ($query) => $query->whereNull('commitment_type')->orWhere('commitment_type', MembershipPlan::COMMITMENT_ROLLING))
            ->get(['id', 'price']);

        $paidPlanIds = $atGymPlans->filter(fn (MembershipPlan $plan): bool => (float) $plan->price > 0)->pluck('id');
        $freePlanIds = $atGymPlans->reject(fn (MembershipPlan $plan): bool => (float) $plan->price > 0)->pluck('id');

        $query = fn ($planIds) => Membership::query()
            ->withoutGlobalScope('gym')
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', false)
            ->whereNull('end_date')
            ->whereNotNull('next_billing_date')
            ->whereNotNull('plan_changed_at')
            ->whereIn('membership_plan_id', $planIds);

        if ($freePlanIds->isNotEmpty()) {
            $query($freePlanIds)->select(['id', 'gym_id'])->chunkById(200, function ($memberships): void {
                foreach ($memberships as $membership) {
                    Log::info('Left a membership on a free pay-at-gym plan with no end date as it is. Staff may have meant it to be free.', [
                        'membership_id' => $membership->id,
                        'gym_id' => $membership->gym_id,
                    ]);
                }
            });
        }

        if ($paidPlanIds->isEmpty()) {
            return;
        }

        $earliest = today()->addDays(self::GRACE_DAYS);

        $query($paidPlanIds)->chunkById(200, function ($memberships) use ($earliest): void {
            foreach ($memberships as $membership) {
                try {
                    // Code older than 26 Sep 2026 did not stop the Direct
                    // Debit or card subscription on this plan change, so the
                    // member may still be paying every month. Ending the
                    // membership would turn them away while the money is
                    // still taken, and their payments never move the end
                    // date. Those rows are left for staff to check.
                    if ($this->leftBecauseStillPaidFor(
                        $membership,
                        $membership->plan_changed_at,
                        'Moved onto a plan paid at the gym, but it may still be paid for by Direct Debit or card, so it was left as it is. '
                            .'If the member should pay at the gym, stop their Direct Debit or card subscription. '
                            .'If they should keep paying that way, move them back to a plan that renews automatically.',
                    )) {
                        continue;
                    }

                    $nextDue = $membership->next_billing_date->copy()->startOfDay();
                    $endDate = $nextDue->copy()->subDay();
                    if ($endDate->lt($earliest)) {
                        $endDate = $earliest->copy();
                    }

                    $membership->forceFill([
                        'end_date' => $endDate->toDateString(),
                        'next_billing_date' => null,
                    ])->saveQuietly();

                    $this->recordHistory(
                        $membership,
                        ['auto_renew' => false, 'end_date' => null, 'next_billing_date' => $nextDue->toDateString()],
                        ['end_date' => $endDate->toDateString(), 'next_billing_date' => null],
                        'Moved onto a plan paid at the gym with no end date, so it was never charged. '
                            .'It now ends on '.$endDate->format('j M Y').'. The member pays at the kiosk or reception to renew.',
                    );

                    Log::info('Gave a pay-at-gym membership moved off automatic renewal its end date', [
                        'membership_id' => $membership->id,
                        'gym_id' => $membership->gym_id,
                        'end_date' => $endDate->toDateString(),
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Could not give a pay-at-gym membership its end date', [
                        'membership_id' => $membership->id,
                        'error' => $e->getMessage(),
                    ]);
                }
            }
        });
    }

    private function repairCancelledMembershipsTurnedBackToAutomatic(): void
    {
        if (! Schema::hasTable('memberships') || ! Schema::hasColumn('memberships', 'cancellation_requested_at')) {
            return;
        }

        $knowsWhoChose = Schema::hasColumn('memberships', 'renewal_preference_source')
            && Schema::hasColumn('memberships', 'renewal_preference_asked_at');

        Membership::query()
            ->withoutGlobalScope('gym')
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->whereNotNull('cancellation_requested_at')
            ->whereNotNull('cancelled_at')
            ->chunkById(200, function ($memberships) use ($knowsWhoChose): void {
                foreach ($memberships as $membership) {
                    try {
                        if ($knowsWhoChose && $this->staffKeptIt($membership)) {
                            $this->withdrawCancellation($membership);

                            continue;
                        }

                        $this->endOnLastPaidDay($membership);
                    } catch (\Throwable $e) {
                        Log::warning('Could not repair a cancelled membership turned back to automatic', [
                            'membership_id' => $membership->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            });
    }

    /**
     * Staff turned automatic renewal back on after the cancellation, and the
     * next payment is not due yet. Turning it on is how staff take a
     * cancellation back now, so that was the gym's latest decision.
     */
    private function staffKeptIt(Membership $membership): bool
    {
        $attributes = $membership->getAttributes();
        $source = (string) ($attributes['renewal_preference_source'] ?? '');
        $chosenAt = $attributes['renewal_preference_asked_at'] ?? null;

        if ($source !== MembershipRenewalPreferenceService::SOURCE_STAFF || $chosenAt === null) {
            return false;
        }

        if (Carbon::parse($chosenAt)->lt(Carbon::parse($membership->cancellation_requested_at))) {
            return false;
        }

        return $membership->next_billing_date !== null
            && $membership->next_billing_date->copy()->startOfDay()->gte(today());
    }

    /**
     * The same as MembershipRenewalPreferenceService::setMode does when staff
     * turn auto-renew on for a membership cancelled at the end of its
     * period. The due date stays, so nothing is charged early or twice.
     */
    private function withdrawCancellation(Membership $membership): void
    {
        $old = [
            'cancelled_at' => $membership->cancelled_at?->toIso8601String(),
            'cancellation_requested_at' => $membership->cancellation_requested_at?->toIso8601String(),
            'cancellation_reason' => $membership->cancellation_reason,
            'cancelled_by' => $membership->cancelled_by,
        ];

        $membership->forceFill([
            'cancelled_at' => null,
            'cancellation_requested_at' => null,
            'cancellation_reason' => null,
            'cancelled_by' => null,
            'end_date' => null,
        ])->saveQuietly();

        $nextDue = $membership->next_billing_date->copy();

        // Nothing to charge on the due date: the member portal asks them to
        // add a card or Direct Debit before then, as when staff turn
        // auto-renew on today (MembershipBillingStateService::
        // markPaymentMethodRequired). No email is sent from a deploy.
        $needsPaymentMethod = false;
        $flagged = [];
        try {
            if (! app(MembershipBillingStateService::class)->hasPaymentMethodOnFile($membership)) {
                $needsPaymentMethod = true;

                if (Schema::hasColumn('memberships', 'billing_state') && ! $membership->isPastDue()) {
                    $membership->forceFill(['billing_state' => Membership::BILLING_PAYMENT_METHOD_REQUIRED])->saveQuietly();
                    $flagged = ['billing_state' => Membership::BILLING_PAYMENT_METHOD_REQUIRED];
                }
            }
        } catch (\Throwable $e) {
            Log::warning('Could not check the payment method of a membership whose cancellation was withdrawn', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }

        $this->recordHistory(
            $membership,
            $old,
            [
                'cancelled_at' => null,
                'cancellation_requested_at' => null,
                'cancellation_reason' => null,
                'cancelled_by' => null,
                'auto_renew' => true,
                'next_billing_date' => $nextDue->toDateString(),
            ] + $flagged,
            'Cancellation withdrawn: staff turned auto-renew back on after cancelling. '
                .'The next payment is due on '.$nextDue->format('j M Y').'.'
                .($needsPaymentMethod ? ' There is no card or Direct Debit on file yet, so ask the member to add one before then.' : ''),
        );

        Log::info('Withdrew the cancellation of a membership staff had turned back to automatic renewal', [
            'membership_id' => $membership->id,
            'gym_id' => $membership->gym_id,
            'next_billing_date' => $nextDue->toDateString(),
        ] + $old);
    }

    private function endOnLastPaidDay(Membership $membership): void
    {
        if ($this->leftBecauseStillPaidFor(
            $membership,
            $membership->cancellation_requested_at,
            'Cancelled, then auto-renew was turned back on, and it may still be paid for, so it was left as it is. '
                .'If the member is leaving, cancel it. If they are staying, ask our support team to remove the cancellation.',
        )) {
            return;
        }

        // The cancellation date is the day after the last paid day, and
        // turning renewal back on made it the next due date.
        $paidUntil = $membership->next_billing_date?->copy()->startOfDay()
            ?? Carbon::parse($membership->cancelled_at)->startOfDay();
        $endDate = $membership->end_date?->copy()->startOfDay()
            ?? $paidUntil->copy()->subDay();
        $oldNextDue = $membership->next_billing_date?->toDateString();

        $membership->forceFill([
            'auto_renew' => false,
            'end_date' => $endDate->toDateString(),
            'next_billing_date' => null,
        ])->saveQuietly();

        $ended = $endDate->lt(today());

        $this->recordHistory(
            $membership,
            ['auto_renew' => true, 'end_date' => null, 'next_billing_date' => $oldNextDue],
            ['auto_renew' => false, 'end_date' => $endDate->toDateString(), 'next_billing_date' => null],
            'Cancelled, then auto-renew was turned back on, so it was never charged. '
                .($ended
                    ? 'It ended on '.$endDate->format('j M Y').', its last paid day. Sell a new membership if the member is staying.'
                    : 'It now ends on '.$endDate->format('j M Y').', its last paid day. Turn auto-renew on before then if the member is staying.'),
        );

        Log::warning('A cancelled membership had automatic renewal turned back on and was never charged. It ends on its last paid day.', [
            'membership_id' => $membership->id,
            'gym_id' => $membership->gym_id,
            'end_date' => $endDate->toDateString(),
        ]);
    }

    /**
     * Leave a row alone, and tell staff once, when it may still be paid for.
     * A check that fails counts as "may be": ending a membership the member
     * is paying for turns them away while the money is still taken.
     *
     * @param  mixed  $since  when the change this repair undoes was made
     */
    private function leftBecauseStillPaidFor(Membership $membership, mixed $since, string $note): bool
    {
        try {
            $stillPaying = $this->stillBeingPaidFor($membership, $since);
        } catch (\Throwable $e) {
            $stillPaying = ['could not check: '.$e->getMessage()];
        }

        if ($stillPaying === []) {
            return false;
        }

        Log::warning('A membership the repair would have ended was left alone because it may still be paid for. Staff should check it.', [
            'membership_id' => $membership->id,
            'gym_id' => $membership->gym_id,
            'why' => $stillPaying,
        ]);

        if (! $this->historyRecorded($membership)) {
            $this->recordHistory($membership, null, ['left_for_staff' => $stillPaying], $note);
        }

        return true;
    }

    /**
     * Why this membership may still be paid for: a GoCardless or Stripe
     * subscription still running for the member (or a Direct Debit
     * subscription still recorded on the membership), or a payment taken or
     * on its way since $since.
     *
     * @return list<string>
     */
    private function stillBeingPaidFor(Membership $membership, mixed $since): array
    {
        $why = [];

        foreach (app(MembershipRenewalPreferenceService::class)->providersStillCollecting($membership) as $provider) {
            $why[] = $provider.' subscription still running';
        }

        if ($why === [] && trim((string) $membership->gocardless_subscription_id) !== '') {
            $why[] = 'gocardless subscription still on the membership';
        }

        if (Schema::hasTable('payments') && Schema::hasColumn('payments', 'membership_id')) {
            $paidSince = DB::table('payments')
                ->where('membership_id', $membership->id)
                // A plan change from the member edit page writes a zero-amount
                // cash row. That is a record of the change, not money.
                ->where('amount', '>', 0)
                ->whereIn('status', ['pending', 'processing', 'submitted', 'confirmed', 'paid_out', 'paid', 'succeeded', 'completed'])
                ->when($since !== null, fn ($query) => $query->where('created_at', '>=', Carbon::parse($since)))
                ->exists();

            if ($paidSince) {
                $why[] = 'payment since the change';
            }
        }

        return $why;
    }

    private function historyRecorded(Membership $membership): bool
    {
        if (! Schema::hasTable('audit_logs')) {
            return false;
        }

        return DB::table('audit_logs')
            ->where('auditable_type', Membership::class)
            ->where('auditable_id', $membership->id)
            ->where('user_agent', 'System: '.self::REPAIR)
            ->exists();
    }

    /**
     * An entry in the membership's history, which the membership page shows
     * to staff, so a change made on deploy is not only in the log.
     *
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>  $new
     */
    private function recordHistory(Membership $membership, ?array $old, array $new, string $note): void
    {
        if (! Schema::hasTable('audit_logs')) {
            return;
        }

        try {
            DB::table('audit_logs')->insert([
                'uuid' => (string) Str::uuid(),
                'gym_id' => $membership->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => 'membership_change',
                'old_values' => $old === null ? null : json_encode($old),
                'new_values' => json_encode($new),
                'ip_address' => null,
                'user_agent' => 'System: '.self::REPAIR,
                'url' => null,
                'notes' => $note,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not write the history entry for a repaired membership', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: the old values were wrong.
     */
    public function down(): void
    {
    }
};
