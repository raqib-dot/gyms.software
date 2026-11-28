<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\OfflineHubEvent;
use App\Models\User;
use App\Models\Gym;
use App\Models\Transaction;
use App\Events\MembershipCreated;
use App\Events\MembershipExpiring;
use App\Events\MembershipCancelled;
use App\Exceptions\MemberHasPausedMembershipException;
use App\Exceptions\MembershipException;
use App\Exceptions\ProviderSubscriptionException;
use App\Services\Offline\OfflineOutboxRecorder;
use App\Support\EmailConsent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Carbon\Carbon;

class MembershipService
{
    public const DEFAULT_MIN_MEMBER_AGE_YEARS = 16;

    /**
     * How many days before its date a scheduled plan change is made for a
     * member whose GoCardless or Stripe subscription is still collecting.
     * GoCardless sends a collection to the bank a few working days before it
     * is due, and stopping the subscription after that does not stop it.
     */
    public const PROVIDER_PLAN_CHANGE_LEAD_DAYS = 7;

    /**
     * A scheduled plan change whose date passed more than this many days ago
     * is dropped by the nightly run, not made. A change booked now always
     * has a date and is made within days of it, so an older one was saved
     * by code from before 26 Sep 2026 that never made it. The member has
     * paid the old plan's price ever since, and making the change weeks or
     * months late moved them onto a plan staff had since moved them off.
     *
     * One the nightly run has already tried, and GoCardless or Stripe got in
     * the way, is not dropped: staff booked it and still expect it. It waits
     * until it can be made, and the membership's history says why it has
     * not been (applyPendingPlanChange).
     */
    public const STALE_PLAN_CHANGE_DAYS = 14;

    /** Billing profile metadata: the subscription we stopped for a pause. */
    private const SUBSCRIPTION_STOPPED_FOR_PAUSE = 'subscription_stopped_for_pause';

    /**
     * Billing profile metadata: a resumed membership still waiting for its
     * new GoCardless subscription. Once GoCardless has been asked for it,
     * the nightly run does not charge the mandate while it is there
     * (subscriptionRestartHoldsCharges).
     */
    public const SUBSCRIPTION_RESTART_PENDING = 'subscription_restart_pending';

    /**
     * Shown to staff on the GoCardless members screen, and to the member in
     * the portal, while a restart after a pause keeps failing. Without it
     * staff saw a member turned away as overdue with no failed payment and
     * no reason.
     */
    public const SUBSCRIPTION_RESTART_FAILING_REASON = 'Direct Debit did not restart after the pause. No payments are being taken until it does.';

    /**
     * A restart still failing on its second try, or on the member's due
     * date, is flagged for staff. One failure on the day is often GoCardless
     * being briefly down, and the flag also shows in the member portal.
     */
    private const SUBSCRIPTION_RESTART_FLAG_AFTER_ATTEMPTS = 2;

    /**
     * GoCardless only remembers an idempotency key for a limited time
     * (about 30 days). Past this age the key alone no longer stops a second
     * subscription, so a retry goes ahead only after GoCardless has been
     * asked which subscriptions the mandate already has.
     */
    private const SUBSCRIPTION_RESTART_KEY_SAFE_DAYS = 25;

    protected ?GoCardlessService $goCardlessService;
    
    public function __construct(
        protected PaymentService $paymentService,
        ?GoCardlessService $goCardlessService = null
    ) {
        $this->goCardlessService = $goCardlessService;
    }

    protected function minMemberAgeYears(): int
    {
        return (int) config('kiosk.min_member_age_years', self::DEFAULT_MIN_MEMBER_AGE_YEARS);
    }

    /**
     * Membership eligibility gate.
     *
     * IMPORTANT: we do this server-side so kiosk/POS/staff flows cannot bypass UI date pickers.
     */
    public function assertUserEligibleForMembership(User $user): void
    {
        // Only enforce for members; staff/admin accounts don't represent a gym-member membership.
        if (!$user->isMember()) {
            return;
        }

        $minAgeYears = $this->minMemberAgeYears();

        $dob = $user->date_of_birth;
        if ($dob === null) {
            throw MembershipException::dateOfBirthRequired($minAgeYears);
        }

        $age = $user->age;
        if ($age === null || $age < $minAgeYears) {
            throw MembershipException::memberTooYoung($minAgeYears);
        }
    }

    /**
     * Tell the gym's cloud node about a membership this PC sold or changed.
     *
     * Only does anything on the offline hub; the recorder returns null
     * everywhere else, so a cloud node runs this and nothing happens.
     *
     * Streamed on the member, which is the whole point of streams. A kiosk
     * registration writes the person and then their membership, and the
     * membership points at them: if it arrived first the cloud would have a
     * membership belonging to nobody. Items in one stream are sent in order
     * and a stuck one holds back only the rest of that member's day.
     */
    private function queueMembershipForCloud(
        Membership $membership,
        string $eventType = OfflineHubEvent::TYPE_MEMBERSHIP_STARTED,
    ): void {
        $recorder = app(OfflineOutboxRecorder::class);

        $recorder->record(
            $eventType,
            [$recorder->upsert($membership)],
            $recorder->streamForMember($membership->user?->uuid),
        );
    }

