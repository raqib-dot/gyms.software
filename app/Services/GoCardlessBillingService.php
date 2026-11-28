<?php

namespace App\Services;

use App\Exceptions\MembershipException;
use App\Models\BillingIntent;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\User;
use App\Support\EmailConsent;
use App\Support\Payments\PaymentRetryPolicy;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use RuntimeException;

class GoCardlessBillingService
{
    /**
     * Days from today before a new mandate's first collection. A Bacs or
     * SEPA mandate set up today cannot be charged for several working days.
     */
    private const FIRST_COLLECTION_LEAD_DAYS = 10;

    /**
     * Shown to staff on the payment and sent to the member in the payment
     * failed email.
     */
    private const FIRST_PAYMENT_FAILED_REASON = 'The first Direct Debit was refused or cancelled.';

    private GoCardlessAdvancedFeaturesService $advancedFeatures;

    public function __construct(
        private readonly GoCardlessClientFactory $clientFactory,
        ?GoCardlessAdvancedFeaturesService $advancedFeatures = null,
    ) {
        $this->advancedFeatures = $advancedFeatures ?? app(GoCardlessAdvancedFeaturesService::class);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function startMemberSwitchToDirectDebit(Membership $membership, ?string $returnHost = null, array $context = []): BillingIntent
    {
        $membership->loadMissing('membershipPlan', 'user');

        $flowType = $this->membershipNeedsImmediatePayment($membership)
            ? 'renewal_payment_and_mandate'
            : 'mandate_only';

        // The member is choosing Direct Debit, so completing this starts a
        // subscription even when they used to pay at the gym.
        $context['purpose'] = 'switch_to_direct_debit';

        return $this->startMembershipIntent($membership, $flowType, $returnHost, $context);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function startMemberRenewal(Membership $membership, ?string $returnHost = null, array $context = []): BillingIntent
    {
        $membership->loadMissing('membershipPlan', 'user');

        return $this->startMembershipIntent($membership, 'renewal_payment_and_mandate', $returnHost, $context);
    }

    /**
     * @param array<string, mixed> $metadata
     */
    public function startPublicMembershipPurchase(
        Gym $gym,
        ?User $user,
        MembershipPlan $plan,
        ?string $returnHost = null,
        array $metadata = [],
    ): BillingIntent
    {
        return $this->startPlanIntent(
            $gym,
            $user,
            $plan,
            'new_member_purchase',
            $returnHost,
            array_merge([
                'surface' => 'public_website',
            ], $metadata),
        );
    }

    /**
     * @param array<string, mixed> $context
     */
    public function startMemberPortalPlanPurchase(
        Gym $gym,
        User $user,
        MembershipPlan $plan,
        ?string $returnHost = null,
        array $context = [],
    ): BillingIntent {
        $metadata = [
            'surface' => 'member_portal',
        ];

        if (isset($context['return_path']) && is_string($context['return_path']) && trim($context['return_path']) !== '') {
            $metadata['return_path'] = trim($context['return_path']);
        }

        if (($refusal = $this->portalPlanPurchaseRefusal($gym, $user)) !== null) {
            throw new MembershipException($refusal, 422);
        }

        return $this->startPlanIntent(
            $gym,
            $user,
            $plan,
            'member_portal_plan_purchase',
            $returnHost,
            $metadata,
        );
    }

    /**
     * Why this member cannot buy a plan in the portal, or null when they can.
     *
     * Buying a plan here makes a second membership next to the one the
     * member has. Their existing subscription kept collecting the old plan's
     * price against the new membership and the new plan was never billed. A
     * member whose membership already renews by itself (card or Direct
     * Debit) changes plan at reception instead, where Change Plan stops the
     * old collection. The website sends existing members here, so this is
     * also what a member renewing from the website is told.
     */
    public function portalPlanPurchaseRefusal(Gym $gym, User $user): ?string
    {
        if (!$this->memberAlreadyRenewsAutomatically($gym, $user)) {
            return null;
        }

        $charges = app(MembershipRenewalChargeService::class);
        $provider = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->where('user_id', $user->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->get()
            ->map(fn (Membership $membership): ?string => $charges->automaticPaymentProvider($membership))
            ->first(fn (?string $provider): bool => $provider !== null);

        return match ($provider) {
            'stripe' => 'Your card is charged automatically, so there is nothing to renew. To move to a different plan, ask at reception.',
            null => 'You already have a membership that renews automatically. To move to a different plan, ask at reception.',
            default => 'Your Direct Debit is active, so there is nothing to renew. To move to a different plan, ask at reception.',
        };
    }

    public function startStaffMembershipPurchase(Gym $gym, User $user, MembershipPlan $plan, ?string $returnHost = null): BillingIntent
    {
        return $this->startPlanIntent(
            $gym,
            $user,
            $plan,
            'staff_member_purchase',
            $returnHost,
            [
                'surface' => 'staff_portal',
            ],
        );
    }

    /**
     * @param array<string, mixed> $providerData
     */
    public function completeBillingIntent(BillingIntent $intent, array $providerData): BillingIntent
    {
        if ($intent->status === 'completed') {
            return $intent->fresh() ?? $intent;
        }

        $intent->loadMissing('membership.membershipPlan', 'membershipPlan', 'user');

        return DB::transaction(function () use ($intent, $providerData): BillingIntent {
            // The browser return and the billing_requests.fulfilled webhook
            // can arrive together; only one of them completes the intent.
            $locked = BillingIntent::query()->whereKey($intent->getKey())->lockForUpdate()->first();
            if ($locked instanceof BillingIntent && $locked->status === 'completed') {
                return $locked->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $locked;
            }

            // A payment taken against a membership the member already has pays
            // for a new period (staff Pay & Renew, or an overdue member moving
            // onto Direct Debit), so its dates have to move on.
            $renewsExistingMembership = $intent->membership instanceof Membership
                && $intent->flow_type === 'renewal_payment_and_mandate'
                && (float) $intent->amount > 0;

            $membership = $this->resolveMembershipForIntent($intent);
            $membership->loadMissing('membershipPlan', 'user');
            $plan = $membership->membershipPlan;

            if (!$plan) {
                throw new RuntimeException('Billing intent requires a membership plan to complete.');
            }

            // The portal refuses to start this switch on a membership that
            // is cancelled or still unpaid. This is the switch already open
            // at GoCardless when the gym cancelled: nothing was paid, so the
            // membership is left as the gym set it and no subscription starts.
            if ($intent->flow_type === 'mandate_only' && ($block = $membership->directDebitSwitchBlock()) !== null) {
                Log::info('A Direct Debit switch was not completed: the membership is '.$block, [
                    'membership_id' => $membership->id,
                    'billing_intent_uuid' => $intent->uuid,
                ]);

                $intent->forceFill([
                    'status' => 'failed',
                    'failed_at' => now(),
                    'completed_at' => null,
                    'metadata' => array_merge($intent->metadata ?? [], [
                        'failure_reason' => 'The membership is '.$block.', so it was not moved onto Direct Debit.',
                    ]),
                ])->save();

                return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
            }

            // A sign-up this checkout switches on for the first time, as
            // opposed to a member renewing or moving onto Direct Debit. Read
            // before the membership is made active below.
            $firstActivation = in_array($membership->status, [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT], true)
                && $membership->activated_at === null
                && $membership->last_payment_date === null;

            // A member who chose to pay at the gym and is renewed by staff
            // with Pay & Renew pays for one period by Direct Debit. That is
            // not a request to start collecting every month: doing so set up
            // a new subscription and overrode the choice they made.
            $keepsPayingAtGym = $renewsExistingMembership && $this->memberChoseToPayAtGym($membership, $plan, $intent);

            $planSupportsRecurringCollection = $this->planSupportsRecurringCollection($plan) && !$keepsPayingAtGym;

            // The profile's metadata also holds the member's instalment plans
            // and outbound payments. Writing only last_intent_uuid replaced
            // the whole column and erased them.
            $existingProfile = MemberBillingProfile::query()
                ->where('gym_id', $membership->gym_id)
                ->where('user_id', $membership->user_id)
                ->where('provider', 'gocardless')
                ->first();
            $existingMetadata = $existingProfile?->metadata;
            if (is_string($existingMetadata)) {
                $existingMetadata = json_decode($existingMetadata, true);
            }
            $profileMetadata = array_merge(
                is_array($existingMetadata) ? $existingMetadata : [],
                ['last_intent_uuid' => $intent->uuid],
            );

            $profileAttributes = [
                'payment_mode' => 'direct_debit',
                'metadata' => $profileMetadata,
            ];

            $newMandateId = trim((string) ($providerData['provider_mandate_id'] ?? ''));
            if ($newMandateId === '' && $existingProfile instanceof MemberBillingProfile) {
                // This checkout only took a payment (a plan that does not
                // renew, or Pay & Renew on one), so it set up no mandate. The
                // member's existing mandate still pays for their other
                // memberships. Writing nothing over it made them look like
                // they had nothing on file: the nightly run marked them
                // unpaid, and later mandate webhooks found no profile. The
                // customer stays the one that mandate belongs to.
                $profileAttributes['provider_customer_id'] = $existingProfile->provider_customer_id
                    ?: ($providerData['provider_customer_id'] ?? null);
            } else {
                $profileAttributes += [
                    'provider_customer_id' => $providerData['provider_customer_id'] ?? null,
                    'provider_mandate_id' => $newMandateId !== '' ? $newMandateId : null,
                    'mandate_status' => $providerData['mandate_status'] ?? 'pending_submission',
                    'action_required' => false,
                    'action_reason' => null,
                ];
            }

            $profile = MemberBillingProfile::query()->updateOrCreate(
                [
                    'gym_id' => $membership->gym_id,
                    'user_id' => $membership->user_id,
                    'provider' => 'gocardless',
                ],
                $profileAttributes,
            );

            if ($planSupportsRecurringCollection && $this->shouldCreateSubscription($plan, $membership, $profile)) {
                $connection = $this->resolveConnection($membership->gym);
                $client = $this->clientFactory->makeForConnection($connection);
                $subscriptionParams = $this->buildSubscriptionPayload(
                    $membership,
                    $plan,
                    $profile,
                    (float) $intent->amount <= 0,
                    $this->mandateEarliestChargeDate($client, (string) $profile->provider_mandate_id),
                );

                // A contract whose first collection would already fall on
                // its end (switched to Direct Debit in its last days) owes
                // nothing more. GoCardless needs a count of at least one, so
                // no subscription is made; the contract ends on its day.
                $collectionsLeft = $this->remainingContractCollections($membership, $plan, Carbon::parse($subscriptionParams['start_date']));
                if ($collectionsLeft === 0) {
                    Log::info('No GoCardless subscription made: the contract ends before its first collection', [
                        'membership_id' => $membership->id,
                        'first_collection' => $subscriptionParams['start_date'],
                        'contract_ends_at' => $membership->minimumContractEndDate()?->toDateString(),
                    ]);
                } else {
                    $subscription = $client->subscriptions()->create([
                        'params' => $subscriptionParams,
                        'headers' => [
                            'Idempotency-Key' => 'subscription:' . $intent->uuid,
                        ],
                    ]);

                    $profile->forceFill([
                        'provider_subscription_id' => $subscription->id ?? null,
                        'subscription_status' => $subscription->status ?? 'active',
                        'next_billing_date' => $this->firstChargeDateOf($subscription)?->toDateString() ?? $subscriptionParams['start_date'],
                    ])->save();
                }
            }

            $firstPayment = null;
            if ((float) $intent->amount > 0) {
                $firstPayment = $this->failCancelledFirstPayment(
                    $this->recordFirstPayment($membership, $intent, $profile, $providerData),
                );
            }

            // The first payment can already have failed or been cancelled by
            // now: the member closed the tab and this runs from a late
            // webhook, whose payment event had no row to land on and is not
            // sent again. Nothing was paid, so the membership is not moved on
            // as if it had been, and it is marked unpaid below.
            $firstPaymentFailed = $firstPayment instanceof Payment && $firstPayment->status === 'failed';
            $paidNow = (float) $intent->amount > 0 && !$firstPaymentFailed;

            // Pay & Renew on a membership that does not renew by itself buys
            // one more period. When its payment failed, nothing was bought,
            // so the membership stays as it was and the member renews again.
            // Marked active and unpaid instead, paying at the desk cleared
            // the unpaid flag but not the old end date: a lapsed member was
            // still turned away as expired, and staff could take a second
            // payment through Renew.
            $renewalBoughtNothing = $renewsExistingMembership && $firstPaymentFailed && !$planSupportsRecurringCollection;

            $nextBillingDate = $profile->next_billing_date ?? $membership->next_billing_date ?? $this->resolveNextBillingDate($plan, today());
            $endDate = $membership->end_date ?? $this->resolveEndDate($membership, $plan);

            if ($renewsExistingMembership && !$firstPaymentFailed) {
                // The old dates won before, so a member who had just paid
                // kept a past end date and was still turned away as expired.
                [$nextBillingDate, $endDate] = $this->datesAfterPaidRenewal($membership, $plan, $profile, $planSupportsRecurringCollection);
            } elseif ($renewsExistingMembership && $planSupportsRecurringCollection) {
                // The payment failed, but the membership now renews by itself
                // and owes this period, so it has no end date, the same as
                // after a paid renewal. A lapsed membership kept its old end
                // date, and the member was still turned away as expired after
                // paying at the desk. The due date is left alone: recording
                // the failure below puts it back to the unpaid period.
                $endDate = null;
            } elseif (
                !$renewsExistingMembership
                && $planSupportsRecurringCollection
                && $profile->provider_subscription_id
                && !$this->subscriptionHasEnded($profile)
                && !$membership->hasScheduledCancellation()
                && !$membership->hasCancellationDateOnly()
            ) {
                // A paid-up member who paid at the gym and only set up the
                // mandate now renews by subscription. Their paid-up-to date
                // stayed as the end date, so from the day after it they were
                // turned away as expired while GoCardless kept collecting.
                // A membership that is cancelled for that date keeps it, and
                // so does a contract that ends before a first collection (it
                // gets no subscription).
                $endDate = null;
            }

            if (!$renewalBoughtNothing) {
                $membership->forceFill([
                    'payment_method' => 'direct_debit',
                    'auto_renew' => $planSupportsRecurringCollection,
                    'gocardless_mandate_id' => $profile->provider_mandate_id,
                    'gocardless_subscription_id' => $profile->provider_subscription_id,
                    'status' => Membership::STATUS_ACTIVE,
                    // A lapsed membership renewed here is running again; the
                    // reports leave out any that still has an expiry date.
                    'expired_at' => null,
                    'activated_at' => $membership->activated_at ?? now(),
                    // Only a paid renewal is a renewal. Stamped on every
                    // checkout, a new joiner and a member who only moved
                    // onto Direct Debit were emailed that their membership
                    // had renewed, and counted in the renewals report.
                    'renewed_at' => $renewsExistingMembership && !$firstPaymentFailed ? now() : $membership->renewed_at,
                    'last_payment_date' => $paidNow ? now() : $membership->last_payment_date,
                    'last_billing_date' => $paidNow ? today() : $membership->last_billing_date,
                    'next_billing_date' => $nextBillingDate,
                    'end_date' => $endDate,
                    'price_paid' => (float) $intent->amount > 0 ? $intent->amount : $membership->price_paid,
                ])->save();

                // No other code raises this for a Direct Debit sign-up, so
                // the welcome email and the staff new-member alert never went
                // out. Not when the first payment has already failed: the
                // member is told about that instead.
                if ($firstActivation && !$firstPaymentFailed) {
                    app(MembershipService::class)->announceFirstActivation($membership);
                }
            }

            if ($firstPayment instanceof Payment && !$renewalBoughtNothing) {
                $firstPayment = $this->stampFirstPaymentPeriod($firstPayment, $plan, $nextBillingDate);
            }

            // A mandate is something we can charge: the member no longer needs
            // to add a payment method, and if their last payment failed this
            // renewal (amount > 0) has made it good.
            $billingState = app(MembershipBillingStateService::class);
            if ($renewalBoughtNothing) {
                // Nothing was bought, so nothing is owed on this payment. It
                // is not a renewal to settle at the gym or to retry: a retry
                // from the payments ledger took the money and renewed
                // nothing. The marker keeps it that way when the gym raises
                // its retry count, and when the failure webhook for it is
                // processed after this (Payment::boughtNothing()).
                if ($firstPayment instanceof Payment) {
                    $firstPaymentMetadata = is_array($firstPayment->metadata) ? $firstPayment->metadata : [];
                    $firstPaymentMetadata['renewal_bought_nothing_at'] = $firstPaymentMetadata['renewal_bought_nothing_at'] ?? now()->toIso8601String();

                    $firstPayment->forceFill([
                        'is_recurring' => false,
                        'next_retry_at' => null,
                        'retry_count' => max((int) $firstPayment->retry_count, PaymentRetryPolicy::forGym($membership->gym)->attempts),
                        'metadata' => $firstPaymentMetadata,
                    ])->save();
                }

                Log::info('A GoCardless renewal payment failed before the checkout completed. The membership was left as it was.', [
                    'membership_id' => $membership->id,
                    'payment_id' => $firstPayment?->id,
                    'billing_intent_uuid' => $intent->uuid,
                ]);
            } else {
                $billingState->clearPaymentMethodRequired($membership->fresh() ?? $membership);
            }

            if ($paidNow) {
                // Keep the renewal's own Direct Debit, which is still on its
                // way. Withdrawing it at GoCardless along with the unpaid
                // period's payments renewed the member without them paying.
                $billingState->clearPastDue($membership->fresh() ?? $membership, $firstPayment);
            } elseif ($firstPaymentFailed && !$renewalBoughtNothing) {
                // The same as when the failure webhook arrives after this:
                // stopped at the door, and the owner and the member told. They
                // are told only once this checkout is saved: if anything below
                // fails, it is rolled back and nothing failed as far as they
                // are concerned. A failure already recorded (the webhook got
                // here first) was told about then.
                $billingState->markFirstPaymentAsOwed($firstPayment);
                $failedPayment = $firstPayment->fresh() ?? $firstPayment;
                $failureReason = (string) ($failedPayment->failure_reason ?: self::FIRST_PAYMENT_FAILED_REASON);
                if ($billingState->recordFailure($failedPayment, $failureReason, notify: false)) {
                    DB::afterCommit(static fn () => $billingState->notifyRecordedFailure($failedPayment, $failureReason));
                }
            }

            $intent->forceFill([
                'membership_id' => $membership->id,
                'membership_plan_id' => $plan->id,
                'status' => 'completed',
                'completed_at' => now(),
                'failed_at' => null,
                'metadata' => array_filter(array_merge($intent->metadata ?? [], [
                    'provider_customer_id' => $profile->provider_customer_id,
                    'provider_mandate_id' => $profile->provider_mandate_id,
                    'provider_subscription_id' => $profile->provider_subscription_id,
                ]), static fn ($value): bool => $value !== null),
            ])->save();

            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        });
    }

    public function completeHostedReturn(BillingIntent $intent): BillingIntent
    {
        if ($intent->status === 'completed') {
            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        }

        $connection = $this->resolveConnection($intent->gym);
        $client = $this->clientFactory->makeForConnection($connection);
        $billingRequest = $client->billingRequests()->get($intent->provider_billing_request_id);

        if ($this->readProviderValue($billingRequest, ['status']) !== 'fulfilled') {
            throw new RuntimeException('GoCardless checkout has not completed yet.');
        }

        return $this->completeBillingIntent($intent, $this->providerDataFromBillingRequest($client, $billingRequest));
    }

    /**
     * GoCardless sent billing_requests.fulfilled. The member may have closed
     * the tab before the redirect back, so the checkout is finished here too.
     * Returns null when no pending intent matches the billing request.
     */
    public function completeFromFulfilledWebhook(string $billingRequestId): ?BillingIntent
    {
        $billingRequestId = trim($billingRequestId);
        if ($billingRequestId === '') {
            return null;
        }

        $intent = BillingIntent::query()
            ->where('provider', 'gocardless')
            ->where('provider_billing_request_id', $billingRequestId)
            ->first();

        if (!$intent instanceof BillingIntent || $intent->status === 'completed') {
            return $intent;
        }

        return $this->completeHostedReturn($intent);
    }

    /**
     * @return array<string, mixed>
     */
    private function providerDataFromBillingRequest(object $client, object|array $billingRequest): array
    {
        $mandateId = $this->readProviderValue($billingRequest, ['links', 'mandate_request_mandate'])
            ?? $this->readProviderValue($billingRequest, ['links', 'mandate'])
            ?? $this->readProviderValue($billingRequest, ['resources', 'mandate']);
        $paymentId = $this->readProviderValue($billingRequest, ['links', 'payment_request_payment'])
            ?? $this->readProviderValue($billingRequest, ['links', 'payment']);

        // A fulfilled billing request means the mandate was authorised, not
        // that it is active yet: a new Bacs mandate starts at
        // pending_submission. Read the real status back.
        $mandateStatus = 'pending_submission';
        if (is_string($mandateId) && $mandateId !== '') {
            try {
                $mandate = $client->mandates()->get($mandateId);
                $status = trim((string) $this->readProviderValue($mandate, ['status']));
                if ($status !== '') {
                    $mandateStatus = $status;
                }
            } catch (\Throwable) {
                // Keep pending_submission; the mandate webhooks correct it.
            }
        }

        return array_filter([
            'provider_customer_id' => $this->readProviderValue($billingRequest, ['links', 'customer'])
                ?? $this->readProviderValue($billingRequest, ['resources', 'customer']),
            'provider_mandate_id' => $mandateId,
            'mandate_status' => $mandateStatus,
            'provider_payment_id' => $paymentId,
        ], static fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * @param array<string, mixed> $extraMetadata
     */
    public function markIntentFailed(BillingIntent $intent, string $reason, array $extraMetadata = []): BillingIntent
    {
        if ($intent->status === 'completed') {
            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        }

        return DB::transaction(function () use ($intent, $reason, $extraMetadata): BillingIntent {
            $metadata = is_array($intent->metadata) ? $intent->metadata : [];

            $metadata = array_merge($metadata, $extraMetadata, [
                'failure_reason' => trim($reason) !== '' ? trim($reason) : 'Checkout did not complete.',
            ]);

            $intent->forceFill([
                'status' => 'failed',
                'failed_at' => now(),
                'completed_at' => null,
                'metadata' => $metadata,
            ])->save();

            return $intent->fresh(['membership.membershipPlan', 'membershipPlan', 'user']) ?? $intent;
        });
    }

    public function resolveReturnRedirectPath(BillingIntent $intent): string
    {
        $returnPath = $intent->metadata['return_path'] ?? null;
        if (is_string($returnPath) && $returnPath !== '') {
            return $returnPath;
        }

        return match (($intent->metadata['surface'] ?? null)) {
            'public_website' => '/memberships/checkout/return?intent=' . $intent->uuid,
            'staff_portal' => $intent->membership
                ? route('memberships.show', $intent->membership, absolute: false)
                : route('memberships.index', absolute: false),
            default => '/member/billing',
        };
    }

    /**
     * @param array<string, mixed> $metadata
     */
    private function startPlanIntent(
        Gym $gym,
        ?User $user,
        MembershipPlan $plan,
        string $flowType,
        ?string $returnHost,
        array $metadata,
    ): BillingIntent {
        // Refuse a wrong-audience plan here, before the member is sent to
        // GoCardless. The same check runs again when the membership row is
        // written, but by then they have handed over their bank details and
        // a mandate exists. A member with no gender recorded is not a
        // mismatch and passes.
        if (! $plan->matchesGender($user?->gender)) {
            throw MembershipException::planNotForMemberGender(strtolower($plan->audienceLabel()));
        }

        // Same for a member whose membership is paused: they would end up
        // with a second active membership, billed on top when the pause ends.
        if ($user) {
            app(MembershipService::class)->assertNoPausedMembership($user);
        }

        $connection = $this->resolveConnection($gym);
        $amount = $this->formatAmount($plan->price);

        return DB::transaction(function () use ($connection, $gym, $user, $plan, $flowType, $amount, $returnHost, $metadata): BillingIntent {
            $intent = BillingIntent::query()->create([
                'gym_id' => $gym->id,
                'user_id' => $user?->id,
                'membership_plan_id' => $plan->id,
                'provider' => 'gocardless',
                'flow_type' => $flowType,
                'status' => 'pending',
                'amount' => $amount,
                'currency' => (string) ($plan->currency ?: 'GBP'),
                'return_host' => $returnHost,
                'metadata' => $metadata,
            ]);

            return $this->provisionHostedFlow($intent, $connection);
        });
    }

    /**
     * @param array<string, mixed> $context
     */
    private function startMembershipIntent(Membership $membership, string $flowType, ?string $returnHost, array $context = []): BillingIntent
    {
        $membership->loadMissing('membershipPlan', 'user');
        $connection = $this->resolveConnection($membership->gym);
        $amount = $flowType === 'mandate_only'
            ? 0.0
            : (float) ($membership->membershipPlan?->price ?? 0);

        return DB::transaction(function () use ($membership, $connection, $flowType, $amount, $returnHost, $context): BillingIntent {
            $metadata = [
                'surface' => $context['surface'] ?? 'member_portal',
            ];

            if (isset($context['return_path']) && is_string($context['return_path']) && $context['return_path'] !== '') {
                $metadata['return_path'] = $context['return_path'];
            }

            if (isset($context['purpose']) && is_string($context['purpose']) && $context['purpose'] !== '') {
                $metadata['purpose'] = $context['purpose'];
            }

            $intent = BillingIntent::query()->create([
                'gym_id' => $membership->gym_id,
                'user_id' => $membership->user_id,
                'membership_id' => $membership->id,
                'membership_plan_id' => $membership->membership_plan_id,
                'provider' => 'gocardless',
                'flow_type' => $flowType,
                'status' => 'pending',
                'amount' => $this->formatAmount($amount),
                // The plan's currency, as a new purchase uses: the amount is
                // the plan's price and the subscription made afterwards is in
                // the plan's currency. Memberships sold at the desk were all
                // saved as GBP, so a euro gym's member was asked for a Bacs
                // mandate and a payment in pounds.
                'currency' => (string) ($membership->membershipPlan?->currency ?: $membership->currency ?: 'GBP'),
                'return_host' => $returnHost,
                'metadata' => $metadata,
            ]);

            return $this->provisionHostedFlow($intent, $connection);
        });
    }

    private function provisionHostedFlow(BillingIntent $intent, GymPaymentConnection $connection): BillingIntent
    {
        $intent->loadMissing('membership.membershipPlan', 'membershipPlan', 'user');

        $client = $this->clientFactory->makeForConnection($connection);
        $billingRequest = $client->billingRequests()->create([
            'params' => $this->buildBillingRequestPayload($intent, $connection),
            'headers' => [
                'Idempotency-Key' => 'billing-request:' . $intent->uuid,
            ],
        ]);
        $billingRequestFlow = $client->billingRequestFlows()->create([
            'params' => $this->buildBillingRequestFlowPayload($intent, (string) $billingRequest->id),
        ]);

        $intent->forceFill([
            'provider_billing_request_id' => $billingRequest->id ?? null,
            'provider_flow_id' => $billingRequestFlow->id ?? null,
            'expires_at' => isset($billingRequestFlow->expires_at) ? Carbon::parse($billingRequestFlow->expires_at) : null,
            'metadata' => array_filter(array_merge($intent->metadata ?? [], [
                'authorisation_url' => $billingRequestFlow->authorisation_url ?? null,
            ]), static fn ($value): bool => $value !== null),
        ])->save();

        return $intent->fresh() ?? $intent;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBillingRequestPayload(BillingIntent $intent, GymPaymentConnection $connection): array
    {
        $currency = strtoupper((string) ($intent->currency ?: 'GBP'));
        $payload = [
            'metadata' => [
                'intent_uuid' => $intent->uuid,
            ],
        ];
        $requiresMandateRequest = $this->intentRequiresMandateRequest($intent);
        $appFeeMinor = $this->advancedFeatures->appFeeMinorForAmount((float) $intent->amount);

        if ($requiresMandateRequest) {
            $payload['mandate_request'] = array_filter([
                'currency' => $currency,
                'scheme' => $this->directDebitSchemeForCurrency($currency),
                'description' => $this->buildMandateRequestDescription($intent),
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            $mandateVerify = $this->advancedFeatures->protectPlusMandateVerify();
            if ($mandateVerify !== null) {
                $payload['mandate_request']['verify'] = $mandateVerify;
                $payload['metadata']['protect_plus_verify'] = $mandateVerify;
            }
        }

        if ((float) $intent->amount > 0) {
            $payload['payment_request'] = array_filter([
                'amount' => $this->toMinorUnit((float) $intent->amount),
                'currency' => $currency,
                'description' => $this->buildPaymentRequestDescription($intent),
                'scheme' => $this->instantBankPaySchemeForCurrency($currency),
            ], static fn (mixed $value): bool => $value !== null && $value !== '');

            // DD fallback only makes sense when the flow also includes mandate setup.
            if ($requiresMandateRequest) {
                $payload['fallback_enabled'] = true;
            }

            if ($appFeeMinor !== null) {
                $payload['payment_request']['app_fee'] = $appFeeMinor;
                $payload['metadata']['app_fee_minor'] = (string) $appFeeMinor;
            }
        }

        if ($connection->provider_creditor_id) {
            $payload['links'] = [
                'creditor' => $connection->provider_creditor_id,
            ];
        }

        // A returning member already has a GoCardless customer: link it so
        // GoCardless pre-fills their details and bank account on its pages.
        $existingCustomerId = $this->existingCustomerIdForIntent($intent);
        if ($existingCustomerId !== null) {
            $payload['links']['customer'] = $existingCustomerId;
        }

        return $payload;
    }

    /**
     * The Direct Debit scheme for a currency. Null lets GoCardless choose
     * from the currency.
     */
    private function directDebitSchemeForCurrency(string $currency): ?string
    {
        return match (strtoupper($currency)) {
            'GBP' => 'bacs',
            'EUR' => 'sepa_core',
            'USD' => 'ach',
            'CAD' => 'pad',
            'AUD' => 'becs',
            'NZD' => 'becs_nz',
            'SEK' => 'autogiro',
            'DKK' => 'betalingsservice',
            default => null,
        };
    }

    /**
     * The Instant Bank Pay (open banking) scheme for a currency: Faster
     * Payments in the UK, SEPA credit transfer in the eurozone, PayTo in
     * Australia. Null lets GoCardless choose.
     */
    private function instantBankPaySchemeForCurrency(string $currency): ?string
    {
        return match (strtoupper($currency)) {
            'GBP' => 'faster_payments',
            'EUR' => 'sepa_credit_transfer',
            'AUD' => 'pay_to',
            default => null,
        };
    }

    private function existingCustomerIdForIntent(BillingIntent $intent): ?string
    {
        if (!$intent->user_id || !MemberBillingProfile::storageReady()) {
            return null;
        }

        $customerId = MemberBillingProfile::query()
            ->where('gym_id', $intent->gym_id)
            ->where('user_id', $intent->user_id)
            ->where('provider', 'gocardless')
            ->value('provider_customer_id');

        $customerId = trim((string) $customerId);

        return $customerId !== '' ? $customerId : null;
    }

    private function intentRequiresMandateRequest(BillingIntent $intent): bool
    {
        if ($intent->flow_type === 'mandate_only') {
            return true;
        }

        $plan = $this->resolvePlanForIntent($intent);

        return $plan instanceof MembershipPlan
            ? $this->planSupportsRecurringCollection($plan)
            : true;
    }

    /**
     * @return array<string, mixed>
     */
    private function buildBillingRequestFlowPayload(BillingIntent $intent, string $billingRequestId): array
    {
        $payload = [
            'redirect_uri' => $this->buildReturnUrl($intent),
            'exit_uri' => $this->buildExitUrl($intent),
            'show_success_redirect_button' => true,
            'links' => [
                'billing_request' => $billingRequestId,
            ],
        ];

        $prefilledCustomer = $this->buildPrefilledCustomerPayload(
            $intent->user,
            $this->pendingMemberProfileFromIntent($intent)
        );
        if ($prefilledCustomer !== []) {
            $payload['prefilled_customer'] = $prefilledCustomer;
        }

        $prefilledBankAccount = $this->buildPrefilledBankAccountPayload($intent);
        if ($prefilledBankAccount !== []) {
            $payload['prefilled_bank_account'] = $prefilledBankAccount;
        }

        $language = $this->payerLanguageForIntent($intent);
        if ($language !== null) {
            $payload['language'] = $language;
        }

        return $payload;
    }

    /**
     * Bank details GoCardless can pre-fill on its hosted page. It only takes
     * the account type (for ACH in the US); sort codes and account numbers
     * are always typed by the payer on GoCardless's own page.
     *
     * @return array<string, string>
     */
    private function buildPrefilledBankAccountPayload(BillingIntent $intent): array
    {
        if (strtoupper((string) ($intent->currency ?: 'GBP')) !== 'USD') {
            return [];
        }

        $accountType = strtolower(trim((string) (
            data_get($intent->metadata, 'bank_account_type')
            ?? data_get($this->pendingMemberProfileFromIntent($intent), 'bank_account_type')
            ?? 'checking'
        )));

        return in_array($accountType, ['checking', 'savings'], true)
            ? ['account_type' => $accountType]
            : [];
    }

    private function payerLanguageForIntent(BillingIntent $intent): ?string
    {
        // The member is on the page in the site's current language.
        $locale = strtolower(trim((string) (
            data_get($intent->metadata, 'locale') ?? app()->getLocale()
        )));
        $language = substr(str_replace('-', '_', $locale), 0, 2);

        // Languages GoCardless's payment pages are translated into.
        return in_array($language, ['en', 'fr', 'de', 'pt', 'es', 'it', 'nl', 'da', 'nb', 'sl', 'sv'], true)
            ? $language
            : null;
    }

    /**
     * @param array<string, mixed>|null $pendingProfile
     * @return array<string, string>
     */
    private function buildPrefilledCustomerPayload(?User $user, ?array $pendingProfile = null): array
    {
        if ($user) {
            $givenName = $this->trimOrNull($user->first_name);
            $familyName = $this->trimOrNull($user->last_name);
            if ($givenName === null && $familyName === null) {
                [$splitGiven, $splitFamily] = $this->splitName($user->full_name);
                $givenName = $splitGiven !== '' ? $splitGiven : null;
                $familyName = $splitFamily !== '' ? $splitFamily : null;
            }

            $payload = [
                'given_name' => $givenName,
                'family_name' => $familyName,
                'email' => $this->trimOrNull($user->email),
                'address_line1' => $this->trimOrNull($user->address_line_1),
                'address_line2' => $this->trimOrNull($user->address_line_2),
                'city' => $this->trimOrNull($user->city),
                'region' => $this->trimOrNull($user->county),
                'postal_code' => $this->trimOrNull($user->postcode),
                'country_code' => $this->normalizeCountryCode($user->country),
            ];

            return array_filter($payload, static fn (?string $value): bool => $value !== null && $value !== '');
        }

        if (!is_array($pendingProfile) || $pendingProfile === []) {
            return [];
        }

        $firstName = $this->trimOrNull($pendingProfile['first_name'] ?? null);
        $lastName = $this->trimOrNull($pendingProfile['last_name'] ?? null);
        if ($firstName === null && $lastName === null) {
            [$splitGiven, $splitFamily] = $this->splitName((string) ($pendingProfile['name'] ?? ''));
            $firstName = $splitGiven !== '' ? $splitGiven : null;
            $lastName = $splitFamily !== '' ? $splitFamily : null;
        }

        $payload = [
            'given_name' => $firstName,
            'family_name' => $lastName,
            'email' => $this->trimOrNull($pendingProfile['email'] ?? null),
            'address_line1' => $this->trimOrNull($pendingProfile['address_line_1'] ?? null),
            'address_line2' => $this->trimOrNull($pendingProfile['address_line_2'] ?? null),
            'city' => $this->trimOrNull($pendingProfile['city'] ?? null),
            'region' => $this->trimOrNull($pendingProfile['county'] ?? null),
            'postal_code' => $this->trimOrNull($pendingProfile['postcode'] ?? null),
            'country_code' => $this->normalizeCountryCode($pendingProfile['country'] ?? null),
        ];

        return array_filter($payload, static fn (?string $value): bool => $value !== null && $value !== '');
    }

    private function buildPaymentRequestDescription(BillingIntent $intent): string
    {
        $plan = $this->resolvePlanForIntent($intent);
        $planName = trim((string) ($plan?->name ?: 'Membership'));
        $amount = $this->formatMoneyForDisplay((float) $intent->amount, (string) $intent->currency);

        $prefix = match ($intent->flow_type) {
            'renewal_payment_and_mandate' => 'Membership renewal',
            default => 'Membership purchase',
        };

        $cadence = $this->describePlanCadence($plan);
        $description = sprintf('%s for %s (%s).', $prefix, $planName, $amount);
        if ($cadence !== null) {
            $description .= sprintf(' Recurs %s.', $cadence);
        }

        return $this->limitDescription($description);
    }

    private function buildMandateRequestDescription(BillingIntent $intent): string
    {
        $plan = $this->resolvePlanForIntent($intent);
        $membership = $intent->membership;
        $planName = trim((string) ($plan?->name ?: 'Membership'));
        $cadence = $this->describePlanCadence($plan);
        $recurringAmount = $this->resolveRecurringAmount($intent, $plan, $membership);
        $currency = (string) ($intent->currency ?: $plan?->currency ?: 'GBP');

        if ($intent->flow_type === 'mandate_only') {
            $description = sprintf('Direct Debit setup for %s.', $planName);
            if ($recurringAmount !== null) {
                $description .= sprintf(' Upcoming renewal: %s', $this->formatMoneyForDisplay($recurringAmount, $currency));
                if ($cadence !== null) {
                    $description .= ' ' . $cadence;
                }

                // The date the subscription will really start, not the
                // membership's next_billing_date (stale for a member who
                // paid at the gym).
                if ($plan instanceof MembershipPlan && $membership instanceof Membership) {
                    $description .= ' from ' . $this->subscriptionStartDate($membership, $plan, true)->toDateString();
                }

                $description .= '.';
            }

            return $this->limitDescription($description);
        }

        $description = sprintf('Direct Debit mandate for %s.', $planName);
        if ($recurringAmount !== null && $cadence !== null) {
            $description = sprintf(
                'Direct Debit mandate for %s renewals at %s %s.',
                $planName,
                $this->formatMoneyForDisplay($recurringAmount, $currency),
                $cadence,
            );
        }

        return $this->limitDescription($description);
    }

    private function resolvePlanForIntent(BillingIntent $intent): ?MembershipPlan
    {
        if ($intent->membershipPlan instanceof MembershipPlan) {
            return $intent->membershipPlan;
        }

        if ($intent->membership?->membershipPlan instanceof MembershipPlan) {
            return $intent->membership->membershipPlan;
        }

        return null;
    }

    private function resolveRecurringAmount(BillingIntent $intent, ?MembershipPlan $plan, ?Membership $membership): ?float
    {
        if ($plan && (float) $plan->price > 0) {
            return (float) $plan->price;
        }

        if ($membership?->membershipPlan && (float) $membership->membershipPlan->price > 0) {
            return (float) $membership->membershipPlan->price;
        }

        if ((float) $intent->amount > 0) {
            return (float) $intent->amount;
        }

        return null;
    }

    private function describePlanCadence(?MembershipPlan $plan): ?string
    {
        if (!$plan) {
            return null;
        }

        $interval = max(1, (int) ($plan->billing_interval ?: 1));

        return match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'daily' => $interval === 1 ? 'daily' : 'every ' . $interval . ' days',
            'weekly' => $interval === 1 ? 'weekly' : 'every ' . $interval . ' weeks',
            'monthly' => $interval === 1 ? 'monthly' : 'every ' . $interval . ' months',
            'bi_annual' => $interval === 1 ? 'every 6 months' : 'every ' . (6 * $interval) . ' months',
            'yearly' => $interval === 1 ? 'yearly' : 'every ' . $interval . ' years',
            default => null,
        };
    }

    private function formatMoneyForDisplay(float $amount, string $currency): string
    {
        $currency = strtoupper(trim($currency));
        if ($currency === '') {
            $currency = 'GBP';
        }

        return sprintf('%s %.2f', $currency, $amount);
    }

    private function limitDescription(string $description, int $maxLength = 140): string
    {
        $normalized = trim(preg_replace('/\s+/', ' ', $description) ?? '');
        if (strlen($normalized) <= $maxLength) {
            return $normalized;
        }

        return rtrim(substr($normalized, 0, max(0, $maxLength - 3))) . '...';
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function splitName(string $fullName): array
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($fullName)) ?: []));
        if ($parts === []) {
            return ['', ''];
        }

        if (count($parts) === 1) {
            return [$parts[0], ''];
        }

        $familyName = (string) array_pop($parts);

        return [implode(' ', $parts), $familyName];
    }

    private function trimOrNull(mixed $value): ?string
    {
        $normalized = trim((string) $value);

        return $normalized === '' ? null : $normalized;
    }

    private function normalizeCountryCode(mixed $country): ?string
    {
        $normalized = strtolower(trim((string) $country));
        if ($normalized === '') {
            return 'GB';
        }

        if (preg_match('/^[a-z]{2}$/', $normalized) === 1) {
            return strtoupper($normalized);
        }

        if (preg_match('/^[a-z]{3}$/', $normalized) === 1) {
            return match ($normalized) {
                'gbr' => 'GB',
                'irl' => 'IE',
                default => null,
            };
        }

        return match ($normalized) {
            'united kingdom',
            'uk',
            'great britain',
            'england',
            'scotland',
            'wales',
            'northern ireland' => 'GB',
            'ireland',
            'republic of ireland' => 'IE',
            default => null,
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function buildSubscriptionPayload(
        Membership $membership,
        MembershipPlan $plan,
        MemberBillingProfile $profile,
        bool $nothingPaidNow = false,
        ?Carbon $earliestChargeDate = null,
        ?Carbon $startDate = null,
    ): array {
        $intervalUnit = $this->mapSubscriptionIntervalUnit((string) $plan->billing_period);
        $startDate ??= $this->subscriptionStartDate($membership, $plan, $nothingPaidNow, $earliestChargeDate);
        // The amount the nightly run would take: a contract keeps the price
        // it was signed at, so restarting after a pause does not raise it.
        $amount = MembershipRenewalChargeService::renewalPrice($membership, $plan);
        $payload = [
            'amount' => $this->toMinorUnit($amount),
            'currency' => (string) ($plan->currency ?: 'GBP'),
            'interval' => $this->subscriptionIntervalCount($plan),
            'interval_unit' => $intervalUnit,
            'name' => $plan->name,
            'start_date' => $startDate->toDateString(),
            'links' => [
                'mandate' => $profile->provider_mandate_id,
            ],
            'metadata' => [
                'membership_uuid' => $membership->uuid,
                'membership_plan_uuid' => $plan->uuid,
            ],
        ];
        $appFeeMinor = $this->advancedFeatures->appFeeMinorForAmount($amount);
        if ($appFeeMinor !== null) {
            $payload['app_fee'] = $appFeeMinor;
            $payload['metadata']['app_fee_minor'] = (string) $appFeeMinor;
        }

        if ($this->advancedFeatures->isSuccessPlusEnabled()) {
            $payload['retry_if_possible'] = true;
            $payload['metadata']['success_plus_retry_if_possible'] = '1';
        }

        if ($intervalUnit === 'monthly') {
            $payload['day_of_month'] = (string) min(28, (int) $startDate->format('j'));
        }

        // A contract that ends when its term is up must stop collecting then.
        $remainingCollections = $this->remainingContractCollections($membership, $plan, $startDate);
        if ($remainingCollections !== null) {
            $payload['count'] = (string) max(1, $remainingCollections);
        }

        if ($intervalUnit === 'yearly') {
            $payload['day_of_month'] = (string) min(28, (int) $startDate->format('j'));
            $payload['month'] = strtolower($startDate->format('F'));
        }

        return $payload;
    }

    /**
     * Stop a member's GoCardless subscription: the member has chosen to pay
     * at the gym, or their contract has run its course. The mandate stays so
     * a one-off collection is still possible.
     */
    public function cancelSubscriptionForProfile(Gym $gym, MemberBillingProfile $profile): void
    {
        $subscriptionId = trim((string) $profile->provider_subscription_id);
        if ($subscriptionId === '') {
            return;
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];

        $status = strtolower(trim((string) $profile->subscription_status));
        if (!in_array($status, ['cancelled', 'finished', 'expired'], true)) {
            $connection = $this->resolveConnection($gym);
            $client = $this->clientFactory->makeForConnection($connection);
            $client->subscriptions()->cancel($subscriptionId);

            // GoCardless answers with a subscriptions.cancelled webhook. We
            // asked for this one, so the webhook must not flag the member as
            // needing action (see GoCardlessWebhookService).
            $metadata['cancelled_by_app'] = [
                'subscription_id' => $subscriptionId,
                'at' => now()->toIso8601String(),
            ];
        }

        $profile->forceFill([
            'subscription_status' => 'cancelled',
            'next_billing_date' => null,
            'metadata' => $metadata,
        ])->save();
    }

    /**
     * Start a new subscription on the member's existing mandate, first
     * collecting on $from (or the first day GoCardless can collect, if that is
     * later). Used when a paused membership comes back: the old subscription
     * was cancelled at the pause, and a new one keeps the member's own due
     * date instead of GoCardless's original schedule.
     *
     * Null, with nothing asked of GoCardless, for a contract that ends at
     * its term and owes no collection from that date. GoCardless needs a
     * count of at least one, so a subscription would take a payment on or
     * after the contract end, and the member would be let go on that day
     * while the bank still paid it.
     *
     * @return Carbon|null the first collection date
     */
    public function startSubscriptionFrom(Membership $membership, MemberBillingProfile $profile, Carbon $from, string $idempotencyKey): ?Carbon
    {
        $membership->loadMissing('membershipPlan', 'gym');
        $plan = $membership->membershipPlan;

        if (!$plan instanceof MembershipPlan || !$this->planSupportsRecurringCollection($plan)) {
            throw new RuntimeException('This plan is not collected by a Direct Debit subscription.');
        }

        $mandateId = trim((string) $profile->provider_mandate_id);
        if ($mandateId === '') {
            throw new RuntimeException('This member has no Direct Debit mandate.');
        }

        $client = $this->clientFactory->makeForConnection($this->resolveConnection($membership->gym));

        $start = $from->copy()->startOfDay();
        $earliest = $this->mandateEarliestChargeDate($client, $mandateId)
            ?? today()->addDays(self::FIRST_COLLECTION_LEAD_DAYS);
        if ($earliest->gt($start)) {
            $start = $earliest->copy();
        }

        if ($this->remainingContractCollections($membership, $plan, $start) === 0) {
            Log::info('No GoCardless subscription made after a pause: the contract ends before its first collection', [
                'membership_id' => $membership->id,
                'first_collection' => $start->toDateString(),
                'contract_ends_at' => $membership->minimumContractEndDate()?->toDateString(),
            ]);

            return null;
        }

        $params = $this->buildSubscriptionPayload($membership, $plan, $profile, startDate: $start);
        $subscription = $client->subscriptions()->create([
            'params' => $params,
            'headers' => [
                'Idempotency-Key' => $idempotencyKey,
            ],
        ]);

        return $this->recordRestartedSubscription($membership, $profile, $subscription, $start);
    }

    /**
     * Take a subscription GoCardless made on the member's mandate as theirs:
     * the one just asked for, or one an earlier request made without our
     * hearing back (unrecordedSubscriptionsFor).
     *
     * @return Carbon the first collection date
     */
    public function recordRestartedSubscription(Membership $membership, MemberBillingProfile $profile, object $subscription, Carbon $fallbackStart): Carbon
    {
        $firstCharge = $this->firstChargeDateOf($subscription) ?? $fallbackStart->copy()->startOfDay();
        $subscriptionId = $this->readProviderValue($subscription, ['id']);
        $status = $this->readProviderValue($subscription, ['status']);

        $profile->forceFill([
            'provider_subscription_id' => $subscriptionId,
            'subscription_status' => $status ?? 'active',
            'next_billing_date' => $firstCharge->toDateString(),
        ])->save();

        $membership->forceFill([
            'gocardless_subscription_id' => $subscriptionId,
        ])->save();

        return $firstCharge;
    }

    /**
     * Subscriptions on the member's mandate that were made for this
     * membership and can still collect, but are not the one the profile
     * records. A request that timed out can leave one behind: GoCardless
     * made it and we never heard back, so nothing we hold would stop it.
     *
     * @return list<object>
     */
    public function unrecordedSubscriptionsFor(Membership $membership, MemberBillingProfile $profile): array
    {
        $mandateId = trim((string) $profile->provider_mandate_id);
        $membershipUuid = trim((string) $membership->uuid);
        if ($mandateId === '' || $membershipUuid === '') {
            return [];
        }

        $membership->loadMissing('gym');
        $client = $this->clientFactory->makeForConnection($this->resolveConnection($membership->gym));
        $response = $client->subscriptions()->list([
            'params' => ['mandate' => $mandateId, 'limit' => 500],
        ]);

        $records = $this->readProviderValue($response, ['records']);
        $recorded = trim((string) $profile->provider_subscription_id);
        $found = [];

        foreach (is_iterable($records) ? $records : [] as $subscription) {
            if (!is_object($subscription) && !is_array($subscription)) {
                continue;
            }

            $id = trim((string) $this->readProviderValue($subscription, ['id']));
            $status = strtolower(trim((string) $this->readProviderValue($subscription, ['status'])));
            $madeFor = trim((string) $this->readProviderValue($subscription, ['metadata', 'membership_uuid']));

            // Every subscription we make carries the membership's uuid.
            if ($id === '' || $id === $recorded || $madeFor !== $membershipUuid) {
                continue;
            }

            if (!in_array($status, ['pending_customer_approval', 'active', 'paused'], true)) {
                continue;
            }

            $found[] = is_array($subscription) ? (object) $subscription : $subscription;
        }

        return $found;
    }

    /**
     * Stop a subscription no profile records (unrecordedSubscriptionsFor).
     * The cancelled webhook GoCardless sends for it is ignored, since no
     * profile holds its id, so the member is not flagged for it.
     */
    public function cancelUnrecordedSubscription(Gym $gym, string $subscriptionId): void
    {
        $subscriptionId = trim($subscriptionId);
        if ($subscriptionId === '') {
            return;
        }

        $client = $this->clientFactory->makeForConnection($this->resolveConnection($gym));
        $client->subscriptions()->cancel($subscriptionId);
    }

    /**
     * The first day GoCardless can collect on this mandate, or null when it
     * cannot be asked.
     */
    private function mandateEarliestChargeDate(object $client, string $mandateId): ?Carbon
    {
        if ($mandateId === '' || !method_exists($client, 'mandates')) {
            return null;
        }

        try {
            $value = $this->readProviderValue($client->mandates()->get($mandateId), ['next_possible_charge_date']);
        } catch (\Throwable $e) {
            Log::info('Could not read the mandate\'s next possible charge date', [
                'mandate_id' => $mandateId,
                'error' => $e->getMessage(),
            ]);

            return null;
        }

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The date a subscription will really collect first. GoCardless moves a
     * charge that falls on a weekend or bank holiday to the next working day.
     */
    private function firstChargeDateOf(object|array $subscription): ?Carbon
    {
        $value = $this->readProviderValue($subscription, ['upcoming_payments', 0, 'charge_date'])
            ?? $this->readProviderValue($subscription, ['next_payment_date'])
            ?? $this->readProviderValue($subscription, ['start_date']);

        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * Ask GoCardless to drop a payment that has not been submitted to the
     * bank yet (a retry we have withdrawn because the member paid another
     * way). Once submitted it cannot be cancelled and this is a no-op.
     */
    public function cancelPendingPayment(Gym $gym, string $providerPaymentId): void
    {
        $providerPaymentId = trim($providerPaymentId);
        if ($providerPaymentId === '') {
            return;
        }

        $connection = $this->resolveConnection($gym);
        $client = $this->clientFactory->makeForConnection($connection);

        $payment = $client->payments()->get($providerPaymentId);
        $status = strtolower((string) $this->readProviderValue($payment, ['status']));

        if (in_array($status, ['pending_customer_approval', 'pending_submission'], true)) {
            $client->payments()->cancel($providerPaymentId);
        }
    }

    /**
     * How many more collections a fixed-term contract has left from the
     * subscription's first charge date, or null when it carries on.
     */
    private function remainingContractCollections(Membership $membership, MembershipPlan $plan, Carbon $firstChargeDate): ?int
    {
        if (!$plan->endsAfterContract()) {
            return null;
        }

        $contractEnd = $membership->minimumContractEndDate() ?? $plan->contractMinimumEndDate($membership->start_date);
        if (!$contractEnd instanceof Carbon) {
            return null;
        }

        $count = 0;
        $chargeDate = $firstChargeDate->copy()->startOfDay();
        $interval = $this->subscriptionIntervalCount($plan);
        $unit = $this->mapSubscriptionIntervalUnit((string) $plan->billing_period);

        // Each collection is counted on the member's billing day. GoCardless
        // collects on the 28th at the latest, so for a member who joined on
        // the 31st the 28 Jan collection is really the 31 Jan one: the day
        // the contract ends, not another month of it. The nightly run holds
        // the same dates to the contract end (contractOwesNothingFrom).
        $billingDay = MembershipPlan::billingDayFor($membership);
        while (!$plan->contractOwesNothingFrom($chargeDate, $contractEnd, $billingDay) && $count < 240) {
            $count++;
            $chargeDate = match ($unit) {
                'weekly' => $chargeDate->addWeeks($interval),
                'yearly' => $chargeDate->addYears($interval),
                'daily' => $chargeDate->addDays($interval),
                default => $chargeDate->addMonthsNoOverflow($interval),
            };
        }

        return $count;
    }

    private function resolveConnection(?Gym $gym): GymPaymentConnection
    {
        if (!$gym) {
            throw new RuntimeException('A gym is required for GoCardless billing.');
        }

        $connection = GymPaymentConnection::findForGym($gym->id, 'gocardless', 'connected', latest: true);

        if (!$connection) {
            throw new RuntimeException('This gym does not have an active GoCardless connection.');
        }

        return $connection;
    }

    private function membershipNeedsImmediatePayment(Membership $membership): bool
    {
        if ($membership->status === Membership::STATUS_EXPIRED) {
            return true;
        }

        // Their Direct Debit or card takes this period by itself, even on the
        // day it is due. A member changing their bank details on that day was
        // charged for it a second time.
        if (app(MembershipRenewalChargeService::class)->automaticPaymentProvider($membership) !== null) {
            return false;
        }

        $renewalDate = $membership->renewal_date;

        return $renewalDate !== null && $renewalDate->startOfDay()->lte(today());
    }

    private function shouldCreateSubscription(MembershipPlan $plan, Membership $membership, MemberBillingProfile $profile): bool
    {
        if (!$this->planSupportsRecurringCollection($plan)) {
            return false;
        }

        if (!$profile->provider_mandate_id) {
            return false;
        }

        // A subscription that has been cancelled or has finished collects
        // nothing. Keeping its id blocked a new one, so a member coming back
        // to Direct Debit was never billed for the plan they chose.
        if ($profile->provider_subscription_id && !$this->subscriptionHasEnded($profile)) {
            return false;
        }

        return true;
    }

    /**
     * Next billing date and end date for a membership the member has just
     * paid to renew.
     *
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function datesAfterPaidRenewal(Membership $membership, MembershipPlan $plan, MemberBillingProfile $profile, bool $recurring): array
    {
        $today = today();

        if ($recurring) {
            // It renews by itself from here, so there is no end date. The
            // next collection is the subscription's, or one period from today
            // when the only date on record is already behind us.
            $next = $profile->next_billing_date ?? $membership->next_billing_date;
            if (!$next instanceof Carbon || $next->copy()->startOfDay()->lte($today)) {
                $next = $this->resolveNextBillingDate($plan, $today);
            }

            return [$next, null];
        }

        // A fixed term: the payment buys one more period, after any time
        // still paid for, or from today when it has lapsed.
        $base = $membership->end_date instanceof Carbon && $membership->end_date->copy()->startOfDay()->gte($today)
            ? $membership->end_date->copy()->startOfDay()
            : $today->copy();
        $end = $this->resolveNextBillingDate($plan, $base) ?? $membership->end_date;

        return [$end, $end];
    }

    /**
     * The first collection date of a new subscription: one period from today
     * for a member who has just paid for this period.
     *
     * A member already paid up to a later date who only set up the mandate
     * is next due on that date, not one period from today. Starting from
     * today gave them free time: up to 11 months on a yearly plan. GoCardless
     * cannot collect on a brand-new mandate straight away, so a due date only
     * days off moves to the earliest date it can.
     *
     * $earliestChargeDate is the mandate's next_possible_charge_date. A start
     * before it is rejected by GoCardless, which rolled back the member's
     * whole checkout (bank holidays can push it well past a week). Without
     * it (the lookup failed, or there is no mandate yet) a fixed lead of
     * FIRST_COLLECTION_LEAD_DAYS is used instead.
     */
    private function subscriptionStartDate(?Membership $membership, MembershipPlan $plan, bool $nothingPaidNow, ?Carbon $earliestChargeDate = null): Carbon
    {
        $startDate = $this->resolveNextBillingDate($plan, today()) ?? today()->addMonth();

        $dueDate = $nothingPaidNow ? $this->membershipDueDate($membership) : null;
        if ($dueDate instanceof Carbon && $dueDate->gt(today())) {
            if ($earliestChargeDate instanceof Carbon) {
                $startDate = $dueDate->gt($earliestChargeDate) ? $dueDate->copy() : $earliestChargeDate->copy();
            } else {
                $earliest = today()->addDays(self::FIRST_COLLECTION_LEAD_DAYS);
                $floor = $earliest->lt($startDate) ? $earliest : $startDate;
                $startDate = $dueDate->gt($floor) ? $dueDate->copy() : $floor->copy();
            }
        }

        if ($earliestChargeDate instanceof Carbon && $earliestChargeDate->gt($startDate)) {
            $startDate = $earliestChargeDate->copy();
        }

        return $startDate;
    }

    /**
     * The day the member's next period starts. A membership paid at the gym
     * is paid up to its end date; its next_billing_date is only the one
     * written when it was created.
     */
    private function membershipDueDate(?Membership $membership): ?Carbon
    {
        if (!$membership instanceof Membership) {
            return null;
        }

        if ($membership->auto_renew && $membership->next_billing_date instanceof Carbon) {
            return $membership->next_billing_date->copy()->startOfDay();
        }

        if ($membership->end_date instanceof Carbon) {
            return $membership->end_date->copy()->startOfDay()->addDay();
        }

        return $membership->next_billing_date?->copy()->startOfDay();
    }

    /**
     * Whether this membership is one the member (or the plan) set to be paid
     * at the gym. A member switching to Direct Debit from the portal has just
     * changed their mind, so their checkout does not count.
     */
    private function memberChoseToPayAtGym(Membership $membership, MembershipPlan $plan, BillingIntent $intent): bool
    {
        if ((string) data_get($intent->metadata, 'purpose') === 'switch_to_direct_debit') {
            return false;
        }

        if ($plan->forcesAutomaticRenewal()) {
            return false;
        }

        if ($plan->forcesPayAtGym()) {
            return true;
        }

        $source = trim((string) $membership->renewal_preference_source);

        return !$membership->auto_renew
            && $source !== ''
            && $source !== MembershipRenewalPreferenceService::SOURCE_KIOSK_POSTPONED;
    }

    private function subscriptionHasEnded(MemberBillingProfile $profile): bool
    {
        return in_array(
            strtolower(trim((string) $profile->subscription_status)),
            ['cancelled', 'canceled', 'expired', 'finished'],
            true,
        );
    }

    /**
     * Whether the member already pays automatically at this gym: a
     * GoCardless or Stripe subscription still collecting, or an active
     * membership that renews by itself. The nightly run charges that one by
     * card or Direct Debit whatever it was bought with, so a second plan
     * bought here would be billed alongside it.
     */
    private function memberAlreadyRenewsAutomatically(Gym $gym, User $user): bool
    {
        $renewing = Membership::query()
            ->withoutGlobalScope('gym')
            ->where('gym_id', $gym->id)
            ->where('user_id', $user->id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->exists();

        if ($renewing) {
            return true;
        }

        if (!MemberBillingProfile::storageReady()) {
            return false;
        }

        foreach (['gocardless', 'stripe'] as $provider) {
            $profile = MemberBillingProfile::findForGymMember((int) $gym->id, (int) $user->id, $provider);
            if (!$profile || trim((string) $profile->provider_subscription_id) === '') {
                continue;
            }

            $status = strtolower(trim((string) $profile->subscription_status));
            if (!in_array($status, ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'], true)) {
                return true;
            }
        }

        return false;
    }

    private function planSupportsRecurringCollection(MembershipPlan $plan): bool
    {
        if (!(bool) $plan->auto_renew) {
            return false;
        }

        return in_array($this->mapSubscriptionIntervalUnit((string) $plan->billing_period), ['weekly', 'monthly', 'yearly'], true);
    }

    private function resolveMembershipForIntent(BillingIntent $intent): Membership
    {
        if ($intent->membership) {
            return $intent->membership;
        }

        $plan = $intent->membershipPlan;
        $user = $intent->user;

        if (!$user) {
            $user = $this->resolveOrCreatePendingMemberForIntent($intent);
            $intent->load('user');
        }

        if (!$plan || !$user) {
            throw new RuntimeException('Billing intent requires a user and membership plan.');
        }

        // This path writes the membership row itself instead of going through
        // MembershipService, so it has to turn away a wrong-audience plan on
        // its own. An unrecorded gender is not a mismatch and passes here.
        if (!$plan->matchesGender($user->gender)) {
            throw MembershipException::planNotForMemberGender(strtolower($plan->audienceLabel()));
        }

        // Dated on the gym's clock: GoCardless's webhook can finish this
        // sign-up, and it runs on UTC. West of UTC in the gym's evening that
        // dated the start tomorrow, and the member was turned away until
        // midnight. A fixed term ends a term after that same day.
        $today = Membership::nowAtGym($intent->gym)->startOfDay();

        $membership = Membership::query()->create([
            'gym_id' => $intent->gym_id,
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_PENDING,
            'start_date' => $today->toDateString(),
            'end_date' => $this->resolveInitialEndDate($plan, $today)?->toDateString(),
            'next_billing_date' => $this->resolveNextBillingDate($plan, $today)?->toDateString(),
            'currency' => (string) ($plan->currency ?: 'GBP'),
            'payment_method' => 'direct_debit',
            'auto_renew' => $this->planSupportsRecurringCollection($plan),
            'price_paid' => 0,
        ]);

        $intent->forceFill([
            'membership_id' => $membership->id,
        ])->save();

        return $membership;
    }

    /**
     * @return array<string, mixed>
     */
    private function pendingMemberProfileFromIntent(BillingIntent $intent): array
    {
        $profile = $intent->metadata['pending_member_profile'] ?? null;

        return is_array($profile) ? $profile : [];
    }

    private function resolveOrCreatePendingMemberForIntent(BillingIntent $intent): ?User
    {
        $profile = $this->pendingMemberProfileFromIntent($intent);
        if ($profile === []) {
            return null;
        }

        $email = strtolower(trim((string) ($profile['email'] ?? '')));
        if ($email === '') {
            return null;
        }

        $existing = User::query()
            ->where('gym_id', $intent->gym_id)
            ->where('role', 'member')
            ->whereRaw('LOWER(email) = ?', [$email])
            ->whereNull('deleted_at')
            ->first();

        $firstName = trim((string) ($profile['first_name'] ?? ''));
        $lastName = trim((string) ($profile['last_name'] ?? ''));
        $fullName = trim((string) ($profile['name'] ?? ''));

        if ($firstName === '' && $lastName === '' && $fullName !== '') {
            [$firstName, $lastName] = $this->splitName($fullName);
        }

        if ($fullName === '') {
            $fullName = trim($firstName . ' ' . $lastName);
        }

        $dateOfBirth = trim((string) ($profile['date_of_birth'] ?? ''));
        $normalizedDob = null;
        if ($dateOfBirth !== '') {
            try {
                $normalizedDob = Carbon::parse($dateOfBirth)->toDateString();
            } catch (\Throwable) {
                $normalizedDob = null;
            }
        }

        $transactionalConsent = array_key_exists('transactional_consent', $profile)
            ? (bool) $profile['transactional_consent']
            : null;
        $marketingConsent = array_key_exists('marketing_consent', $profile)
            ? (bool) $profile['marketing_consent']
            : null;
        $consentSource = $this->emailConsentSourceForIntent($intent);

        if ($existing instanceof User) {
            $notificationPreferences = EmailConsent::mergePreferences(
                existing: is_array($existing->notification_preferences) ? $existing->notification_preferences : [],
                transactional: $transactionalConsent,
                marketing: $marketingConsent,
                source: $consentSource,
            );

            $existing->fill(array_filter([
                'name' => $fullName !== '' ? $fullName : null,
                'first_name' => $firstName !== '' ? $firstName : null,
                'last_name' => $lastName !== '' ? $lastName : null,
                'phone' => $this->trimOrNull($profile['phone'] ?? null),
                'date_of_birth' => $normalizedDob,
                'address_line_1' => $this->trimOrNull($profile['address_line_1'] ?? null),
                'address_line_2' => $this->trimOrNull($profile['address_line_2'] ?? null),
                'city' => $this->trimOrNull($profile['city'] ?? null),
                'postcode' => $this->trimOrNull($profile['postcode'] ?? null),
                'country' => $this->trimOrNull($profile['country'] ?? null),
                'emergency_contact_name' => $this->trimOrNull($profile['emergency_contact_name'] ?? null),
                'emergency_contact_phone' => $this->trimOrNull($profile['emergency_contact_phone'] ?? null),
                'email_verified_at' => $existing->email_verified_at ?? now(),
                'approved_at' => $existing->approved_at ?? now(),
                'is_active' => true,
                'notification_preferences' => $notificationPreferences,
            ], static fn (mixed $value): bool => $value !== null));
            $existing->save();

            $intent->forceFill(['user_id' => $existing->id])->save();

            return $existing;
        }

        $pin = User::generateUniquePin($intent->gym_id);
        $user = User::query()->create([
            'gym_id' => $intent->gym_id,
            'role' => 'member',
            'name' => $fullName !== '' ? $fullName : ($firstName !== '' ? $firstName : 'Member'),
            'first_name' => $firstName !== '' ? $firstName : 'Member',
            'last_name' => $lastName !== '' ? $lastName : null,
            'email' => $email,
            'phone' => $this->trimOrNull($profile['phone'] ?? null),
            'date_of_birth' => $normalizedDob,
            'address_line_1' => $this->trimOrNull($profile['address_line_1'] ?? null),
            'address_line_2' => $this->trimOrNull($profile['address_line_2'] ?? null),
            'city' => $this->trimOrNull($profile['city'] ?? null),
            'postcode' => $this->trimOrNull($profile['postcode'] ?? null),
            'country' => $this->trimOrNull($profile['country'] ?? null),
            'emergency_contact_name' => $this->trimOrNull($profile['emergency_contact_name'] ?? null),
            'emergency_contact_phone' => $this->trimOrNull($profile['emergency_contact_phone'] ?? null),
            'password' => Hash::make(Str::random(40)),
            'pin_code' => User::encodePinForStorage($pin),
            'must_change_password' => true,
            'email_verified_at' => now(),
            'approved_at' => now(),
            'is_active' => true,
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: $transactionalConsent,
                marketing: $marketingConsent,
                source: $consentSource,
            ),
        ]);

        $intent->forceFill(['user_id' => $user->id])->save();

        return $user;
    }

    private function emailConsentSourceForIntent(BillingIntent $intent): string
    {
        return match ((string) ($intent->metadata['surface'] ?? '')) {
            'public_website' => 'website_checkout',
            'kiosk_registration' => 'kiosk',
            'kiosk_handoff' => 'kiosk',
            'staff_portal' => 'admin_member_create',
            default => 'gocardless_checkout',
        };
    }

    /**
     * The first payment taken in the hosted checkout (Instant Bank Pay, or a
     * Direct Debit payment when the payer fell back to one). It is recorded
     * as pending against its GoCardless payment id: only the
     * payments.confirmed webhook marks it paid.
     *
     * @param array<string, mixed> $providerData
     */
    private function recordFirstPayment(Membership $membership, BillingIntent $intent, MemberBillingProfile $profile, array $providerData): Payment
    {
        $providerPaymentId = trim((string) ($providerData['provider_payment_id'] ?? ''));

        if ($providerPaymentId !== '') {
            $existing = Payment::query()
                ->where('payment_provider', 'gocardless')
                ->where('provider_payment_id', $providerPaymentId)
                ->first();
            if ($existing instanceof Payment) {
                return $existing;
            }
        }

        $payment = Payment::query()->create([
            'gym_id' => $membership->gym_id,
            'membership_id' => $membership->id,
            'user_id' => $membership->user_id,
            'payment_method' => 'direct_debit',
            'payment_provider' => 'gocardless',
            'provider_payment_id' => $providerPaymentId !== '' ? $providerPaymentId : null,
            'provider_customer_id' => $profile->provider_customer_id,
            'provider_mandate_id' => $profile->provider_mandate_id,
            'amount' => $intent->amount,
            'currency' => $intent->currency,
            'status' => 'pending',
            'is_recurring' => $intent->flow_type !== 'new_member_purchase',
            'metadata' => array_filter([
                'billing_intent_uuid' => $intent->uuid,
                'provider_subscription_id' => $profile->provider_subscription_id,
                'provider_billing_request_id' => $intent->provider_billing_request_id,
                'gocardless_status' => 'pending_submission',
            ], static fn (mixed $value): bool => $value !== null && $value !== ''),
        ]);

        // Instant Bank Pay can be confirmed before the member is redirected
        // back, and that webhook had no payment row to land on. Catch up.
        if ($providerPaymentId !== '') {
            $this->catchUpFirstPaymentStatus($membership, $payment, $providerPaymentId);
        }

        return $payment->fresh() ?? $payment;
    }

    /**
     * A first payment that GoCardless had already cancelled when the
     * checkout completed here (the payments.cancelled webhook arrived
     * first). Nothing was paid, the same as a failed one, but a cancelled
     * payment cannot be settled at the gym or in the portal, so a member who
     * paid there was still turned away as overdue. It is recorded as
     * failed. One withdrawn because the period was paid another way is left
     * as it is.
     */
    private function failCancelledFirstPayment(Payment $payment): Payment
    {
        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        if ($payment->status !== 'cancelled' || array_key_exists('superseded_by_payment_id', $metadata)) {
            return $payment;
        }

        $payment->forceFill([
            'status' => 'failed',
            'failure_reason' => $payment->failure_reason ?: self::FIRST_PAYMENT_FAILED_REASON,
            'failure_code' => $payment->failure_code ?: 'cancelled',
            'next_retry_at' => null,
        ])->save();

        return $payment;
    }

    /**
     * Give the checkout's first payment the period it pays for: from today
     * to the day before the membership is next due. If it fails, the due
     * date goes back to the start of that period. When the member then pays
     * at the gym or in the portal, the due date moves past it, as for any
     * other unpaid period. Without it, a member who paid at the desk after
     * their first payment failed was still turned away as overdue.
     */
    private function stampFirstPaymentPeriod(Payment $payment, MembershipPlan $plan, mixed $nextBillingDate): Payment
    {
        $updates = [];

        if ($payment->billing_period_start === null) {
            $start = today();
            $next = $nextBillingDate ? Carbon::parse($nextBillingDate)->startOfDay() : null;
            if (!$next instanceof Carbon || $next->lte($start)) {
                $next = $this->resolveNextBillingDate($plan, $start);
            }

            $updates['scheduled_date'] = $payment->scheduled_date ?? $start->toDateString();
            $updates['billing_period_start'] = $start->copy();
            $updates['billing_period_end'] = $next instanceof Carbon && $next->gt($start)
                ? $next->copy()->subDay()->endOfDay()
                : $plan->billingPeriodWindow($start)[1];
        }

        if ($updates !== []) {
            $payment->forceFill($updates)->save();
        }

        return $payment;
    }

    private function catchUpFirstPaymentStatus(Membership $membership, Payment $payment, string $providerPaymentId): void
    {
        try {
            $client = $this->clientFactory->makeForConnection($this->resolveConnection($membership->gym));
            $remote = $client->payments()->get($providerPaymentId);
        } catch (\Throwable) {
            return;
        }

        $status = trim((string) $this->readProviderValue($remote, ['status']));
        if ($status === '') {
            return;
        }

        $metadata = is_array($payment->metadata) ? $payment->metadata : [];
        $metadata['gocardless_status'] = $status;

        if (in_array($status, ['confirmed', 'paid_out'], true)) {
            $payment->forceFill([
                'status' => 'succeeded',
                'processed_at' => now(),
                'metadata' => $metadata,
            ])->save();

            return;
        }

        // Failed, cancelled or refused before the checkout was completed
        // here. That webhook had no row to land on and is not sent again,
        // so without this the payment stayed pending for good and nothing
        // chased it. completeBillingIntent marks the membership unpaid, and
        // the member pays at the gym or from the portal like any unpaid
        // period.
        if (in_array($status, ['failed', 'cancelled', 'customer_approval_denied', 'charged_back'], true)) {
            $payment->forceFill([
                'status' => 'failed',
                'failure_reason' => self::FIRST_PAYMENT_FAILED_REASON,
                'failure_code' => $status,
                'next_retry_at' => null,
                'metadata' => $metadata,
            ])->save();

            return;
        }

        $payment->forceFill(['metadata' => $metadata])->save();
    }

    private function resolveNextBillingDate(MembershipPlan $plan, Carbon $from): ?Carbon
    {
        $interval = $this->subscriptionIntervalCount($plan);

        return match ($this->mapSubscriptionIntervalUnit((string) $plan->billing_period)) {
            'weekly' => $from->copy()->addWeeks($interval),
            // No overflow: a 31 January start is next due 28 February, not
            // 3 March (which also moved every later collection to the 3rd).
            'monthly' => $from->copy()->addMonthsNoOverflow($interval),
            'yearly' => $from->copy()->addYearsNoOverflow($interval),
            'daily' => $from->copy()->addDays($interval),
            default => $plan->duration_days ? $from->copy()->addDays((int) $plan->duration_days) : null,
        };
    }

    /**
     * @param  Carbon|null  $from  the day the membership starts; today when not given
     */
    private function resolveInitialEndDate(MembershipPlan $plan, ?Carbon $from = null): ?Carbon
    {
        if ($this->planSupportsRecurringCollection($plan)) {
            return null;
        }

        $from ??= today();

        return $this->resolveNextBillingDate($plan, $from) ?? ($plan->duration_days ? $from->copy()->addDays((int) $plan->duration_days) : null);
    }

    private function resolveEndDate(Membership $membership, MembershipPlan $plan): ?Carbon
    {
        if ($this->planSupportsRecurringCollection($plan)) {
            return null;
        }

        return $membership->end_date ?? $this->resolveInitialEndDate($plan);
    }

    private function mapSubscriptionIntervalUnit(string $billingPeriod): string
    {
        return match (MembershipPlan::normalizeBillingPeriod($billingPeriod)) {
            'daily' => 'daily',
            'weekly' => 'weekly',
            // GoCardless has no quarterly or six-monthly unit: both are a
            // monthly subscription with a longer interval. Without quarterly
            // here a quarterly plan fell through to per_session, so the member
            // paid once and kept access for ever with nothing collected again.
            'quarterly' => 'monthly',
            'bi_annual' => 'monthly',
            'yearly' => 'yearly',
            'monthly' => 'monthly',
            default => 'per_session',
        };
    }

    private function subscriptionIntervalCount(MembershipPlan $plan): int
    {
        $interval = max(1, (int) ($plan->billing_interval ?: 1));

        return match (MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period)) {
            'bi_annual' => 6 * $interval,
            'quarterly' => 3 * $interval,
            default => $interval,
        };
    }

    private function buildReturnUrl(BillingIntent $intent): string
    {
        return $this->buildHostedReturnUrl($intent, 'success');
    }

    private function buildExitUrl(BillingIntent $intent): string
    {
        return $this->buildHostedReturnUrl($intent, 'exit');
    }

    private function buildHostedReturnUrl(BillingIntent $intent, string $state): string
    {
        $base = $intent->return_host ? $this->normalizeHost($intent->return_host) : rtrim((string) config('app.url'), '/');

        return sprintf('%s/billing/gocardless/return?intent=%s&state=%s', $base, $intent->uuid, $state);
    }

    private function readProviderValue(object|array|null $resource, array $path): mixed
    {
        $value = $resource;

        foreach ($path as $segment) {
            if (is_array($value)) {
                $value = $value[$segment] ?? null;
                continue;
            }

            if (is_object($value)) {
                $value = $value->{$segment} ?? null;
                continue;
            }

            return null;
        }

        return $value;
    }

    private function normalizeHost(string $host): string
    {
        $host = trim($host);
        if ($host === '') {
            throw new RuntimeException('A return host is required for GoCardless billing.');
        }

        if (str_starts_with($host, 'http://') || str_starts_with($host, 'https://')) {
            return rtrim($host, '/');
        }

        return 'https://' . rtrim($host, '/');
    }

    private function toMinorUnit(float $amount): int
    {
        return (int) round($amount * 100);
    }

    private function formatAmount(float|string $amount): string
    {
        return number_format((float) $amount, 2, '.', '');
    }
}