    /**
     * Create a new membership for a user
     *
     * Refuses a women-only plan for a member recorded as male, and the other
     * way round. A member with no gender recorded can still buy any plan.
     */
    public function createMembership(
        User $user,
        MembershipPlan $plan,
        array $options = []
    ): Membership {
        $this->assertUserEligibleForMembership($user);

        // Validate user doesn't have an active membership for this gym
        if ($user->hasActiveMembership()) {
            throw MembershipException::alreadyHasActiveMembership();
        }

        // A paused membership comes back by itself on its resume date and
        // restarts its Direct Debit, so selling a second one left the member
        // with two active memberships and billed for both. Only when the
        // money has not been taken yet: a checkout that has already charged
        // the member still gets its membership, and the paused one is then
        // refused a resume (resumeMembership) so it cannot bill on top.
        if (!(bool) ($options['paid_via_pos'] ?? false) && $this->hasPausedMembership($user)) {
            throw MemberHasPausedMembershipException::make();
        }

        // Validate plan is available. A plan hidden from the website is not
        // refused here: staff sell those, and the website, kiosk and till
        // check is_visible themselves before a plan gets this far.
        if (!$plan->canBeGivenToMembers()) {
            throw MembershipException::planNotAvailable();
        }

        // A contract or "always automatic" plan is charged without the
        // member present; a cash-only gym has nothing to charge it with.
        if (!$plan->canBeSoldBy($plan->gym)) {
            throw MembershipException::planNeedsCardOrDirectDebit();
        }

        // A gym that charges women and men differently sells a plan for each,
        // and neither plan is for the other half of the gym. Members whose
        // gender the gym never recorded are not blocked by this.
        if (!$plan->matchesGender($user->gender)) {
            throw MembershipException::planNotForMemberGender(strtolower($plan->audienceLabel()));
        }

        $retiredPasses = [];

        $queued = DB::transaction(function () use ($user, $plan, $options, &$retiredPasses) {
            // Anything still "active" is a day pass whose day has gone (the
            // check above let them through). It is marked expired now, so the
            // door and the kiosk go by the membership sold here. Left as it
            // was, the door picked the old pass and asked the member to buy
            // another one instead of paying for this.
            $retiredPasses = $this->retireLapsedOneOffPasses($user);

            // Set by the member CSV import, so its hundreds of rows do not
            // each send the new-member emails.
            $fromImport = (bool) ($options['from_import'] ?? false);

            $paymentMethod = $options['payment_method'] ?? 'direct_debit';
            $autoRenew = array_key_exists('auto_renew', $options)
                ? (bool) $options['auto_renew']
                : $this->isRecurringPaymentMethod($paymentMethod);

            // The plan has the final say on how it is collected: contracts and
            // "always automatic" rolling plans renew by themselves, "always at
            // the gym" plans never do. Only member-choice plans keep whatever
            // the caller decided.
            if ($plan->forcesAutomaticRenewal()) {
                $autoRenew = true;
            } elseif ($plan->forcesPayAtGym()) {
                $autoRenew = false;
            }

            // Sold now: dated on the gym's clock, not the server's. The Stripe
            // webhook that records a website sign-up runs on UTC, and west of
            // UTC in the gym's evening it dated the start tomorrow, so the
            // member who had just paid was turned away at the door.
            $startDate = $options['start_date'] ?? Membership::nowAtGym($plan->gym);
            if (!$startDate instanceof Carbon) {
                $startDate = Carbon::parse($startDate);
            }
            $endDate = $this->calculateEndDate($plan, $startDate, inferFromBillingPeriod: !$autoRenew);
            $deferActivation = (bool) ($options['defer_activation'] ?? false);
            $deferredStatus = trim((string) ($options['deferred_status'] ?? Membership::STATUS_PENDING));
            $initialStatus = $deferActivation && $deferredStatus !== ''
                ? $deferredStatus
                : Membership::STATUS_PENDING;

            $nextBillingDate = $this->calculateNextBillingDate($plan, $startDate);
            $billingDay = $options['billing_day'] ?? $startDate->day;
            // Passed by the staff member form (its Billing Start); every other
            // caller keeps one period after the start.
            if ($autoRenew && ($options['first_billing_date'] ?? null) !== null) {
                [$nextBillingDate, $billingDay] = $this->firstAutomaticPaymentDate(
                    $plan,
                    $startDate,
                    Carbon::parse($options['first_billing_date']),
                    $nextBillingDate,
                    (int) $billingDay,
                );
            }

            $membership = Membership::create([
                'uuid' => \Illuminate\Support\Str::uuid(),
                'gym_id' => $user->gym_id,
                'user_id' => $user->id,
                'membership_plan_id' => $plan->id,
                'status' => $initialStatus,
                'start_date' => $startDate,
                'end_date' => $endDate,
                'billing_day' => $billingDay,
                'next_billing_date' => $nextBillingDate,
                'price_paid' => $plan->price,
                // Left out, every membership sold here was saved as GBP.
                'currency' => (string) ($plan->currency ?: 'GBP'),
                'payment_method' => $paymentMethod,
                'auto_renew' => $autoRenew,
                // Fixed now so a later change to the plan's minimum term does
                // not move a contract somebody has already signed.
                'contract_ends_at' => $plan->contractMinimumEndDate($startDate)?->toDateString(),
                'notes' => $options['notes'] ?? null,
                // Where the member was asked how they want to renew, if they
                // were. Set here rather than stamped on afterwards because the
                // row is handed to the cloud outbox the moment this
                // transaction closes, and an afterthought never reaches it.
                'renewal_preference_asked_at' => ($options['renewal_preference_source'] ?? null) !== null ? now() : null,
                'renewal_preference_source' => $options['renewal_preference_source'] ?? null,
            ]);

            // Set to renew by itself but nothing to take it from yet: the
            // portal says so, and the due date turns it into unpaid.
            if ($autoRenew && (float) $plan->price > 0 && $paymentMethod !== 'direct_debit') {
                $billingState = app(MembershipBillingStateService::class);
                if (!$billingState->hasPaymentMethodOnFile($membership)) {
                    $billingState->markPaymentMethodRequired($membership);
                }
            }

            if ($deferActivation) {
                return $membership;
            }

            // Staff/admin assignment path: activate now without charging the member,
            // but still write a £0.00 payment row for auditability.
            if ((bool) ($options['activate_without_payment'] ?? false)) {
                $this->recordAdministrativePayment(
                    membership: $membership,
                    context: (string) ($options['payment_context'] ?? 'admin_membership_assignment'),
                    amount: (float) ($options['recorded_amount'] ?? 0.0),
                    paymentMethod: (string) ($paymentMethod ?: 'cash'),
                    metadata: is_array($options['payment_metadata'] ?? null)
                        ? $options['payment_metadata']
                        : [],
                );

                $membership->activate();
                try {
                    event(new MembershipCreated($membership, $fromImport));
                } catch (\Exception $eventException) {
                    Log::warning('MembershipCreated event dispatch failed', [
                        'membership_id' => $membership->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }

                return $membership->fresh();
            }

            $amountDue = (float) $plan->price;
            if ($amountDue <= 0) {
                $membership->activate();
                try {
                    event(new MembershipCreated($membership, $fromImport));
                } catch (\Exception $eventException) {
                    Log::warning('MembershipCreated event dispatch failed', [
                        'membership_id' => $membership->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }
                return $membership;
            }

            // Direct debit: create mandate setup URL when needed. We only activate
            // once the mandate exists and the initial payment succeeds.
            if ($paymentMethod === 'direct_debit') {
                $this->setupDirectDebitMandate($membership, $user, $options);

                if (!empty($membership->gocardless_mandate_id)) {
                    $payment = $this->paymentService->processPayment(
                        $membership->gym_id,
                        $membership->user_id,
                        $amountDue,
                        'direct_debit',
                        ['membership_id' => $membership->id, 'type' => 'initial']
                    );

                    // A Direct Debit payment stays pending until GoCardless
                    // confirms it; submitting it is enough to start the membership.
                    if ($payment->isSuccessful() || ($payment->status === 'pending' && filled($payment->provider_payment_id))) {
                        $membership->activate();
                        try {
                            event(new MembershipCreated($membership, $fromImport));
                        } catch (\Exception $eventException) {
                            Log::warning('MembershipCreated event dispatch failed', [
                                'membership_id' => $membership->id,
                                'error' => $eventException->getMessage(),
                            ]);
                        }
                    }
                }

                return $membership;
            }

            // Cash/card: sometimes the membership is being created AFTER a POS payment succeeds.
            // In that case, we should activate immediately without charging again.
            $paidViaPos = (bool) ($options['paid_via_pos'] ?? false);
            if ($paidViaPos) {
                $membership->update([
                    'last_payment_date' => now(),
                    'last_billing_date' => now(),
                ]);

                $membership->activate();
                try {
                    event(new MembershipCreated($membership, $fromImport));
                } catch (\Exception $eventException) {
                    Log::warning('MembershipCreated event dispatch failed', [
                        'membership_id' => $membership->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }

                return $membership->fresh();
            }

            // Otherwise, attempt payment immediately.
            $payment = $this->paymentService->processPayment(
                $membership->gym_id,
                $membership->user_id,
                $amountDue,
                $paymentMethod,
                ['membership_id' => $membership->id, 'type' => 'initial']
            );

            if ($payment->isSuccessful()) {
                $membership->activate();
                try {
                    event(new MembershipCreated($membership, $fromImport));
                } catch (\Exception $eventException) {
                    Log::warning('MembershipCreated event dispatch failed', [
                        'membership_id' => $membership->id,
                        'error' => $eventException->getMessage(),
                    ]);
                }
            }

            Log::info('Membership created', [
                'membership_id' => $membership->id,
                'user_id' => $user->id,
                'plan_id' => $plan->id,
                'status' => $membership->status,
            ]);

            return $membership;
        });

        foreach ($retiredPasses as $retiredPass) {
            $this->queueMembershipForCloud($retiredPass);
        }

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * A membership that was signed up for earlier has just been paid for and
     * switched on for the first time: pushed to the till, pay at reception,
     * or a Direct Debit checkout. createMembership() raised nothing for it
     * because it was not active yet, so the welcome email and the staff
     * new-member alert never went out. Raised once the payment is saved, with
     * the membership as it was saved, and a failure here never undoes the
     * payment.
     */
    public function announceFirstActivation(Membership $membership): void
    {
        DB::afterCommit(static function () use ($membership): void {
            try {
                event(new MembershipCreated($membership->fresh() ?? $membership));
            } catch (\Throwable $eventException) {
                Log::warning('MembershipCreated event dispatch failed', [
                    'membership_id' => $membership->id,
                    'error' => $eventException->getMessage(),
                ]);
            }
        });
    }

    /**
     * Mark the member's lapsed day passes (Membership::isLapsedOneOffPass)
     * expired, as they would be if anything ever did. Their day is over, so
     * this changes nothing the member can use. No emails go out.
     *
     * @return list<Membership>
     */
    private function retireLapsedOneOffPasses(User $user): array
    {
        $retired = [];

        $user->memberships()
            ->where('status', Membership::STATUS_ACTIVE)
            ->get()
            ->filter(fn (Membership $membership): bool => $membership->isLapsedOneOffPass())
            ->each(function (Membership $pass) use (&$retired): void {
                $pass->update([
                    'status' => Membership::STATUS_EXPIRED,
                    // When it actually ran out, not today.
                    'expired_at' => $pass->end_date->copy()->endOfDay(),
                ]);

                // Membership::expire() does the same; guarded because a
                // count that was never raised must not go below zero.
                $plan = $pass->membershipPlan()->withTrashed()->first();
                if ($plan instanceof MembershipPlan && (int) $plan->current_member_count > 0) {
                    $plan->decrementMemberCount();
                }

                $retired[] = $pass->fresh();
            });

        return $retired;
    }

    private function hasPausedMembership(User $user): bool
    {
        return Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $user->gym_id)
            ->where('user_id', $user->id)
            ->where('status', Membership::STATUS_PAUSED)
            ->exists();
    }

    /**
     * Refuse to start selling a member a new membership while one of theirs
     * is paused. createMembership() checks this too, but the Direct Debit
     * checkouts only write the membership once the member has been to
     * GoCardless and handed over their bank details, so they check it
     * before sending them there.
     *
     * @throws MemberHasPausedMembershipException
     */
    public function assertNoPausedMembership(User $user): void
    {
        if ($this->hasPausedMembership($user)) {
            throw MemberHasPausedMembershipException::make();
        }
    }

    /**
     * Another membership of this member's is active, so this paused one is
     * not resumed: resuming it would restart its Direct Debit and bill them
     * for both. It happens when a till or checkout sale that had already
     * taken the money was made while this one was paused.
     *
     * A one-off pass (a day pass bought at the till) never bills again, so
     * it does not count. Otherwise the pause ran on until the pass ran out,
     * and those days used up the member's pause allowance.
     */
    public function resumeBlockedByAnotherMembership(Membership $membership): bool
    {
        $oneOffPlanIds = MembershipPlan::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $membership->gym_id)
            ->where('commitment_type', MembershipPlan::COMMITMENT_ONE_OFF)
            ->select('id');

        return Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->whereKeyNot($membership->getKey())
            ->where('status', Membership::STATUS_ACTIVE)
            ->where(fn ($query) => $query->whereNull('membership_plan_id')->orWhereNotIn('membership_plan_id', $oneOffPlanIds))
            ->exists();
    }

    /**
     * Record an admin-originated payment row (often £0.00) without external handoff.
     */
    public function recordAdministrativePayment(
        Membership $membership,
        string $context,
        float $amount = 0.0,
        string $paymentMethod = 'cash',
        array $metadata = []
    ): void {
        $normalizedAmount = max(0.0, $amount);
        $method = trim($paymentMethod);
        if (!in_array($method, ['cash', 'card', 'direct_debit', 'bank_transfer'], true)) {
            $method = 'cash';
        }

        $baseMetadata = [
            'membership_id' => $membership->id,
            'type' => 'admin_manual_adjustment',
            'context' => trim($context) !== '' ? trim($context) : 'admin_manual_adjustment',
        ];

        $payment = $this->paymentService->processPayment(
            $membership->gym_id,
            $membership->user_id,
            $normalizedAmount,
            $method,
            array_merge($baseMetadata, $metadata),
        );

        if ($payment->isSuccessful()) {
            $membership->update([
                'last_payment_date' => now(),
                'last_billing_date' => now(),
            ]);
        }
    }

    /**
     * @param array{
     *     name?: mixed,
     *     first_name?: mixed,
     *     last_name?: mixed,
     *     email?: mixed,
     *     phone?: mixed,
     *     date_of_birth?: mixed,
     *     address_line_1?: mixed,
     *     address_line_2?: mixed,
     *     city?: mixed,
     *     county?: mixed,
     *     postcode?: mixed,
     *     country?: mixed,
     *     emergency_contact_name?: mixed,
     *     emergency_contact_phone?: mixed,
     *     transactional_consent?: mixed,
     *     marketing_consent?: mixed
     * } $attributes
     */
    public function findOrCreatePublicWebsiteMember(Gym $gym, array $attributes): User
    {
        $email = strtolower(trim((string) ($attributes['email'] ?? '')));
        $name = trim((string) ($attributes['name'] ?? ''));
        $firstName = trim((string) ($attributes['first_name'] ?? ''));
        $lastName = trim((string) ($attributes['last_name'] ?? ''));
        $phone = trim((string) ($attributes['phone'] ?? ''));
        $dateOfBirth = trim((string) ($attributes['date_of_birth'] ?? ''));
        $addressLine1 = trim((string) ($attributes['address_line_1'] ?? ''));
        $addressLine2 = trim((string) ($attributes['address_line_2'] ?? ''));
        $city = trim((string) ($attributes['city'] ?? ''));
        $county = trim((string) ($attributes['county'] ?? ''));
        $postcode = trim((string) ($attributes['postcode'] ?? ''));
        $country = trim((string) ($attributes['country'] ?? ''));
        $emergencyContactName = trim((string) ($attributes['emergency_contact_name'] ?? ''));
        $emergencyContactPhone = trim((string) ($attributes['emergency_contact_phone'] ?? ''));
        $transactionalConsent = array_key_exists('transactional_consent', $attributes)
            ? (bool) $attributes['transactional_consent']
            : null;
        $marketingConsent = array_key_exists('marketing_consent', $attributes)
            ? (bool) $attributes['marketing_consent']
            : null;

        if ($firstName === '' && $lastName === '' && $name !== '') {
            [$firstName, $lastName] = $this->splitFullName($name);
        }
        if ($firstName === '' && $lastName === '') {
            [$firstName, $lastName] = $this->splitFullName($email);
        }

        if ($name === '') {
            $name = trim($firstName . ' ' . $lastName);
        }

        $normalizedDob = null;
        if ($dateOfBirth !== '') {
            try {
                $normalizedDob = Carbon::parse($dateOfBirth)->toDateString();
            } catch (\Throwable) {
                $normalizedDob = null;
            }
        }

        $member = User::query()
            ->where('gym_id', $gym->id)
            ->where('role', 'member')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first();

        if ($member) {
            $notificationPreferences = is_array($member->notification_preferences)
                ? $member->notification_preferences
                : [];
            $notificationPreferences = EmailConsent::mergePreferences(
                existing: $notificationPreferences,
                transactional: $transactionalConsent,
                marketing: $marketingConsent,
                source: 'website_checkout',
            );

            $member->fill(array_filter([
                'name' => $name !== '' ? $name : null,
                'first_name' => $firstName !== '' ? $firstName : null,
                'last_name' => $lastName !== '' ? $lastName : null,
                'phone' => $phone !== '' ? $phone : null,
                'date_of_birth' => $normalizedDob,
                'address_line_1' => $addressLine1 !== '' ? $addressLine1 : null,
                'address_line_2' => $addressLine2 !== '' ? $addressLine2 : null,
                'city' => $city !== '' ? $city : null,
                'county' => $county !== '' ? $county : null,
                'postcode' => $postcode !== '' ? $postcode : null,
                'country' => $country !== '' ? $country : null,
                'emergency_contact_name' => $emergencyContactName !== '' ? $emergencyContactName : null,
                'emergency_contact_phone' => $emergencyContactPhone !== '' ? $emergencyContactPhone : null,
                'notification_preferences' => $notificationPreferences !== [] ? $notificationPreferences : null,
            ], static fn ($value): bool => $value !== null));
            $member->save();

            return $member->fresh() ?? $member;
        }

        $notificationPreferences = EmailConsent::mergePreferences(
            existing: [],
            transactional: $transactionalConsent,
            marketing: $marketingConsent,
            source: 'website_checkout',
        );

        $member = User::query()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'name' => $name !== '' ? $name : 'Member',
            'first_name' => $firstName !== '' ? $firstName : 'Member',
            'last_name' => $lastName !== '' ? $lastName : null,
            'email' => $email,
            'phone' => $phone !== '' ? $phone : null,
            'date_of_birth' => $normalizedDob,
            'address_line_1' => $addressLine1 !== '' ? $addressLine1 : null,
            'address_line_2' => $addressLine2 !== '' ? $addressLine2 : null,
            'city' => $city !== '' ? $city : null,
            'county' => $county !== '' ? $county : null,
            'postcode' => $postcode !== '' ? $postcode : null,
            'country' => $country !== '' ? $country : null,
            'emergency_contact_name' => $emergencyContactName !== '' ? $emergencyContactName : null,
            'emergency_contact_phone' => $emergencyContactPhone !== '' ? $emergencyContactPhone : null,
            'notification_preferences' => $notificationPreferences !== [] ? $notificationPreferences : null,
            'password' => Str::random(40),
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
        ]);

        // A website signup is the only time this member learns their sign-in
        // details; the account is created behind the scenes during checkout.
        app(MemberCredentialsEmailService::class)->sendWelcome($member);

        return $member;
    }

    /**
     * Renew an existing membership
     */
    public function renewMembership(Membership $membership, int $periods = 1): Membership
    {
        if (!$membership->canRenew()) {
            throw MembershipException::cannotRenew();
        }

        $periods = max(1, (int) $periods);

        $queued = DB::transaction(function () use ($membership, $periods) {
            $plan = $membership->membershipPlan;

            if (!$plan) {
                throw new \RuntimeException('Cannot renew membership without a plan');
            }

            $updates = [
                'status' => 'active',
                // Running again, so no longer expired. The reports count a
                // membership as active on a date only when this is empty or
                // later, and left a renewed member out for good.
                'expired_at' => null,
                'renewed_at' => now(),
                'renewal_count' => $membership->renewal_count + $periods,
            ];

            // Auto-renewing memberships use next_billing_date as the renewal signal.
            // IMPORTANT: renewals should extend from the current next_billing_date when it's
            // still in the future (so buying early truly adds time).
            if ($membership->auto_renew) {
                $baseNextBilling = $membership->next_billing_date && $membership->next_billing_date->isFuture()
                    ? $membership->next_billing_date
                    : now();

                $nextBilling = $baseNextBilling;
                for ($i = 0; $i < $periods; $i++) {
                    $nextBilling = $this->calculateNextBillingDate($plan, $nextBilling);
                }
                $updates['next_billing_date'] = $nextBilling;

                // If this membership also has a fixed end_date, extend it too.
                if ($membership->end_date) {
                    $baseEndDate = $membership->end_date->isPast() ? now() : $membership->end_date;
                    $newEndDate = $baseEndDate;

                    for ($i = 0; $i < $periods; $i++) {
                        $candidate = $this->calculateEndDate($plan, $newEndDate, inferFromBillingPeriod: true);
                        if (!$candidate) {
                            $newEndDate = null;
                            break;
                        }
                        $newEndDate = $candidate;
                    }

                    if ($newEndDate) {
                        $updates['end_date'] = $newEndDate;
                    }
                }
            } else {
                // Fixed-term memberships renew by extending their end_date.
                $baseEndDate = $membership->end_date;
                if (!$baseEndDate && $membership->next_billing_date && $membership->next_billing_date->isFuture()) {
                    // If we are switching from recurring to fixed-term, preserve any prepaid time.
                    $baseEndDate = $membership->next_billing_date;
                }

                if (!$baseEndDate || $baseEndDate->isPast()) {
                    $baseEndDate = now();
                }

                $newEndDate = $baseEndDate;
                for ($i = 0; $i < $periods; $i++) {
                    $candidate = $this->calculateEndDate($plan, $newEndDate, inferFromBillingPeriod: true);
                    if (!$candidate) {
                        $newEndDate = null;
                        break;
                    }
                    $newEndDate = $candidate;
                }

                $updates['end_date'] = $newEndDate;
            }

            $membership->update($updates);

            // A renewal is a payment made good, however it was taken: the
            // member is no longer past due.
            app(MembershipBillingStateService::class)->clearPastDue($membership);

            // Nor does a lapsed membership still owe the "Pay at reception"
            // bill the kiosk left for it. Left open, reception charged the
            // member again and added another period.
            \App\Support\Kiosk\ReceptionRenewalBills::voidSettled($membership);

            Log::info('Membership renewed', [
                'membership_id' => $membership->id,
                'auto_renew' => (bool) $membership->auto_renew,
                'periods' => $periods,
                'new_end_date' => $updates['end_date'] ?? null,
                'new_next_billing_date' => $updates['next_billing_date'] ?? null,
            ]);

            return $membership->fresh();
        });

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitFullName(string $name): array
    {
        $parts = collect(preg_split('/\s+/', trim($name)) ?: [])
            ->filter(fn (?string $part): bool => filled($part))
            ->values();

        if ($parts->isEmpty()) {
            return ['', ''];
        }

        if ($parts->count() === 1) {
            return [(string) $parts->first(), ''];
        }

        $lastName = (string) $parts->pop();

        return [
            $parts->implode(' '),
            $lastName,
        ];
    }

    /**
     * Pause a membership
     */
    public function pauseMembership(
        Membership $membership,
        Carbon $resumeDate,
        ?string $reason = null
    ): Membership {
        if (!$membership->canPause()) {
            throw MembershipException::cannotPause();
        }

        $gym = $membership->gym;
        $maxPauseDays = $gym->getSetting('max_membership_pause_days', 30);
        $pauseDays = now()->diffInDays($resumeDate);

        if ($pauseDays > $maxPauseDays) {
            throw MembershipException::pauseTooLong($maxPauseDays);
        }

        // A GoCardless or Stripe subscription collects on its own schedule,
        // so pausing only our record left the member paying for the weeks
        // they were frozen. Stop it first; if that fails, the membership is
        // not paused, so staff are not told billing stopped when it did not.
        $this->stopStripeSubscriptionForPause($membership);
        $this->stopGoCardlessSubscriptionForPause($membership);

        $queued = DB::transaction(function () use ($membership, $resumeDate, $reason) {
            $membership->pause($resumeDate, $reason);

            Log::info('Membership paused', [
                'membership_id' => $membership->id,
                'resume_date' => $resumeDate,
                'reason' => $reason,
            ]);

            return $membership->fresh();
        });

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * Resume a paused membership
     */
    public function resumeMembership(Membership $membership): Membership
    {
        // Deleted while paused: it must not come back, or restart its
        // Direct Debit, for a member staff have removed.
        if ($membership->trashed()) {
            throw MembershipException::notFound();
        }

        if (!$membership->isPaused()) {
            throw MembershipException::notPaused();
        }

        // The member was sold another membership while this one was paused.
        // Resuming it would restart its Direct Debit and bill them for both,
        // so it stays paused until staff cancel one of them.
        if ($this->resumeBlockedByAnotherMembership($membership)) {
            throw new MembershipException('This member already has another active membership. Cancel one of them before resuming this one.', 400);
        }

        $queued = DB::transaction(function () use ($membership) {
            // The paused days are added back everywhere they count: the end
            // date, the next charge, and a contract's term. Otherwise the
            // next charge would be for the weeks the member was away.
            // Calendar days, not elapsed hours: a pause started at 9am and
            // resumed by the early-morning run would otherwise lose a day.
            $pauseDuration = (int) $membership->paused_at->copy()->startOfDay()->diffInDays(today());

            $membership->update([
                'status' => 'active',
                'end_date' => $membership->end_date?->copy()->addDays($pauseDuration),
                'next_billing_date' => $membership->next_billing_date?->copy()->addDays($pauseDuration),
                'contract_ends_at' => $membership->contract_ends_at?->copy()->addDays($pauseDuration),
                // A plan change booked from the next billing period moves
                // with that period. Left behind, it was made mid-period on
                // the night of the resume, or dropped as out of date after a
                // long pause.
                'plan_change_effective_date' => $membership->plan_change_effective_date?->copy()->addDays($pauseDuration),
                // The allowance is only an allowance if pauses use it up.
                'pause_days_used' => (int) $membership->pause_days_used + $pauseDuration,
                'paused_at' => null,
                'pause_reason' => null,
                'pause_resume_date' => null,
            ]);

            Log::info('Membership resumed', [
                'membership_id' => $membership->id,
                'days_paused' => $pauseDuration,
            ]);

            return $membership->fresh();
        });

        $queued = $this->restartGoCardlessSubscriptionAfterPause($queued);

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * Members who joined through the website checkout pay by a Stripe
     * subscription, and only GoCardless was stopped for a pause: Stripe
     * kept charging the card every period of the freeze. The subscription
     * is cancelled rather than paused at Stripe, because Stripe's cycle
     * would carry on from its old dates while ours moves on by the paused
     * days. Its card is kept first, so from the resumed due date the nightly
     * run charges that card, as for any member with a saved card. With no
     * card to keep, the membership is not paused.
     *
     * A subscription Stripe has already cancelled (a missed webhook) is not
     * collecting, so the pause goes ahead. One Stripe cannot find in the
     * account connected now (set up in the gym's old account), or a gym no
     * longer connected, gets the same guidance as a cancel: trying again
     * would never work.
     *
     * @throws ProviderSubscriptionException when Stripe would not stop it
     */
    private function stopStripeSubscriptionForPause(Membership $membership): void
    {
        // Only a membership that renews by itself is billed from here after
        // the pause, the same rule as for Direct Debit.
        if (!$membership->auto_renew || !MemberBillingProfile::storageReady()) {
            return;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
        $subscriptionId = trim((string) $profile?->provider_subscription_id);
        if (!$profile || $subscriptionId === '') {
            return;
        }

        $status = strtolower(trim((string) $profile->subscription_status));
        if (in_array($status, ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'], true)) {
            return;
        }

        $this->keepCardFromStripeSubscription($membership, forPause: true);

        $membership->loadMissing('gym');
        $why = app(MembershipRenewalChargeService::class)->stopStripeSubscription($membership->gym, $profile, $membership);

        if ($why !== null) {
            Log::warning('Could not stop the Stripe subscription for a paused membership', [
                'membership_id' => $membership->id,
                'why' => $why,
            ]);

            throw new ProviderSubscriptionException($this->providerRefusedMessage('stripe', $why, 'pause'), 422);
        }
    }

    /**
     * Stop the member's GoCardless subscription for the pause. The mandate
     * stays, and a new subscription starts from the member's own due date
     * when they come back (restartGoCardlessSubscriptionAfterPause).
     *
     * It is cancelled rather than paused at GoCardless. A contract's
     * subscription has a fixed number of collections, and GoCardless will
     * not pause one of those with no end, so every contract member was
     * refused a pause. And a resumed subscription carries on from its old
     * dates and never collects a charge skipped during the pause, while our
     * next due date had moved on by the paused days: the member was turned
     * away as overdue until GoCardless next collected.
     *
     * @throws ProviderSubscriptionException when GoCardless would not stop it
     */
    private function stopGoCardlessSubscriptionForPause(Membership $membership): void
    {
        // Only a membership that renews by itself is billed by the
        // subscription, and only that one gets a new subscription back.
        if (!$membership->auto_renew) {
            return;
        }

        $this->resetSubscriptionRestartForPause($membership);

        $profile = $this->goCardlessSubscriptionProfile($membership);
        if (!$profile) {
            return;
        }

        $status = strtolower(trim((string) $profile->subscription_status));
        if (in_array($status, ['cancelled', 'canceled', 'expired', 'finished'], true)) {
            return;
        }

        $subscriptionId = trim((string) $profile->provider_subscription_id);

        try {
            $membership->loadMissing('gym');
            app(GoCardlessBillingService::class)->cancelSubscriptionForProfile($membership->gym, $profile);
        } catch (\Throwable $e) {
            $why = app(MembershipRenewalChargeService::class)->goCardlessStopFailure($membership->gym, $e);

            if ($why !== null) {
                Log::warning('Could not stop the GoCardless subscription for a paused membership', [
                    'membership_id' => $membership->id,
                    'why' => $why,
                    'error' => $e->getMessage(),
                ]);

                // Not connected, or not in the account connected now: trying
                // again never works, so staff are told what does.
                throw new ProviderSubscriptionException($this->providerRefusedMessage('gocardless', $why, 'pause'), 422);
            }

            // GoCardless had already cancelled or finished it (the gym did it
            // in its dashboard, a contract's collections ran out, or the
            // webhook was missed). It is not collecting, so the pause goes
            // ahead: refusing it sent staff to try again, and that never
            // worked. Nothing is marked for a new subscription after the
            // pause either. The member is billed as they were before it, and
            // a subscription the gym or GoCardless ended does not come back.
            $profile->forceFill(['subscription_status' => 'cancelled', 'next_billing_date' => null])->save();

            Log::info('GoCardless subscription was already stopped when the membership was paused', [
                'membership_id' => $membership->id,
                'subscription_id' => $subscriptionId,
            ]);

            if ($membership->gocardless_subscription_id) {
                $membership->forceFill(['gocardless_subscription_id' => null])->save();
            }

            return;
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata[self::SUBSCRIPTION_STOPPED_FOR_PAUSE] = [
            'membership_id' => (int) $membership->id,
            'subscription_id' => $subscriptionId,
            'at' => now()->toIso8601String(),
        ];
        $profile->forceFill(['metadata' => $metadata])->save();

        if ($membership->gocardless_subscription_id) {
            $membership->forceFill(['gocardless_subscription_id' => null])->save();
        }
    }

    /**
     * Paused again while the subscription from the last pause is still
     * waiting to start. If GoCardless was asked for it, it may have made it
     * without our hearing back. Nothing we hold would stop that one
     * collecting through this pause: the profile still shows the old
     * subscription, which is cancelled. Stop any such subscription, and
     * start the wait again with a new key, so the next resume is not handed
     * back the subscription just stopped.
     *
     * @throws ProviderSubscriptionException when GoCardless could not be asked
     */
    private function resetSubscriptionRestartForPause(Membership $membership): void
    {
        [$profile, $pending] = $this->pendingSubscriptionRestartFor($membership);

        // Never asked for, so no subscription can exist. The next resume
        // carries on with the same wait.
        if (!$profile || (int) ($pending['attempts'] ?? 0) === 0) {
            return;
        }

        if (!$this->cancelUnrecordedRestartSubscriptions($membership, $profile)) {
            throw new ProviderSubscriptionException(
                "We could not pause the member's Direct Debit just now, so the membership has not been paused. Try again in a few minutes.",
                422,
            );
        }

        $this->clearPendingSubscriptionRestart($profile);
        $this->savePendingSubscriptionRestart($profile, [
            'membership_id' => (int) $membership->id,
            'idempotency_key' => 'subscription-after-pause:' . $membership->uuid . ':' . now()->format('YmdHis'),
            'attempts' => 0,
            'at' => now()->toIso8601String(),
        ]);
    }

    /**
     * A membership coming back from a pause gets a new GoCardless
     * subscription on the same mandate. The "stopped for the pause" note
     * becomes a "restart pending" note before GoCardless is asked, so that
     * if the request fails, or times out after GoCardless has made the
     * subscription, the nightly run tries again with the same idempotency
     * key and does not charge the mandate on top
     * (restartPendingGoCardlessSubscription).
     *
     * The member is already let in by now, so a failure is logged rather
     * than undoing the resume.
     */
    private function restartGoCardlessSubscriptionAfterPause(Membership $membership): Membership
    {
        if (!MemberBillingProfile::storageReady()) {
            return $membership;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        $stopped = $profile ? data_get($profile->metadata, self::SUBSCRIPTION_STOPPED_FOR_PAUSE) : null;
        if ($profile && is_array($stopped) && (int) ($stopped['membership_id'] ?? 0) === (int) $membership->id) {
            $oldSubscriptionId = trim((string) ($stopped['subscription_id'] ?? ''));
            $from = $membership->next_billing_date?->copy()->startOfDay();

            $metadata = is_array($profile->metadata) ? $profile->metadata : [];
            unset($metadata[self::SUBSCRIPTION_STOPPED_FOR_PAUSE]);

            $waiting = $metadata[self::SUBSCRIPTION_RESTART_PENDING] ?? null;
            $waitingFor = is_array($waiting) ? (int) ($waiting['membership_id'] ?? 0) : 0;

            if ($membership->auto_renew && $from instanceof Carbon && $waitingFor > 0 && $waitingFor !== (int) $membership->id) {
                // The profile holds one waiting restart. Writing over another
                // membership's would let the nightly run charge the mandate
                // for that one on top of a subscription GoCardless may have
                // made for it. This membership gets no new subscription; the
                // nightly run charges its mandate on its due dates while no
                // subscription runs on the profile.
                Log::warning('A resumed membership did not get a new GoCardless subscription: another membership on the same profile is still waiting for one', [
                    'membership_id' => $membership->id,
                    'waiting_membership_id' => $waitingFor,
                    'profile_id' => $profile->id,
                ]);
            } elseif ($membership->auto_renew && $from instanceof Carbon) {
                $metadata[self::SUBSCRIPTION_RESTART_PENDING] = [
                    'membership_id' => (int) $membership->id,
                    'idempotency_key' => 'subscription-after-pause:' . ($oldSubscriptionId !== '' ? $oldSubscriptionId : $membership->uuid . ':' . $from->toDateString()),
                    'attempts' => 0,
                    'at' => now()->toIso8601String(),
                ];
            }

            $profile->forceFill(['metadata' => $metadata])->save();
        }

        $this->restartPendingGoCardlessSubscription($membership);

        return $membership->fresh() ?? $membership;
    }

    /**
     * Start the GoCardless subscription a resumed membership is waiting for.
     * Called on resume and by the nightly run's restart step, which runs
     * before anything is charged, until it works. GoCardless is asked at
     * most once a day.
     *
     * Returns null when this membership has no restart waiting, true when the
     * subscription is now running, and false when it is still waiting. Once
     * GoCardless has been asked, the nightly run must not charge the mandate
     * while it waits (subscriptionRestartHoldsCharges): a request that timed
     * out may have made the subscription at GoCardless, and it would collect
     * as well. Before asking again, the mandate's subscriptions are looked
     * up and one made for this membership is taken as the member's. The
     * same idempotency key is also sent every time, for as long as
     * GoCardless remembers it. A restart that keeps failing is flagged for
     * staff on the GoCardless members screen.
     *
     * A member who still owes a period when they come back is not restarted
     * yet. The failed payment is retried on its own, and a subscription
     * starting now would collect for days that payment also covers. Once
     * the arrears are paid, the next due date is the day after the paid
     * period, which may be weeks or months ago. The periods since then are
     * charged from the mandate first, one each night, as for any Direct
     * Debit member, and the subscription starts once the due date is today
     * or later. Starting it straight away left all of those periods unpaid.
     *
     * If GoCardless cannot collect on a due date of today or later (a new
     * mandate's lead time, weekends or bank holidays), the due date moves to
     * the first day it can, so the member is never shown as overdue while
     * nothing is being collected. Those few days are not charged. That is on
     * purpose: charging them by a one-off payment as well would take two
     * collections from the member within days of each other. When a restart
     * that GoCardless has already been asked for keeps failing, the days it
     * fails for are not charged either, since a one-off payment could land
     * on top of a subscription we never heard back about.
     */
    public function restartPendingGoCardlessSubscription(Membership $membership): ?bool
    {
        [$profile, $pending] = $this->pendingSubscriptionRestartFor($membership);
        if (!$profile) {
            return null;
        }

        $membership = $membership->fresh() ?? $membership;

        // Paused again: the next resume picks it up.
        if ($membership->isPaused() && !$membership->trashed()) {
            return false;
        }

        $from = $membership->next_billing_date?->copy()->startOfDay();
        $mandateStatus = strtolower(trim((string) $profile->mandate_status));
        $subscriptionStatus = strtolower(trim((string) $profile->subscription_status));
        $reasonToDrop = match (true) {
            // Deleting leaves the row active and renewing, and the nightly
            // run reads deleted rows too.
            $membership->trashed()
                => 'the membership was deleted',
            !$membership->isActive() || $membership->cancelled_at !== null || !$membership->auto_renew || !$from instanceof Carbon
                => 'the membership no longer renews automatically',
            trim((string) $profile->provider_mandate_id) === '' || in_array($mandateStatus, ['cancelled', 'failed', 'expired'], true)
                => 'the mandate is no longer usable',
            trim((string) $profile->provider_subscription_id) !== ''
                && !in_array($subscriptionStatus, ['cancelled', 'canceled', 'expired', 'finished'], true)
                => 'a new subscription is already running',
            default => null,
        };

        $attempts = (int) ($pending['attempts'] ?? 0);

        if ($reasonToDrop !== null) {
            // A request that may have reached GoCardless could have made a
            // subscription we never heard back about, and it would go on
            // collecting from a member who has left, or who already pays by
            // another subscription. Stop it before letting go. A cancelled or
            // failed mandate needs nothing: GoCardless stops every
            // subscription on it. If GoCardless cannot be asked, the note is
            // kept and the nightly run tries again.
            if ($attempts > 0
                && $reasonToDrop !== 'the mandate is no longer usable'
                && !$this->cancelUnrecordedRestartSubscriptions($membership, $profile)) {
                return null;
            }

            $this->clearPendingSubscriptionRestart($profile);

            Log::info('Dropped a GoCardless subscription restart after a pause', [
                'membership_id' => $membership->id,
                'profile_id' => $profile->id,
                'reason' => $reasonToDrop,
                'earlier_attempts' => $attempts,
            ]);

            return null;
        }

        if ($membership->isPastDue()) {
            return false;
        }

        // GoCardless has never been asked, so no subscription can exist, and
        // the due date has already gone by. The periods since then are
        // charged from the mandate first (subscriptionRestartHoldsCharges
        // lets the nightly charge through); a subscription started now would
        // skip them.
        if ($attempts === 0 && $from->lt(today())) {
            return false;
        }

        // Asked already today, for example by the resume the nightly run made
        // just before its restart step. Once a day is enough, and the count
        // staff read stays a count of days.
        if ($this->subscriptionRestartTriedToday($pending)) {
            return false;
        }

        // Written down before GoCardless is asked, so a request cut off half
        // way (the job killed, the server restarted) still counts as one that
        // may have made a subscription, and nothing charges the mandate on
        // top of it.
        $pending['attempts'] = $attempts + 1;
        $pending['last_attempt_at'] = now()->toIso8601String();
        $pending['first_attempt_at'] ??= $pending['last_attempt_at'];
        $this->savePendingSubscriptionRestart($profile, $pending);

        try {
            $firstCharge = $this->subscriptionFromEarlierRestart($membership, $profile, $pending, $attempts, $from)
                ?? app(GoCardlessBillingService::class)->startSubscriptionFrom(
                    $membership,
                    $profile,
                    $from,
                    (string) ($pending['idempotency_key'] ?? ('subscription-after-pause:' . $membership->uuid . ':' . $from->toDateString())),
                );
        } catch (\Throwable $e) {
            $pending['last_error'] = Str::limit($e->getMessage(), 250);
            $this->savePendingSubscriptionRestart($profile, $pending);
            $this->flagFailingSubscriptionRestart($profile, (int) $pending['attempts'], $from);

            Log::error('Could not start a new GoCardless subscription after a pause; the member will not be charged until it starts', [
                'membership_id' => $membership->id,
                'profile_id' => $profile->id,
                'next_billing_date' => $from->toDateString(),
                'attempts' => $pending['attempts'],
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        $this->clearPendingSubscriptionRestart($profile);

        // A contract that ends at its term with no collection left to take:
        // nothing was made at GoCardless, and the nightly run ends the
        // contract on its date.
        if ($firstCharge === null) {
            Log::info('Dropped a GoCardless subscription restart after a pause', [
                'membership_id' => $membership->id,
                'profile_id' => $profile->id,
                'reason' => 'the contract owes no more collections',
                'earlier_attempts' => $attempts,
            ]);

            return null;
        }

        if ($firstCharge->gt($from)) {
            $membership->forceFill(['next_billing_date' => $firstCharge->toDateString()])->save();
        }

        return true;
    }

    /**
     * Whether the nightly charge must leave this membership's mandate alone
     * because the subscription it gets back after a pause has not started.
     * Only reads: the nightly run's restart step, just before the charges,
     * is what asks GoCardless. Asking again here called GoCardless twice a
     * night for every member waiting.
     *
     * It does not hold while GoCardless has never been asked and the due
     * date has gone by: no subscription can exist, and the periods since the
     * due date are charged from the mandate before the subscription starts.
     */
    public function subscriptionRestartHoldsCharges(Membership $membership): bool
    {
        [$profile, $pending] = $this->pendingSubscriptionRestartFor($membership);
        if (!$profile) {
            return false;
        }

        $from = $membership->next_billing_date?->copy()->startOfDay();
        $neverAsked = (int) ($pending['attempts'] ?? 0) === 0;

        return !($neverAsked && $from instanceof Carbon && $from->lt(today()));
    }

    /**
     * The member's GoCardless profile and the restart it holds for this
     * membership, or two nulls.
     *
     * @return array{0: ?MemberBillingProfile, 1: ?array<string, mixed>}
     */
    private function pendingSubscriptionRestartFor(Membership $membership): array
    {
        if (!MemberBillingProfile::storageReady()) {
            return [null, null];
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');
        $pending = $profile ? data_get($profile->metadata, self::SUBSCRIPTION_RESTART_PENDING) : null;
        if (!$profile || !is_array($pending) || (int) ($pending['membership_id'] ?? 0) !== (int) $membership->id) {
            return [null, null];
        }

        return [$profile, $pending];
    }

    /**
     * The subscription an earlier request for this restart made at
     * GoCardless without our hearing back, now taken as the member's, or
     * null when there is none and GoCardless should be asked for one.
     *
     * @param  array<string, mixed>  $pending
     * @return Carbon|null its first collection date
     *
     * @throws \RuntimeException when GoCardless cannot be asked and the key
     *                           is too old to stop a second subscription
     */
    private function subscriptionFromEarlierRestart(Membership $membership, MemberBillingProfile $profile, array $pending, int $earlierAttempts, Carbon $from): ?Carbon
    {
        if ($earlierAttempts === 0) {
            return null;
        }

        $goCardless = app(GoCardlessBillingService::class);

        try {
            $made = $goCardless->unrecordedSubscriptionsFor($membership, $profile);
        } catch (\Throwable $e) {
            if (!$this->subscriptionRestartKeyIsFresh($pending)) {
                throw new \RuntimeException('Could not check GoCardless for a subscription made by an earlier try: ' . $e->getMessage(), 0, $e);
            }

            // GoCardless still remembers the key, so asking again cannot
            // make a second subscription.
            return null;
        }

        if ($made === []) {
            return null;
        }

        $membership->loadMissing('gym');
        $kept = array_shift($made);
        $firstCharge = $goCardless->recordRestartedSubscription($membership, $profile, $kept, $from);

        // More than one means a forgotten key made another. Only one may
        // collect.
        foreach ($made as $extra) {
            $goCardless->cancelUnrecordedSubscription($membership->gym, (string) data_get($extra, 'id', ''));
        }

        Log::warning('Found the GoCardless subscription an earlier restart made without our hearing back', [
            'membership_id' => $membership->id,
            'profile_id' => $profile->id,
            'subscription_id' => (string) data_get($kept, 'id', ''),
            'stopped_extra' => count($made),
        ]);

        return $firstCharge;
    }

    /**
     * Stop any subscription an earlier restart request made at GoCardless
     * that we never heard back about. False when GoCardless could not be
     * asked, or would not stop one.
     */
    private function cancelUnrecordedRestartSubscriptions(Membership $membership, MemberBillingProfile $profile): bool
    {
        $goCardless = app(GoCardlessBillingService::class);
        $membership->loadMissing('gym');

        try {
            foreach ($goCardless->unrecordedSubscriptionsFor($membership, $profile) as $subscription) {
                $subscriptionId = (string) data_get($subscription, 'id', '');
                $goCardless->cancelUnrecordedSubscription($membership->gym, $subscriptionId);

                Log::warning('Stopped a GoCardless subscription an earlier restart made without our hearing back', [
                    'membership_id' => $membership->id,
                    'profile_id' => $profile->id,
                    'subscription_id' => $subscriptionId,
                ]);
            }
        } catch (\Throwable $e) {
            Log::warning('Could not check GoCardless for a subscription an earlier restart may have made', [
                'membership_id' => $membership->id,
                'profile_id' => $profile->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return true;
    }

    /**
     * Show staff a restart that keeps failing: the member's row on the
     * GoCardless members screen asks them to follow up, with the reason.
     */
    private function flagFailingSubscriptionRestart(MemberBillingProfile $profile, int $attempts, Carbon $from): void
    {
        if ($attempts < self::SUBSCRIPTION_RESTART_FLAG_AFTER_ATTEMPTS && $from->gt(today())) {
            return;
        }

        $profile->refresh();

        // Something else already asked staff to act. Its reason stays.
        if ($profile->action_required) {
            return;
        }

        $profile->forceFill([
            'action_required' => true,
            'action_reason' => self::SUBSCRIPTION_RESTART_FAILING_REASON,
        ])->save();
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    private function subscriptionRestartTriedToday(array $pending): bool
    {
        $last = trim((string) ($pending['last_attempt_at'] ?? ''));
        if ($last === '') {
            return false;
        }

        try {
            return Carbon::parse($last)->setTimezone(now()->getTimezone())->toDateString() === today()->toDateString();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Whether GoCardless still remembers the key of the first request for
     * this restart. Notes written before first_attempt_at was kept were
     * made on the resume, which asked straight away.
     *
     * @param  array<string, mixed>  $pending
     */
    private function subscriptionRestartKeyIsFresh(array $pending): bool
    {
        $first = trim((string) ($pending['first_attempt_at'] ?? $pending['at'] ?? ''));
        if ($first === '') {
            return false;
        }

        try {
            return Carbon::parse($first)->gt(now()->subDays(self::SUBSCRIPTION_RESTART_KEY_SAFE_DAYS));
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $pending
     */
    private function savePendingSubscriptionRestart(MemberBillingProfile $profile, array $pending): void
    {
        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata[self::SUBSCRIPTION_RESTART_PENDING] = $pending;
        $profile->forceFill(['metadata' => $metadata])->save();
    }

    private function clearPendingSubscriptionRestart(MemberBillingProfile $profile): void
    {
        $profile->refresh();
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        unset($metadata[self::SUBSCRIPTION_RESTART_PENDING]);
        $updates = ['metadata' => $metadata];

        // Our own warning to staff goes with the note. One set for anything
        // else stays.
        if ($profile->action_required && $profile->action_reason === self::SUBSCRIPTION_RESTART_FAILING_REASON) {
            $updates['action_required'] = false;
            $updates['action_reason'] = null;
        }

        $profile->forceFill($updates)->save();
    }

    private function goCardlessSubscriptionProfile(Membership $membership): ?MemberBillingProfile
    {
        if (!MemberBillingProfile::storageReady()) {
            return null;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'gocardless');

        return $profile && trim((string) $profile->provider_subscription_id) !== '' ? $profile : null;
    }

    /**
     * Cancel a membership
     */
    public function cancelMembership(
        Membership $membership,
        string $reason,
        bool $immediate = false
    ): Membership {
        if ($membership->hasMinimumContractTermRemaining()) {
            throw MembershipException::minTermNotMet();
        }

        if (!$membership->canCancel()) {
            throw MembershipException::cannotCancel();
        }

        // Stop the Direct Debit or card subscription before the membership is
        // cancelled. If it will not stop, nothing is cancelled: saying
        // "cancelled" while it went on taking money every month from a member
        // who had left is worse than asking staff to try again.
        $this->stopProviderCollectionForCancel($membership);

        $queued = DB::transaction(function () use ($membership, $reason, $immediate) {
            if ($immediate) {
                $membership->cancel(null, $reason);
            } else {
                // Schedule cancellation at end of billing period. A rolling
                // plan has no end date, only a next billing date, so without
                // one the membership stayed active and let the member in for
                // ever. The last paid day becomes the end date, the same way
                // switching to pay-at-gym records it.
                $paidUntil = $membership->next_billing_date?->copy()->startOfDay();
                $endDate = $membership->end_date ?? $paidUntil?->copy()->subDay();

                $membership->update([
                    'cancellation_requested_at' => now(),
                    'cancellation_reason' => $reason,
                    'cancelled_at' => $membership->end_date ?? $membership->next_billing_date,
                    'end_date' => $endDate?->toDateString(),
                    'next_billing_date' => null,
                    'auto_renew' => false,
                    // A plan change booked for the next period: there is none.
                    'pending_plan_id' => null,
                    'plan_change_effective_date' => null,
                ]);
            }

            // Cancel any pending payments
            $this->cancelPendingPayments($membership);

            try {
                event(new MembershipCancelled($membership));
            } catch (\Exception $eventException) {
                Log::warning('MembershipCancelled event dispatch failed', [
                    'membership_id' => $membership->id,
                    'error' => $eventException->getMessage(),
                ]);
            }

            Log::info('Membership cancelled', [
                'membership_id' => $membership->id,
                'reason' => $reason,
                'immediate' => $immediate,
            ]);

            return $membership->fresh();
        });

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * Cancelling only touched our own records, so a GoCardless or Stripe
     * subscription kept collecting from a member who had left. The
     * subscription belongs to the member's billing profile, not to one
     * membership, so it is left alone while another membership at the same
     * gym still renews automatically.
     *
     * cancelProviderSubscriptions() only logs a failed GoCardless or Stripe
     * call, so what is still running is read back afterwards, as a plan
     * change and a switch to pay-at-gym do.
     *
     * @throws ProviderSubscriptionException when a subscription is still collecting
     */
    private function stopProviderCollectionForCancel(Membership $membership): void
    {
        // Only the gym scope is lifted: a deleted membership keeps its status
        // and auto-renew, and must not count as one that still renews.
        $otherRenewing = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $membership->gym_id)
            ->where('user_id', $membership->user_id)
            ->whereKeyNot($membership->getKey())
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->exists();

        if ($otherRenewing) {
            Log::warning('Membership cancelled but provider subscription kept for another renewing membership', [
                'membership_id' => $membership->id,
                'user_id' => $membership->user_id,
            ]);

            return;
        }

        $preferences = app(MembershipRenewalPreferenceService::class);
        $subscriptionIdOnMembership = $membership->gocardless_subscription_id;
        $failures = [];

        try {
            $failures = app(MembershipRenewalChargeService::class)->cancelProviderSubscriptions($membership);
        } catch (\Throwable $e) {
            Log::warning('Could not stop provider collection when cancelling a membership', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }

        $stillCollecting = $preferences->providersStillCollecting($membership);
        if ($stillCollecting === []) {
            return;
        }

        Log::warning('Membership not cancelled: its provider subscription could not be stopped', [
            'membership_id' => $membership->id,
            'still_collecting' => $stillCollecting,
        ]);

        // Keep the id on the membership so the GoCardless console still
        // shows the subscription that is collecting.
        if ($subscriptionIdOnMembership && !$membership->gocardless_subscription_id) {
            $membership->forceFill(['gocardless_subscription_id' => $subscriptionIdOnMembership])->save();
        }

        $provider = $stillCollecting[0];

        throw new ProviderSubscriptionException(
            $this->providerRefusedMessage($provider, $failures[$provider] ?? MembershipRenewalChargeService::STOP_FAILED, 'cancel'),
            422,
        );
    }

    /**
     * Trying again only helps when GoCardless or Stripe was briefly out of
     * reach. When the gym is no longer connected, or the subscription is not
     * in the account connected now, staff are told what does help: support
     * can mark a subscription the gym has cancelled itself as stopped.
     *
     * @param  'cancel'|'pause'  $action  what staff were doing
     */
    private function providerRefusedMessage(string $provider, string $why, string $action): string
    {
        $goCardless = $provider === 'gocardless';
        $service = $goCardless ? 'GoCardless' : 'Stripe';
        $payments = $goCardless ? 'Direct Debit' : 'card subscription';
        $done = $action === 'pause' ? 'paused' : 'cancelled';

        return match ($why) {
            MembershipRenewalChargeService::STOP_NOT_CONNECTED => "{$service} is not connected, so we could not stop the member's {$payments} and the membership has not been {$done}. "
                . "Reconnect {$service} in Settings and try again. Or cancel the {$payments} in your {$service} account and ask our support team to mark it as stopped, then {$action} the membership again.",
            MembershipRenewalChargeService::STOP_NOT_FOUND => "We could not find the member's {$payments} in the {$service} account connected now, so the membership has not been {$done}. "
                . "It may have been set up in a different {$service} account. Cancel it there and ask our support team to mark it as stopped, then {$action} the membership again.",
            default => "We could not stop the member's {$payments} with {$service}, so the membership has not been {$done}. "
                . 'Try again in a few minutes. If it keeps failing, contact our support team.',
        };
    }

    /**
     * Change membership plan
     */
    public function changePlan(
        Membership $membership,
        MembershipPlan $newPlan,
        bool $immediate = true,
        bool $fromSchedule = false,
    ): Membership {
        // Nothing to change. Going through with it restarted a contract's
        // term from today, locking the member in again, and a change booked
        // from the next period did the same on its date.
        if ((int) $newPlan->id === (int) $membership->membership_plan_id) {
            throw new MembershipException('This member is already on this plan.', 400);
        }

        if (!$newPlan->canBeGivenToMembers()) {
            throw MembershipException::planNotAvailable();
        }

        if (!$newPlan->canBeSoldBy($newPlan->gym)) {
            throw MembershipException::planNeedsCardOrDirectDebit();
        }

        // Moving someone onto a plan that is not for them is the same mistake
        // as starting them on one, so it is refused the same way.
        $membership->loadMissing('user');
        if (!$newPlan->matchesGender($membership->user?->gender)) {
            throw MembershipException::planNotForMemberGender(strtolower($newPlan->audienceLabel()));
        }

        // Cancelled at the end of the period: the member is leaving and the
        // membership ends on its date. A plan that renews by itself turned
        // renewal back on while the cancellation stayed, and the nightly run
        // never charges a membership with a cancellation date, so it was
        // never paid for and never ended. A change from the next period has
        // no next period to wait for. A membership stamped with only a
        // cancellation date (a GDPR erasure) is not charged either, so it is
        // refused the same way.
        $cancellationScheduled = $membership->hasScheduledCancellation() || $membership->hasCancellationDateOnly();
        if ($cancellationScheduled) {
            $cancelled = $membership->end_date
                ? 'This membership has been cancelled and ends on ' . $membership->end_date->format('j M Y')
                : 'This membership has been cancelled';

            if (!$immediate) {
                throw new MembershipException($cancelled . ', so there is no next period to change the plan for.', 400);
            }

            if ($newPlan->forcesAutomaticRenewal()) {
                // Point staff only at a step they can take: a plan always
                // paid at the gym locks the auto-renew switch.
                throw new MembershipException($cancelled . (app(MembershipRenewalPreferenceService::class)->staffCanWithdrawCancellation($membership)
                    ? '. To keep the member on a plan that renews automatically, turn auto-renew back on first, then change the plan.'
                    : '. To move the member onto a plan that renews automatically, sell them a new membership once this one ends.'), 400);
            }
        }

        if ($immediate) {
            $this->stopProviderSubscriptionForPlanChange($membership, $newPlan);
        }

        $queued = DB::transaction(function () use ($membership, $newPlan, $immediate, $fromSchedule, $cancellationScheduled) {
            $oldPlan = $membership->membershipPlan;

            if ($immediate) {
                // Disable monetary proration/charges when switching plans.
                // Instead, if switching to a cheaper plan, convert the remaining value into extra days.
                // A scheduled change starts with the next period, so there is
                // nothing left to convert even when it is made a few days early.

                $extraDays = 0;
                if (
                    !$fromSchedule &&
                    $membership->next_billing_date &&
                    $oldPlan &&
                    $oldPlan->price > 0 &&
                    $newPlan->price > 0 &&
                    $newPlan->price < $oldPlan->price &&
                    // A change made now charges nothing but puts the new
                    // plan's price on the membership. Until the member pays
                    // again that price is not what they paid: moved up and
                    // back down, they got days for money never taken, as
                    // often as staff repeated it.
                    $this->hasPaidSincePlanChange($membership)
                ) {
                    $nextBilling = $membership->next_billing_date;
                    $lastBilling = $membership->last_payment_date ?? $membership->start_date;

                    // The price paid covers at least one period of the old
                    // plan. A payment taken late (a missed one recorded at
                    // the desk) made the period look a few days long, and
                    // nearly the whole price came back as days.
                    $periodStart = $this->calculatePreviousBillingDate($oldPlan, $nextBilling);
                    $totalDays = max(1, $lastBilling->diffInDays($nextBilling), $periodStart->diffInDays($nextBilling));
                    $daysRemaining = max(0, now()->diffInDays($nextBilling));

                    // Remaining value on the current membership for the rest of the period
                    $credit = ($membership->price_paid / $totalDays) * $daysRemaining;

                    // Convert that value into time on the cheaper plan, at
                    // the new plan's own daily rate. Dividing its price by the
                    // old plan's period treated £30 a month as £30 a year, so
                    // moving a yearly member to a monthly plan gave them
                    // years for nothing.
                    [$newPeriodStart, $newPeriodEnd] = $newPlan->billingPeriodWindow(today());
                    $newPeriodDays = max(1, (int) round($newPeriodStart->diffInDays($newPeriodEnd->copy()->startOfDay()->addDay())));
                    $newDailyRate = $newPlan->price / $newPeriodDays;
                    if ($newDailyRate > 0) {
                        $newDaysRemaining = (int) floor($credit / $newDailyRate);
                        $extraDays = max(0, (int) floor($newDaysRemaining - $daysRemaining));
                    }
                }

                $update = [
                    'membership_plan_id' => $newPlan->id,
                    'price_paid' => $newPlan->price,
                    'plan_changed_at' => now(),
                    'previous_plan_id' => $oldPlan->id,
                    // A change made now replaces one that was waiting.
                    'pending_plan_id' => null,
                    'plan_change_effective_date' => null,
                    // A new contract's term starts today; leaving a contract
                    // drops the old term. The new plan's collection rule wins.
                    'contract_ends_at' => $newPlan->isContract()
                        ? $newPlan->contractMinimumEndDate(now())?->toDateString()
                        : null,
                ];

                if ($newPlan->forcesAutomaticRenewal()) {
                    $update['auto_renew'] = true;
                } elseif ($newPlan->forcesPayAtGym()) {
                    $update['auto_renew'] = false;
                }

                if ($extraDays > 0) {
                    $update['next_billing_date'] = $membership->next_billing_date->copy()->addDays($extraDays);
                    if ($membership->end_date) {
                        $update['end_date'] = $membership->end_date->copy()->addDays($extraDays);
                    }
                }

                $wasAutomatic = (bool) $membership->auto_renew;
                $nowAutomatic = (bool) ($update['auto_renew'] ?? $wasAutomatic);
                $nextBilling = $update['next_billing_date'] ?? $membership->next_billing_date;
                $endDate = array_key_exists('end_date', $update) ? $update['end_date'] : $membership->end_date;

                if ($wasAutomatic && !$nowAutomatic) {
                    // Onto a plan always paid at the gym. A rolling member who
                    // renewed by themselves has no end date, and nothing
                    // bills a membership that does not renew by itself, so
                    // they got in for ever without paying. What they have
                    // paid for runs to the same date; from then on they pay
                    // at the kiosk or reception, as when they switch to
                    // paying at the gym themselves.
                    $paidUntil = $nextBilling?->copy()->startOfDay();
                    if ($paidUntil === null && $endDate === null) {
                        $anchor = ($membership->last_billing_date ?? $membership->start_date ?? today())->copy();
                        $paidUntil = ($oldPlan ?? $newPlan)->billingPeriodWindow($anchor)[1]->copy()->startOfDay()->addDay();
                    }

                    if ($paidUntil !== null) {
                        $update['end_date'] = $paidUntil->copy()->subDay()->toDateString();
                    }
                    $update['next_billing_date'] = null;
                } elseif (!$wasAutomatic && $nowAutomatic && !$cancellationScheduled) {
                    // Onto a contract or an "always automatic" plan. A member
                    // who paid at the gym is paid up to their end date; their
                    // next_billing_date is the one written when they joined,
                    // because renewing at the till only moves the end date.
                    // Charging from it billed again for months already paid
                    // in cash, and the old end date later turned them away
                    // although they now pay automatically. Charging starts
                    // the day after the paid period, and never before today:
                    // days when a lapsed member had no cover are not billed.
                    $nextDue = $endDate?->copy()->startOfDay()->addDay()
                        ?? $nextBilling?->copy()->startOfDay()
                        ?? today();
                    if ($nextDue->lt(today())) {
                        $nextDue = today();
                    }

                    $update['next_billing_date'] = $nextDue->toDateString();
                    $update['end_date'] = null;
                }

                $membership->update($update);

                $billingState = app(MembershipBillingStateService::class);
                if ($wasAutomatic && !$nowAutomatic) {
                    $billingState->clearPaymentMethodRequired($membership);
                } elseif (!$wasAutomatic && $nowAutomatic && (float) $newPlan->price > 0
                    && !$billingState->hasPaymentMethodOnFile($membership)) {
                    // Set to renew by itself with nothing to take it from yet:
                    // the portal says so before the due date turns it unpaid.
                    $billingState->markPaymentMethodRequired($membership);
                }
            } else {
                // Schedule change for next billing cycle. The nightly billing
                // run applies it on this date (applyDuePendingPlanChanges).
                // A membership paid at the gym is due the day after its end
                // date; its next_billing_date is the stale one from creation.
                $effective = $membership->auto_renew && $membership->next_billing_date
                    ? $membership->next_billing_date->copy()
                    : ($membership->end_date?->copy()->addDay() ?? $membership->next_billing_date?->copy());

                // With no period to wait for, or a due date already passed (a
                // member behind on payments), the change is made tonight. It
                // is dated today, not the old due date, so the nightly run
                // does not drop it as one left over from old code.
                if ($effective === null || $effective->copy()->startOfDay()->lt(today())) {
                    $effective = today();
                }

                $membership->update([
                    'pending_plan_id' => $newPlan->id,
                    'plan_change_effective_date' => $effective->toDateString(),
                ]);
            }

            Log::info('Membership plan changed', [
                'membership_id' => $membership->id,
                'old_plan_id' => $oldPlan->id,
                'new_plan_id' => $newPlan->id,
                'immediate' => $immediate,
            ]);

            return $membership->fresh();
        });

        $this->queueMembershipForCloud($queued);

        return $queued;
    }

    /**
     * Make the plan changes staff scheduled "from the next billing period"
     * whose date has come. Run by the nightly billing job before anything
     * is charged, so the new plan's price is the one taken.
     *
     * A member whose GoCardless or Stripe subscription still collects is
     * moved PROVIDER_PLAN_CHANGE_LEAD_DAYS early. By the due date GoCardless
     * has already sent the old plan's collection to the bank, and stopping
     * the subscription then does not stop it, so the member paid the old
     * price for the new period (or both prices).
     *
     * @return int how many were applied
     */
    public function applyDuePendingPlanChanges(int $gymId): int
    {
        $applied = 0;

        // Only the gym scope is lifted: a deleted membership keeps its
        // booked change, and making it stopped the member's subscription,
        // which may be paying for a membership they kept.
        Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gymId)
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereNotNull('pending_plan_id')
            ->where(function ($query): void {
                $query->whereNull('plan_change_effective_date')
                    ->orWhereDate('plan_change_effective_date', '<=', today()->addDays(self::PROVIDER_PLAN_CHANGE_LEAD_DAYS));
            })
            // By id, not by page number: every change made drops its row out
            // of this query, and paging by offset then skipped rows.
            ->lazyById(200)
            ->each(function (Membership $membership) use (&$applied): void {
                if (!$this->pendingPlanChangeIsDue($membership)) {
                    return;
                }

                if ($this->applyPendingPlanChange($membership)) {
                    $applied++;
                }
            });

        return $applied;
    }

    private function pendingPlanChangeIsDue(Membership $membership): bool
    {
        $effective = $membership->plan_change_effective_date?->copy()->startOfDay();
        if ($effective === null || $effective->lte(today())) {
            return true;
        }

        return app(MembershipRenewalPreferenceService::class)->providersStillCollecting($membership) !== [];
    }

    /**
     * Move one membership onto the plan staff scheduled for it.
     *
     * A plan that can no longer be sold to this member (withdrawn, not for
     * this payment setup, or for the other gender) drops the change, and so
     * does one to the plan the member is already on, or one with no date or
     * a date more than STALE_PLAN_CHANGE_DAYS ago that was never tried.
     * Anything else, such as GoCardless or Stripe being unreachable, leaves
     * it waiting for the next run: dropping it then lost the change for good
     * and the member stayed on the old price.
     *
     * Staff have no list of booked changes, so each one dropped for another
     * plan, and the first failure of each booking, goes in the membership's
     * history. Otherwise staff went on believing the change was booked.
     */
    public function applyPendingPlanChange(Membership $membership): bool
    {
        // Cancelled at the end of the period after the change was booked: the
        // period it was booked for never comes. Applying it on the
        // cancellation date turned a plan that renews by itself back on and
        // took the end date away, so the membership never ended. One stamped
        // with only a cancellation date (a GDPR erasure) is not moved on either.
        if ($membership->hasScheduledCancellation() || $membership->hasCancellationDateOnly()) {
            Log::info('Scheduled plan change dropped: the membership is cancelled at the end of its period', [
                'membership_id' => $membership->id,
                'pending_plan_id' => $membership->pending_plan_id,
            ]);
            $membership->forceFill(['pending_plan_id' => null, 'plan_change_effective_date' => null])->save();

            return false;
        }

        // Already on that plan: booked for the plan they were on, or staff
        // moved them onto it straight away before 26 Sep 2026, when that
        // left the booking behind. Making it restarted a contract's term
        // from today and changed nothing else.
        if ((int) $membership->pending_plan_id === (int) $membership->membership_plan_id) {
            Log::info('Scheduled plan change dropped: the member is already on that plan', [
                'membership_id' => $membership->id,
                'pending_plan_id' => $membership->pending_plan_id,
            ]);
            $membership->forceFill(['pending_plan_id' => null, 'plan_change_effective_date' => null])->save();

            return false;
        }

        // No date, or one long gone: saved by code that never made these
        // changes, so the member has been on their current plan, and paid its
        // price, ever since. Making it now could undo a plan change staff
        // made later, restart or wipe a contract's term, and stop the
        // member's Direct Debit or card subscription. One this run has tried
        // before is still wanted: it failed because GoCardless or Stripe got
        // in the way, and it is made once that is fixed.
        $effective = $membership->plan_change_effective_date?->copy()->startOfDay();
        if ($effective === null
            || ($effective->lt(today()->subDays(self::STALE_PLAN_CHANGE_DAYS)) && !$this->planChangeFailureRecorded($membership))) {
            Log::warning('Scheduled plan change dropped: its date passed long ago and it was never made', [
                'membership_id' => $membership->id,
                'pending_plan_id' => $membership->pending_plan_id,
                'plan_change_effective_date' => $effective?->toDateString(),
            ]);
            $this->recordScheduledPlanChange(
                $membership,
                'A change to ' . $this->bookedPlanLabel($membership) . ' booked for ' . $this->bookedDateLabel($membership) . ' was never made, so it was dropped. '
                    . 'The member stays on their current plan. If they should still move, change their plan again.',
            );
            $membership->forceFill(['pending_plan_id' => null, 'plan_change_effective_date' => null])->save();

            return false;
        }

        $newPlan = MembershipPlan::query()->find((int) $membership->pending_plan_id);

        if (!$newPlan instanceof MembershipPlan || (int) $newPlan->gym_id !== (int) $membership->gym_id) {
            $this->recordScheduledPlanChange(
                $membership,
                'A change to ' . $this->bookedPlanLabel($membership) . ' booked for ' . $this->bookedDateLabel($membership) . ' was dropped because that plan no longer exists. '
                    . 'The member stays on their current plan.',
            );
            $membership->forceFill(['pending_plan_id' => null, 'plan_change_effective_date' => null])->save();

            return false;
        }

        $membership->loadMissing('user');
        if (!$newPlan->canBeGivenToMembers()
            || !$newPlan->canBeSoldBy($newPlan->gym)
            || !$newPlan->matchesGender($membership->user?->gender)) {
            Log::warning('Scheduled plan change dropped: the plan cannot be given to this member', [
                'membership_id' => $membership->id,
                'pending_plan_id' => $newPlan->id,
            ]);
            $this->recordScheduledPlanChange(
                $membership,
                'A change to ' . $this->bookedPlanLabel($membership) . ' booked for ' . $this->bookedDateLabel($membership) . ' was dropped because that plan can no longer be given to this member. '
                    . 'The member stays on their current plan.',
            );
            $membership->forceFill(['pending_plan_id' => null, 'plan_change_effective_date' => null])->save();

            return false;
        }

        // Read before the change is made, which clears the booking.
        $failedBefore = $this->planChangeFailureRecorded($membership);
        $booked = $this->bookedPlanChange($membership);
        $bookedLabel = 'The change to ' . $this->bookedPlanLabel($membership) . ' booked for ' . $this->bookedDateLabel($membership);

        try {
            $this->changePlan($membership, $newPlan, true, fromSchedule: true);

            // The history says the change could not be made. Say when it was,
            // or it reads as still stuck.
            if ($failedBefore) {
                $this->recordScheduledPlanChange(
                    $membership,
                    $bookedLabel . ' was made on ' . today()->format('j M Y') . '.',
                    booked: $booked,
                    newValues: ['membership_plan_id' => (int) $newPlan->id, 'plan_change_made' => true],
                );
            }

            return true;
        } catch (\Throwable $e) {
            Log::warning('Scheduled plan change could not be applied; will try again', [
                'membership_id' => $membership->id,
                'pending_plan_id' => $newPlan->id,
                'error' => $e->getMessage(),
            ]);

            // Once per booking, not every night. The entry also marks the
            // booking as tried, so it is not dropped as out of date later.
            if (!$failedBefore) {
                $this->recordScheduledPlanChange(
                    $membership,
                    'A change to ' . $this->bookedPlanLabel($membership) . ' booked for ' . $this->bookedDateLabel($membership) . ' could not be made'
                        . match (true) {
                            $e instanceof ProviderSubscriptionException && $e->reason === ProviderSubscriptionException::REASON_NO_CARD
                                => " because there is no card on the member's Stripe subscription to take the new price from. Ask the member to add a card in the member portal. ",
                            $e instanceof ProviderSubscriptionException
                                => " because we could not stop the member's Direct Debit or card subscription. Check that GoCardless or Stripe is connected in Settings, or contact our support team. ",
                            default => '. ',
                        }
                        . 'The member stays on their current plan until it is made. We try again every night.',
                    failed: true,
                );
            }
        }

        return false;
    }

    /**
     * @return array{pending_plan_id: int, plan_change_effective_date: string|null}
     */
    private function bookedPlanChange(Membership $membership): array
    {
        return [
            'pending_plan_id' => (int) $membership->pending_plan_id,
            'plan_change_effective_date' => $membership->plan_change_effective_date?->toDateString(),
        ];
    }

    /**
     * Whether the nightly run has already tried this booking (same plan, same
     * date) and recorded that it failed.
     */
    private function planChangeFailureRecorded(Membership $membership): bool
    {
        try {
            return AuditLog::query()
                ->withoutGlobalScopes()
                ->where('auditable_type', Membership::class)
                ->where('auditable_id', $membership->id)
                ->where('event', AuditLog::EVENT_MEMBERSHIP_CHANGE)
                ->where('new_values->plan_change_failed', true)
                ->where('new_values->pending_plan_id', (int) $membership->pending_plan_id)
                ->where('new_values->plan_change_effective_date', $membership->plan_change_effective_date?->toDateString())
                ->exists();
        } catch (\Throwable $e) {
            Log::warning('Could not read the history of a scheduled plan change', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);

            return false;
        }
    }

    /**
     * An entry in the membership's history about its booked plan change,
     * which staff see on the membership page. Written before the booking is
     * cleared, so it keeps what was booked, unless $booked is given.
     *
     * @param  array{pending_plan_id: int, plan_change_effective_date: string|null}|null  $booked
     * @param  array<string, mixed>|null  $newValues
     */
    private function recordScheduledPlanChange(Membership $membership, string $notes, bool $failed = false, ?array $booked = null, ?array $newValues = null): void
    {
        try {
            $booked ??= $this->bookedPlanChange($membership);

            AuditLog::query()->create([
                'gym_id' => $membership->gym_id,
                'user_id' => null,
                'auditable_type' => Membership::class,
                'auditable_id' => $membership->id,
                'event' => AuditLog::EVENT_MEMBERSHIP_CHANGE,
                'old_values' => $booked,
                'new_values' => $newValues ?? ($failed
                    ? $booked + ['plan_change_failed' => true]
                    : ['pending_plan_id' => null, 'plan_change_effective_date' => null]),
                'user_agent' => 'System: nightly billing run',
                'notes' => $notes,
            ]);
        } catch (\Throwable $e) {
            Log::warning('Could not record a scheduled plan change in the membership history', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    private function bookedPlanLabel(Membership $membership): string
    {
        try {
            $name = MembershipPlan::query()
                ->withoutGlobalScopes()
                ->whereKey((int) $membership->pending_plan_id)
                ->where('gym_id', $membership->gym_id)
                ->value('name');
        } catch (\Throwable) {
            $name = null;
        }

        return filled($name) ? 'the ' . $name . ' plan' : 'another plan';
    }

    private function bookedDateLabel(Membership $membership): string
    {
        return $membership->plan_change_effective_date?->format('j M Y') ?? 'the next billing period';
    }

    /**
     * A GoCardless or Stripe subscription was set up for the old plan's
     * amount and schedule, and changing our own records never touched it:
     * the member kept paying the old price. When the price, cycle or the way
     * the plan is collected changes, stop the subscription. The mandate or
     * saved card stays, so the nightly run charges the new plan's price on
     * the due date. If the subscription cannot be stopped, the plan is not
     * changed, so staff are not told it worked while the old price runs on.
     */
    private function stopProviderSubscriptionForPlanChange(Membership $membership, MembershipPlan $newPlan): void
    {
        $membership->loadMissing('membershipPlan', 'gym');
        $oldPlan = $membership->membershipPlan;

        $sameCollection = $oldPlan instanceof MembershipPlan
            && round((float) $oldPlan->price, 2) === round((float) $newPlan->price, 2)
            && MembershipPlan::normalizeBillingPeriod((string) $oldPlan->billing_period) === MembershipPlan::normalizeBillingPeriod((string) $newPlan->billing_period)
            && max(1, (int) $oldPlan->billing_interval) === max(1, (int) $newPlan->billing_interval)
            && !$newPlan->forcesPayAtGym()
            && strtoupper((string) $oldPlan->currency) === strtoupper((string) $newPlan->currency);

        if ($sameCollection) {
            return;
        }

        $preferences = app(MembershipRenewalPreferenceService::class);
        $live = $preferences->providersStillCollecting($membership);
        if ($live === []) {
            return;
        }

        if (in_array('stripe', $live, true)) {
            $this->keepCardFromStripeSubscription($membership);
        }

        $subscriptionIdOnMembership = $membership->gocardless_subscription_id;

        try {
            app(MembershipRenewalChargeService::class)->cancelProviderSubscriptions($membership);
        } catch (\Throwable $e) {
            Log::warning('Could not stop the provider subscription for a plan change', [
                'membership_id' => $membership->id,
                'error' => $e->getMessage(),
            ]);
        }

        if ($preferences->providersStillCollecting($membership) !== []) {
            if ($subscriptionIdOnMembership && !$membership->gocardless_subscription_id) {
                $membership->forceFill(['gocardless_subscription_id' => $subscriptionIdOnMembership])->save();
            }

            throw new ProviderSubscriptionException(
                "We could not stop the member's current Direct Debit or card subscription, so the plan has not been changed. Try again in a few minutes.",
                422,
            );
        }
    }

    /**
     * Members who joined through the website checkout pay by a Stripe
     * subscription, and we never kept their card. Once that subscription is
     * stopped for a plan change, the nightly run found nothing to charge:
     * the member was marked unpaid, turned away at the door and emailed to
     * add a card. Keep the subscription's card first, so the new price is
     * taken from it. With no card to keep, the plan is not changed. A pause
     * stops the subscription as well ($forPause) and keeps its card the same
     * way, so the member is charged again once they are back.
     *
     * @throws ProviderSubscriptionException
     */
    private function keepCardFromStripeSubscription(Membership $membership, bool $forPause = false): void
    {
        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
        $subscriptionId = trim((string) $profile?->provider_subscription_id);
        if (!$profile || $subscriptionId === '') {
            return;
        }

        // A card we already keep is used as it is. One kept with no card
        // number is looked at again, and swapped for the subscription's card
        // when it has one: before only cards were kept, a Bacs or SEPA debit
        // or a Link wallet was saved here with no card details, and the
        // nightly card charge cannot take the new price from it. With no
        // card found, what was kept stays, as it did before.
        $alreadyKept = trim((string) data_get($profile->metadata, 'payment_method_id', '')) !== '';
        if ($alreadyKept && trim((string) data_get($profile->metadata, 'card_last4', '')) !== '') {
            return;
        }

        $membership->loadMissing('gym', 'user');
        $stripe = app(StripeMemberBillingService::class);

        try {
            $subscription = $stripe->retrieveForDisplay(
                $membership->gym,
                'subscriptions',
                $subscriptionId,
                ['default_payment_method', 'default_source', 'customer.invoice_settings.default_payment_method', 'customer.default_source'],
            );
        } catch (\Throwable $e) {
            Log::warning('Could not read the Stripe subscription to keep its card', [
                'membership_id' => $membership->id,
                'for' => $forPause ? 'pause' : 'plan change',
                'error' => $e->getMessage(),
            ]);

            if ($alreadyKept) {
                return;
            }

            // Trying again only helps when Stripe was briefly out of reach.
            if ($forPause) {
                throw new ProviderSubscriptionException(
                    $this->providerRefusedMessage('stripe', app(MembershipRenewalChargeService::class)->stripeFailureReason($membership->gym, $e), 'pause'),
                    422,
                );
            }

            throw new ProviderSubscriptionException(
                "We could not reach Stripe to move the member's card payments to the new plan, so the plan has not been changed. Try again in a few minutes.",
                422,
            );
        }

        $card = $this->cardFromStripeSubscription($subscription);
        $cardId = $card['id'] ?? '';

        $customer = data_get($subscription, 'customer');
        $customerId = trim((string) $profile->provider_customer_id);
        if ($customerId === '') {
            $customerId = is_object($customer) ? trim((string) data_get($customer, 'id', '')) : trim((string) $customer);
        }

        if ($cardId === '' || $customerId === '' || !$membership->user instanceof User) {
            if ($alreadyKept) {
                return;
            }

            throw ProviderSubscriptionException::noCardToKeep(
                $forPause
                    ? "We could not find a card on this member's Stripe subscription to charge after the pause, so the membership has not been paused. Ask them to add a card in the member portal, then pause it."
                    : "We could not find a card on this member's Stripe subscription to take the new price from, so the plan has not been changed. Ask them to add a card in the member portal, then change the plan.",
            );
        }

        $stripe->rememberCard(
            $membership->gym,
            $membership->user,
            $customerId,
            $cardId,
            $card['brand'] ?? null,
            $card['last4'] ?? null,
        );
    }

    /**
     * The card a Stripe subscription takes its payments from, looked for in
     * the order Stripe uses. Only a card is kept. A Bacs or SEPA debit, or
     * a Link wallet, cannot be charged as a card by the nightly run, so the
     * member would be marked unpaid on the due date. An older subscription
     * may name its card as a default source instead of a payment method.
     *
     * @return array{id: string, brand: string, last4: string}|null
     */
    private function cardFromStripeSubscription(object $subscription): ?array
    {
        $candidates = [
            data_get($subscription, 'default_payment_method'),
            data_get($subscription, 'default_source'),
            data_get($subscription, 'customer.invoice_settings.default_payment_method'),
            data_get($subscription, 'customer.default_source'),
        ];

        foreach ($candidates as $candidate) {
            // An id Stripe did not expand says nothing about what it is.
            if (!is_object($candidate)) {
                continue;
            }

            $id = trim((string) data_get($candidate, 'id', ''));
            $type = (string) data_get($candidate, 'type', '');
            $object = (string) data_get($candidate, 'object', '');

            // A payment method or a source of type card keeps the details
            // under 'card'; an old card object is the card itself.
            if ($id !== '' && $type === 'card') {
                $details = data_get($candidate, 'card');
            } elseif ($id !== '' && $type === '' && $object === 'card') {
                $details = $candidate;
            } else {
                continue;
            }

            return [
                'id' => $id,
                'brand' => (string) data_get($details, 'brand', ''),
                'last4' => (string) data_get($details, 'last4', ''),
            ];
        }

        return null;
    }

    /**
     * Process recurring billing for due memberships
     */
    public function processBillingRun(int $gymId): array
    {
        $dueDate = now()->toDateString();
        
        $memberships = Membership::forGym($gymId)
            ->active()
            ->where('auto_renew', true)
            ->where('next_billing_date', '<=', $dueDate)
            ->where('payment_method', 'direct_debit')
            ->get();

        $results = [
            'processed' => 0,
            'succeeded' => 0,
            'failed' => 0,
            'errors' => [],
        ];

        foreach ($memberships as $membership) {
            $results['processed']++;

            try {
                $this->processRecurringPayment($membership);
                $results['succeeded']++;
            } catch (\Exception $e) {
                $results['failed']++;
                $results['errors'][] = [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ];

                Log::error('Recurring payment failed', [
                    'membership_id' => $membership->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $results;
    }

    /**
     * Check for expiring memberships and send notifications
     */
    public function checkExpiringMemberships(int $gymId, int $daysAhead = 7): array
    {
        $expiringDate = now()->addDays($daysAhead)->toDateString();

        $memberships = Membership::forGym($gymId)
            ->active()
            ->where('auto_renew', false)
            ->whereDate('end_date', $expiringDate)
            ->whereNull('expiry_notified_at')
            ->get();

        foreach ($memberships as $membership) {
            try {
                event(new MembershipExpiring($membership));
            } catch (\Exception $eventException) {
                Log::warning('MembershipExpiring event dispatch failed', [
                    'membership_id' => $membership->id,
                    'error' => $eventException->getMessage(),
                ]);
            }
            
            $membership->update(['expiry_notified_at' => now()]);
        }

        return [
            'notified_count' => $memberships->count(),
            'memberships' => $memberships->pluck('id'),
        ];
    }

    /**
     * Get membership statistics for a gym
     */
    public function getStatistics(int $gymId): array
    {
        $active = Membership::forGym($gymId)->active()->count();
        $paused = Membership::forGym($gymId)->paused()->count();
        $cancelled = Membership::forGym($gymId)
            ->where('status', 'cancelled')
            ->whereMonth('cancelled_at', now()->month)
            ->count();

        $newThisMonth = Membership::forGym($gymId)
            ->whereMonth('created_at', now()->month)
            ->count();

        $monthlyRevenue = Membership::forGym($gymId)
            ->active()
            ->sum('price_paid');

        $topPlans = Membership::forGym($gymId)
            ->active()
            ->selectRaw('membership_plan_id, COUNT(*) as count')
            ->groupBy('membership_plan_id')
            ->with('membershipPlan:id,name')
            ->orderByDesc('count')
            ->limit(5)
            ->get();

        return [
            'active_memberships' => $active,
            'paused_memberships' => $paused,
            'cancelled_this_month' => $cancelled,
            'new_this_month' => $newThisMonth,
            'monthly_recurring_revenue' => $monthlyRevenue,
            'churn_rate' => $active > 0 ? ($cancelled / $active) * 100 : 0,
            'top_plans' => $topPlans,
        ];
    }

    /**
     * The dates for a membership paid for the first time some while after it
     * was signed up for: pay at reception, or pushed to the member's account.
     *
     * The period starts on the day it is paid, or on the start date it was
     * sold with if that is later, and is one period of the plan now on the
     * membership, which is the plan that was paid for. Copying the length
     * of the sign-up dates gave a day pass paid in place of an annual plan a
     * whole year, and a weekly plan paid at the annual price a week.
     *
     * A contract keeps the minimum term it was signed up with, moved along
     * with the start. Switching to another plan while paying takes that
     * plan's term instead.
     *
     * @param  int|null  $signedUpPlanId  the plan the membership was on before this payment, when the payment may have changed it
     * @return array<string, mixed>
     */
    public function firstPaidPeriodDates(Membership $membership, ?int $signedUpPlanId = null): array
    {
        $today = now()->startOfDay();
        $signedUpStart = $membership->start_date?->copy()->startOfDay();
        $start = $signedUpStart !== null && $signedUpStart->greaterThan($today)
            ? $signedUpStart
            : $today;
        $shiftDays = $signedUpStart !== null ? max(0, (int) $signedUpStart->diffInDays($start, false)) : 0;

        $plan = $membership->membershipPlan ?? $membership->membershipPlan()->withTrashed()->first();
        $planChanged = $signedUpPlanId !== null && $signedUpPlanId !== (int) $membership->membership_plan_id;

        $dates = ['start_date' => $start->copy()];

        if (! $plan instanceof MembershipPlan) {
            // Nothing to measure a period by: keep the lengths it was sold with.
            $dates['end_date'] = $membership->end_date?->copy()->startOfDay()->addDays($shiftDays);
            $dates['next_billing_date'] = $membership->next_billing_date?->copy()->startOfDay()->addDays($shiftDays);
            $dates['contract_ends_at'] = $membership->contract_ends_at?->copy()->startOfDay()->addDays($shiftDays)->toDateString();

            return $dates;
        }

        $dates['end_date'] = $this->calculateEndDate($plan, $start->copy(), inferFromBillingPeriod: ! (bool) $membership->auto_renew);
        $dates['next_billing_date'] = $this->calculateNextBillingDate($plan, $start->copy());

        if ($planChanged) {
            $dates['contract_ends_at'] = $plan->contractMinimumEndDate($start)?->toDateString();
        } elseif ($membership->contract_ends_at !== null) {
            $dates['contract_ends_at'] = $membership->contract_ends_at->copy()->startOfDay()->addDays($shiftDays)->toDateString();
        }

        return $dates;
    }

    // Helper methods

    protected function calculateEndDate(
        MembershipPlan $plan,
        Carbon $startDate,
        bool $inferFromBillingPeriod = false
    ): ?Carbon
    {
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        if (
            $inferFromBillingPeriod
            && $period === 'bi_annual'
            && $plan->duration_days === null
        ) {
            $interval = max(1, (int) ($plan->billing_interval ?? 1));

            return $startDate->copy()->addMonthsNoOverflow(6 * $interval);
        }

        $durationDays = $this->durationDaysForPlan($plan, $inferFromBillingPeriod);
        if ($durationDays === null) {
            return null;
        }

        return $startDate->copy()->addDays($durationDays);
    }

    /**
     * When the first automatic payment of a membership staff add by hand is
     * taken, and the billing day that goes with it: [next due date, day].
     *
     * Staff can put it on a later day than the start (the member form's
     * "Billing Start"), to bill on the 1st or to give free weeks. Only the
     * day number used to be kept, so the member was still charged one
     * period after the start.
     *
     * The first payment is never due today or earlier. Anything already due
     * is charged by the next billing run: a member with no card was made
     * overdue and turned away on the day they joined, and a card saved at the
     * desk was charged for a period the desk had just taken cash for. So
     * Billing Start counts only when it is after the start and after today.
     * Otherwise the first payment is one period after the start, as it
     * always was, moved on whole periods past today for a start put far
     * back. Those periods were covered when the member joined, the same as
     * the first one.
     *
     * @return array{0: Carbon, 1: int}
     */
    private function firstAutomaticPaymentDate(
        MembershipPlan $plan,
        Carbon $startDate,
        Carbon $billingStart,
        Carbon $onePeriodOn,
        int $billingDay,
    ): array {
        $today = today();
        $billingStart = $billingStart->copy()->startOfDay();

        if ($billingStart->gt($startDate->copy()->startOfDay()->max($today))) {
            return [$billingStart, (int) $billingStart->day];
        }

        $due = $onePeriodOn->copy();
        // A daily plan started years back needs thousands of steps; past that
        // the next day is used, which is still never today or earlier.
        for ($periods = 2; $due->copy()->startOfDay()->lte($today); $periods++) {
            if ($periods > 5000) {
                return [$today->copy()->addDay(), $billingDay];
            }

            $due = $this->calculateNextBillingDate($plan, $startDate, $periods);
        }

        return [$due, $billingDay];
    }

    protected function calculateNextBillingDate(MembershipPlan $plan, Carbon $startDate, int $periods = 1): Carbon
    {
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $interval = (int) ($plan->billing_interval ?? 1);
        $interval = max(1, $interval) * max(1, $periods);

        return match($period) {
            'daily' => $startDate->copy()->addDays($interval),
            'weekly' => $startDate->copy()->addWeeks($interval),
            // IMPORTANT: avoid month overflow so Jan 31 + 1 month becomes Feb 28/29,
            // not March.
            'monthly' => $startDate->copy()->addMonthsNoOverflow($interval),
            'quarterly' => $startDate->copy()->addMonthsNoOverflow(3 * $interval),
            'bi_annual' => $startDate->copy()->addMonthsNoOverflow(6 * $interval),
            'yearly' => $startDate->copy()->addYearsNoOverflow($interval),
            'per_session' => $startDate->copy()->addDays($interval),
            default => $startDate->copy()->addMonthsNoOverflow($interval),
        };
    }

    /**
     * The day the period ending on $dueDate began: calculateNextBillingDate()
     * backwards.
     */
    protected function calculatePreviousBillingDate(MembershipPlan $plan, Carbon $dueDate): Carbon
    {
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $interval = max(1, (int) ($plan->billing_interval ?? 1));

        return match($period) {
            'daily', 'per_session' => $dueDate->copy()->subDays($interval),
            'weekly' => $dueDate->copy()->subWeeks($interval),
            'quarterly' => $dueDate->copy()->subMonthsNoOverflow(3 * $interval),
            'bi_annual' => $dueDate->copy()->subMonthsNoOverflow(6 * $interval),
            'yearly' => $dueDate->copy()->subYearsNoOverflow($interval),
            default => $dueDate->copy()->subMonthsNoOverflow($interval),
        };
    }

    /**
     * Whether the member has paid since their plan was last changed. A
     * payment on its way to the bank counts; one that failed does not.
     */
    protected function hasPaidSincePlanChange(Membership $membership): bool
    {
        $changedAt = $membership->plan_changed_at;

        if ($changedAt === null) {
            return true;
        }

        if ($membership->last_payment_date && $membership->last_payment_date->gte($changedAt)) {
            return true;
        }

        return $membership->payments()
            ->where('created_at', '>=', $changedAt)
            ->where('amount', '>', 0)
            ->whereIn('status', ['pending', 'processing', 'succeeded'])
            ->exists();
    }

    protected function durationDaysForPlan(MembershipPlan $plan, bool $inferFromBillingPeriod = false): ?int
    {
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $interval = max(1, (int) ($plan->billing_interval ?? 1));

        // A session pass is valid for the purchase day only.
        if ($period === 'per_session') {
            return 0;
        }

        $durationDays = $plan->duration_days;
        if ($durationDays !== null) {
            $days = (int) $durationDays;
            return $days > 0 ? $days : null;
        }

        if (!$inferFromBillingPeriod) {
            return null;
        }

        return match ($period) {
            'daily' => $interval,
            'weekly' => 7 * $interval,
            'monthly' => 30 * $interval,
            'quarterly' => 90 * $interval,
            'bi_annual' => 182 * $interval,
            'yearly' => 365 * $interval,
            'one_time', 'one-time' => 1,
            default => null,
        };
    }

    protected function isRecurringPaymentMethod(?string $paymentMethod): bool
    {
        return strtolower(trim((string) $paymentMethod)) === 'direct_debit';
    }

    protected function processInitialPayment(Membership $membership, MembershipPlan $plan, array $options): void
    {
        $amount = (float) $plan->price;

        $this->paymentService->processPayment(
            $membership->gym_id,
            $membership->user_id,
            $amount,
            $options['payment_method'] ?? 'direct_debit',
            ['membership_id' => $membership->id, 'type' => 'initial']
        );
    }

    protected function setupDirectDebitMandate(Membership $membership, User $user, array $options): void
    {
        if (!empty($membership->gocardless_mandate_id)) {
            return;
        }

        // Skip if GoCardless is not configured for this gym
        $gym = $membership->gym;
        if (!$this->goCardlessService || !$gym || !$this->goCardlessService->isConfiguredForGym($gym)) {
            Log::warning('GoCardless not configured, skipping mandate setup', [
                'membership_id' => $membership->id,
                'user_id' => $user->id,
            ]);
            return;
        }

        // Mandates are set up on GoCardless's hosted Billing Request pages,
        // pre-filled with the member's details. The member finishes there and
        // comes back through /billing/gocardless/return.
        try {
            $intent = app(GoCardlessBillingService::class)->startMemberSwitchToDirectDebit(
                $membership,
                isset($options['return_host']) && is_string($options['return_host']) ? $options['return_host'] : null,
                ['surface' => (string) ($options['surface'] ?? 'staff_portal')],
            );
        } catch (\Throwable $e) {
            Log::warning('GoCardless mandate setup could not start', [
                'membership_id' => $membership->id,
                'user_id' => $user->id,
                'error' => $e->getMessage(),
            ]);

            return;
        }

        $membership->update([
            'mandate_setup_url' => data_get($intent->metadata, 'authorisation_url'),
            'mandate_setup_id' => $intent->provider_billing_request_id,
        ]);
    }

    protected function processRecurringPayment(Membership $membership): void
    {
        $plan = $membership->membershipPlan;

        // Check if GoCardless is available for this gym
        if (!$this->goCardlessService || !$membership->gym || !$this->goCardlessService->useGym($membership->gym)) {
            Log::warning('GoCardless not configured, cannot process recurring payment', [
                'membership_id' => $membership->id,
            ]);
            throw new \RuntimeException('Payment provider not configured');
        }

        $this->goCardlessService->createPayment(
            $membership->user,
            $plan->price,
            "Membership payment - {$plan->name}",
            $membership->id
        );

        // Update next billing date
        $membership->update([
            'next_billing_date' => $this->calculateNextBillingDate($plan, now()),
            'last_payment_date' => now(),
        ]);
    }

    protected function cancelPendingPayments(Membership $membership): void
    {
        $pendingPayments = $membership->payments()
            ->where('status', 'pending')
            ->get();

        foreach ($pendingPayments as $payment) {
            $payment->markAsCancelled();
        }
    }

    protected function calculateProration(Membership $membership): float
    {
        $nextBilling = $membership->next_billing_date;
        $lastBilling = $membership->last_payment_date ?? $membership->start_date;
        
        $totalDays = $lastBilling->diffInDays($nextBilling);
        $daysRemaining = now()->diffInDays($nextBilling);
        
        if ($totalDays <= 0) {
            return 0;
        }

        return ($membership->price_paid / $totalDays) * $daysRemaining;
    }

    protected function chargeProrationDifference(Membership $membership, float $amount): void
    {
        $this->paymentService->processPayment(
            $membership->gym_id,
            $membership->user_id,
            $amount,
            $membership->payment_method,
            ['membership_id' => $membership->id, 'type' => 'proration']
        );
    }
}
