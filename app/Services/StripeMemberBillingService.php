<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use App\Support\Payments\StripeMinorUnits;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\CardException;
use Stripe\Exception\InvalidRequestException;
use Stripe\StripeClient;

/**
 * Card payments for members on a gym's Stripe connected account: saving a
 * card (Checkout in setup mode), charging a saved card when a membership is
 * due (off-session PaymentIntent), and paying an outstanding amount from the
 * member portal (Checkout in payment mode).
 *
 * Card numbers never touch the app; Stripe Checkout collects them and hands
 * back a payment method id the gym's account can charge later.
 */
class StripeMemberBillingService
{
    public const CHARGE_MODE_OFF_SESSION = 'off_session';

    /**
     * The Stripe account a member's customer and saved card were made on,
     * kept in the billing profile's metadata. Stripe ids only work on the
     * account that made them: once a gym moves to another account, charging
     * the old ones fails with "No such customer" and the member goes past due.
     */
    public const PROFILE_ACCOUNT_KEY = 'stripe_account_id';

    /**
     * Ids from an account the gym no longer uses, moved aside so nothing
     * charges them, and kept so support can find them in the old account.
     */
    public const PROFILE_PREVIOUS_ACCOUNTS_KEY = 'previous_stripe_accounts';

    /**
     * Why ids were set aside, noted on each entry of that history. Ids set
     * aside only because the gym moved account still work on the account
     * they were made on, so they are put back if the gym moves back to it.
     * Ids Stripe said it does not have are never put back.
     */
    public const SET_ASIDE_ACCOUNT_CHANGE = 'account_change';

    public const SET_ASIDE_MISSING_AT_STRIPE = 'missing_at_stripe';

    /**
     * Codes written to the profile's action_reason. They are codes, not
     * text: a screen that shows them needs its own translated wording.
     */
    public const ACCOUNT_CHANGED_REASON = 'stripe_account_changed';

    public const CARD_MISSING_REASON = 'stripe_card_missing';

    /** Subscription statuses that no longer charge anyone. */
    private const ENDED_SUBSCRIPTION_STATUSES = ['cancelled', 'canceled', 'expired', 'finished', 'unpaid', 'incomplete_expired'];

    /**
     * @return array{secret: string, connected_account_id: string, platform_managed: bool}
     */
    public function credentialsForGym(Gym $gym): array
    {
        $connection = GymPaymentConnection::findForGym((int) $gym->id, 'stripe', 'connected', latest: true);
        if (! $connection instanceof GymPaymentConnection) {
            throw new RuntimeException('Stripe is not connected for this gym.');
        }

        $connectedAccountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($connectedAccountId === '') {
            throw new RuntimeException('Stripe is not connected for this gym.');
        }

        $platformManaged = StripeConnectedAccountService::isPlatformManaged($connection);

        $platformSecret = trim((string) config('services.stripe.secret', ''));
        if ($platformSecret !== '') {
            return [
                'secret' => $platformSecret,
                'connected_account_id' => $connectedAccountId,
                'platform_managed' => $platformManaged,
            ];
        }

        $token = trim((string) ($connection->access_token ?? ''));
        if ($token !== '') {
            return [
                'secret' => $token,
                'connected_account_id' => $connectedAccountId,
                'platform_managed' => $platformManaged,
            ];
        }

        throw new RuntimeException('Stripe is not configured for this environment.');
    }

    /**
     * The platform's cut of this payment, in the smallest unit of the charge
     * currency, or null when there is nothing to take. Which accounts carry
     * one is StripeApplicationFeeService's call.
     *
     * @param  array{secret: string, connected_account_id: string, platform_managed: bool}  $credentials
     */
    protected function applicationFeeMinorUnits(array $credentials, float $amount, ?string $currency = null): ?int
    {
        $fees = app(StripeApplicationFeeService::class);

        if (! $fees->appliesToAccount((bool) ($credentials['platform_managed'] ?? false))) {
            return null;
        }

        return $fees->feeMinorForAmount($amount, $currency);
    }

    public function isAvailableForGym(Gym $gym): bool
    {
        try {
            $this->credentialsForGym($gym);
        } catch (RuntimeException) {
            return false;
        }

        return true;
    }

    /**
     * The saved-card profile for this member, if a card is on file.
     */
    public function savedCardProfile(Membership $membership): ?MemberBillingProfile
    {
        if (! MemberBillingProfile::storageReady()) {
            return null;
        }

        $profile = MemberBillingProfile::findForGymMember((int) $membership->gym_id, (int) $membership->user_id, 'stripe');
        if (! $profile || trim((string) data_get($profile->metadata, 'payment_method_id', '')) === '') {
            return null;
        }

        // A card saved on the gym's old Stripe account cannot be charged on
        // the one connected now.
        if ($this->profileIsFromAnotherAccount($profile, $this->connectedAccountIdForGym((int) $membership->gym_id))) {
            return null;
        }

        return $profile;
    }

    /**
     * The Stripe account connected for this gym now, or '' when none is.
     */
    public function connectedAccountIdForGym(int $gymId): string
    {
        $connection = GymPaymentConnection::findForGym($gymId, 'stripe', 'connected', latest: true);

        return trim((string) ($connection?->provider_account_id ?? ''));
    }

    /**
     * The Stripe account a profile's customer and saved card were made on,
     * or '' when the profile is from before that was noted.
     */
    public static function profileAccountId(?MemberBillingProfile $profile): string
    {
        return trim((string) data_get($profile?->metadata, self::PROFILE_ACCOUNT_KEY, ''));
    }

    /**
     * Whether the profile's customer and card were made on an account other
     * than $accountId. A profile with no account noted counts as the current
     * account's, as it always did: skipping it would stop cards that work.
     * When the gym changes account those are marked first (see
     * retireProfilesForAccountChange), and Stripe saying the customer is
     * missing catches any left over.
     */
    public function profileIsFromAnotherAccount(MemberBillingProfile $profile, string $accountId): bool
    {
        $noted = self::profileAccountId($profile);
        $accountId = trim($accountId);

        return $noted !== '' && $accountId !== '' && $noted !== $accountId;
    }

    /**
     * The gym's Stripe account changed. Every member's customer and saved
     * card from before were made on the old account and cannot be charged on
     * the new one, so they are moved aside now, before the nightly run tries,
     * and the member is asked to add a card.
     *
     * A gym can move back: an owner who picked the wrong account in Stripe's
     * account picker reconnects the right one. The customers and cards set
     * aside when the gym left that account still work there, so they are put
     * back, and any card saved on the account it is leaving is set aside.
     *
     * @return int how many profiles were changed
     */
    public function retireProfilesForAccountChange(int $gymId, string $previousAccountId, string $currentAccountId): int
    {
        $previousAccountId = trim($previousAccountId);
        $currentAccountId = trim($currentAccountId);

        // With no old account on file (a gym moving from the old saved keys,
        // say) the customers may well be on the account connected now.
        if ($previousAccountId === '' || $currentAccountId === '' || $previousAccountId === $currentAccountId
            || ! MemberBillingProfile::storageReady()) {
            return 0;
        }

        $setAside = 0;
        $restored = 0;

        MemberBillingProfile::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gymId)
            ->where('provider', 'stripe')
            ->chunkById(200, function ($profiles) use (&$setAside, &$restored, $previousAccountId, $currentAccountId): void {
                foreach ($profiles as $profile) {
                    $noted = self::profileAccountId($profile);
                    $retired = $noted !== $currentAccountId
                        && $this->retireProfileIds($profile, $noted !== '' ? $noted : $previousAccountId, self::SET_ASIDE_ACCOUNT_CHANGE);

                    if ($this->restoreProfileIds($profile, $currentAccountId)) {
                        $restored++;

                        continue;
                    }

                    if ($retired) {
                        $setAside++;
                        $this->askForCardWhereNoneLeft($profile);
                    }
                }
            });

        if ($setAside > 0 || $restored > 0) {
            Log::warning('Gym changed Stripe account: members\' saved cards from the old account were set aside, and cards from this account put back', [
                'gym_id' => $gymId,
                'previous_account' => $previousAccountId,
                'current_account' => $currentAccountId,
                'set_aside' => $setAside,
                'put_back' => $restored,
            ]);
        }

        return $setAside + $restored;
    }

    /**
     * Put back the customer and card set aside when the gym left $accountId,
     * now that it is on that account again. Only when the profile has no
     * customer or card of its own, and only when the latest entry for that
     * account was set aside for the move: a customer or card Stripe said it
     * does not have stays aside. The entry is kept, marked as put back.
     */
    private function restoreProfileIds(MemberBillingProfile $profile, string $accountId): bool
    {
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        if ($accountId === ''
            || trim((string) $profile->provider_customer_id) !== ''
            || trim((string) ($metadata['payment_method_id'] ?? '')) !== '') {
            return false;
        }

        $entries = is_array($metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY] ?? null)
            ? array_values($metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY])
            : [];

        $index = null;
        foreach ($entries as $i => $entry) {
            if (is_array($entry) && trim((string) ($entry['account_id'] ?? '')) === $accountId) {
                $index = $i;
            }
        }

        $entry = $index !== null ? $entries[$index] : null;
        $customerId = trim((string) ($entry['customer_id'] ?? ''));
        if ($entry === null
            || ($entry['reason'] ?? '') !== self::SET_ASIDE_ACCOUNT_CHANGE
            || isset($entry['restored_at'])
            || $customerId === '') {
            return false;
        }

        $paymentMethodId = trim((string) ($entry['payment_method_id'] ?? ''));
        if ($paymentMethodId !== '') {
            $metadata['payment_method_id'] = $paymentMethodId;
            foreach (['card_brand', 'card_last4'] as $key) {
                if (trim((string) ($entry[$key] ?? '')) !== '') {
                    $metadata[$key] = trim((string) $entry[$key]);
                }
            }
        }

        $metadata[self::PROFILE_ACCOUNT_KEY] = $accountId;
        $entries[$index]['restored_at'] = now()->toIso8601String();
        $metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY] = $entries;

        $updates = [
            'provider_customer_id' => $customerId,
            'metadata' => $metadata,
        ];

        // The member has their card again: the prompt this class raised
        // goes. One raised for any other reason stays.
        if ($paymentMethodId !== '' && $profile->action_required
            && in_array((string) $profile->action_reason, [self::ACCOUNT_CHANGED_REASON, self::CARD_MISSING_REASON], true)) {
            $updates['action_required'] = false;
            $updates['action_reason'] = null;
        }

        $profile->forceFill($updates)->save();

        if ($paymentMethodId !== '') {
            $this->clearCardPromptWhereCardIsBack($profile);
        }

        return true;
    }

    /**
     * Whether a subscription on the profile still charges the member at
     * Stripe, so nothing needs charging here.
     */
    private function hasLiveSubscription(MemberBillingProfile $profile): bool
    {
        return trim((string) $profile->provider_subscription_id) !== ''
            && ! in_array(strtolower(trim((string) $profile->subscription_status)), self::ENDED_SUBSCRIPTION_STATUSES, true);
    }

    /**
     * The member's Stripe billing profile when a Stripe subscription still
     * bills them (a recurring plan bought on the gym's website), or null.
     * Such a member is charged by Stripe itself, with or without a card
     * saved on the profile.
     */
    public function liveSubscriptionProfile(int $gymId, int $userId): ?MemberBillingProfile
    {
        if (! MemberBillingProfile::storageReady()) {
            return null;
        }

        $profile = MemberBillingProfile::findForGymMember($gymId, $userId, 'stripe');

        return $profile && $this->hasLiveSubscription($profile) ? $profile : null;
    }

    /**
     * The member's card was set aside and nothing else pays for their
     * renewals: say so on each membership that renews by itself, so the
     * portal and kiosk ask for a card before the due date rather than the
     * member finding out when the renewal fails. A member with a Direct
     * Debit, or a Stripe subscription still billing them, is left alone.
     */
    public function askForCardWhereNoneLeft(MemberBillingProfile $profile): void
    {
        if (trim((string) data_get($profile->metadata, 'payment_method_id', '')) !== '' || $this->hasLiveSubscription($profile)) {
            return;
        }

        $billingState = app(MembershipBillingStateService::class);

        $this->renewingMemberships($profile)->each(function (Membership $membership) use ($billingState): void {
            if (! $membership->needsPaymentMethod() && ! $membership->isPastDue()
                && $billingState->paymentMethodOnFile($membership) === null) {
                $billingState->markPaymentMethodRequired($membership);
            }
        });
    }

    /**
     * The card is back on file: take away the "add a card" state the move
     * away from this account put on the member's memberships.
     */
    private function clearCardPromptWhereCardIsBack(MemberBillingProfile $profile): void
    {
        $billingState = app(MembershipBillingStateService::class);

        $this->renewingMemberships($profile)->each(function (Membership $membership) use ($billingState): void {
            if ($membership->needsPaymentMethod() && $billingState->paymentMethodOnFile($membership) !== null) {
                $billingState->clearPaymentMethodRequired($membership);
            }
        });
    }

    /**
     * @return \Illuminate\Database\Eloquent\Collection<int, Membership>
     */
    private function renewingMemberships(MemberBillingProfile $profile): \Illuminate\Database\Eloquent\Collection
    {
        return Membership::query()
            ->withoutGlobalScopes()
            ->where('gym_id', (int) $profile->gym_id)
            ->where('user_id', (int) $profile->user_id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->where('auto_renew', true)
            ->get();
    }

    /**
     * Stop using a profile's customer and saved card: they belong to a Stripe
     * account the gym no longer uses, so charging them fails, and Checkout
     * refuses the customer too, so the member could not even save a new card.
     * They are kept in the metadata for support, and the member is marked as
     * needing to add a card.
     *
     * A subscription id stays where it is. The subscription may still be
     * charging the member in the old account, and while it looks live the
     * nightly run does not charge them on top of it. Support stops it there
     * and clears it here with members:mark-billing-stopped.
     *
     * @param  string  $reason  SET_ASIDE_ACCOUNT_CHANGE when the ids belong to
     *                          another account and still work there, or
     *                          SET_ASIDE_MISSING_AT_STRIPE when Stripe said
     *                          it does not have them
     * @param  bool  $customerToo  false when the customer stays: the caller
     *                             has just stored one from the current
     *                             account, or Stripe only said the card is
     *                             missing. Only the card is set aside then
     */
    public function retireProfileIds(MemberBillingProfile $profile, ?string $previousAccountId, string $reason, bool $customerToo = true): bool
    {
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $customerId = $customerToo ? trim((string) $profile->provider_customer_id) : '';
        $paymentMethodId = trim((string) ($metadata['payment_method_id'] ?? ''));
        $subscriptionId = $customerToo ? trim((string) $profile->provider_subscription_id) : '';

        $previous = is_array($metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY] ?? null)
            ? array_values($metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY])
            : [];
        $subscriptionToNote = $subscriptionId !== ''
            && $this->hasLiveSubscription($profile)
            && ! collect($previous)->contains(fn (mixed $entry): bool => data_get($entry, 'subscription_id') === $subscriptionId
                && data_get($entry, 'restored_at') === null);

        if ($customerId === '' && $paymentMethodId === '' && ! $subscriptionToNote) {
            return false;
        }

        $previousAccountId = trim((string) $previousAccountId);
        if ($previousAccountId === '') {
            $previousAccountId = self::profileAccountId($profile);
        }

        $previous[] = array_filter([
            'account_id' => $previousAccountId,
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'card_brand' => trim((string) ($metadata['card_brand'] ?? '')),
            'card_last4' => trim((string) ($metadata['card_last4'] ?? '')),
            'subscription_id' => $subscriptionToNote ? $subscriptionId : '',
            'subscription_status' => $subscriptionToNote ? trim((string) $profile->subscription_status) : '',
            'reason' => $reason,
            'set_aside_at' => now()->toIso8601String(),
        ], static fn (string $value): bool => $value !== '');

        // A handful is plenty for support; a gym moving back and forth must
        // not grow the row without end.
        $metadata[self::PROFILE_PREVIOUS_ACCOUNTS_KEY] = array_slice($previous, -5);

        unset($metadata['payment_method_id'], $metadata['card_brand'], $metadata['card_last4'], $metadata['card_saved_at']);

        $updates = ['metadata' => $metadata];

        if ($customerToo) {
            unset($updates['metadata'][self::PROFILE_ACCOUNT_KEY]);
            $updates['provider_customer_id'] = null;
        }

        // No usable card left, unless a subscription from this account was
        // just stored and bills the member itself.
        if ($customerToo || ! $this->hasLiveSubscription($profile)) {
            $updates['action_required'] = true;
            $updates['action_reason'] = $reason === self::SET_ASIDE_ACCOUNT_CHANGE
                ? self::ACCOUNT_CHANGED_REASON
                : self::CARD_MISSING_REASON;
        }

        $profile->forceFill($updates)->save();

        return true;
    }

    /**
     * The website checkout is about to store a customer and subscription
     * made on $accountId. A customer, card or subscription on the profile
     * from another account is set aside first, so support can still find it
     * once the new ones replace it.
     */
    public function setAsideOtherAccountIds(MemberBillingProfile $profile, string $accountId): bool
    {
        if (! $this->profileIsFromAnotherAccount($profile, $accountId)) {
            return false;
        }

        return $this->retireProfileIds($profile, self::profileAccountId($profile), self::SET_ASIDE_ACCOUNT_CHANGE);
    }

    /**
     * Note the account a customer stored outside this class was made on (the
     * website checkout keeps its subscription's customer). A card still on
     * file from an earlier account is set aside: it cannot be charged next
     * to a customer from this one.
     */
    public function noteProfileAccount(MemberBillingProfile $profile, string $accountId): void
    {
        $accountId = trim($accountId);
        $noted = self::profileAccountId($profile);
        if ($accountId === '' || $noted === $accountId) {
            return;
        }

        if ($noted !== '') {
            $this->retireProfileIds($profile, $noted, self::SET_ASIDE_ACCOUNT_CHANGE, customerToo: false);
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata[self::PROFILE_ACCOUNT_KEY] = $accountId;
        $profile->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * Stripe saying the customer or card is not on the gym's account: they
     * were made on another one, or deleted there. A network fault or any
     * other refusal proves nothing about the saved card.
     *
     * A key in the wrong mode gets the same error, with "a similar object
     * exists in live mode" added. The card is fine then, and works again
     * once the key is put right, so that one never counts.
     *
     * @param  array<int, string>  $params
     */
    private function isMissingOnAccount(\Throwable $e, array $params = ['customer', 'payment_method']): bool
    {
        return $e instanceof InvalidRequestException
            && (string) $e->getStripeCode() === 'resource_missing'
            && in_array((string) $e->getStripeParam(), $params, true)
            && ! str_contains(strtolower($e->getMessage()), 'similar object exists in');
    }

    /**
     * Whether Stripe's error names this very id, in the quotes it puts
     * round it: "No such customer: 'cus_123'".
     */
    private static function errorNamesId(\Throwable $e, string $id): bool
    {
        return $id !== '' && str_contains($e->getMessage(), "'".$id."'");
    }

    /**
     * The saved card cannot be used, so the attempt fails as if there were
     * no card at all: the member is asked to add one, and the nightly run
     * tries again once they have.
     */
    private function failForNoUsableCard(Payment $payment): void
    {
        $this->writeUnlessSettled($payment, static function () use ($payment): void {
            $payment->markAsFailed(
                MembershipBillingStateService::REASON_NO_PAYMENT_METHOD,
                MembershipBillingStateService::CODE_NO_PAYMENT_METHOD
            );

            if ($payment->next_retry_at === null) {
                $payment->forceFill(['next_retry_at' => now()->addDay()])->save();
            }
        });
    }

    /**
     * Charge a saved card for a due membership payment. The Payment row must
     * already exist (pending). Returns true when Stripe confirmed the charge.
     * A decline or a card that needs the member present comes back as false
     * with the reason written on the Payment; the caller records the failure.
     */
    public function chargeSavedCard(Membership $membership, Payment $payment, MemberBillingProfile $profile): bool
    {
        $gym = $membership->gym;
        if (! $gym instanceof Gym) {
            $payment->markAsFailed('Gym missing for this membership.', 'GYM_MISSING');

            return false;
        }

        $customerId = trim((string) $profile->provider_customer_id);
        $paymentMethodId = trim((string) data_get($profile->metadata, 'payment_method_id', ''));
        if ($customerId === '' || $paymentMethodId === '') {
            $payment->markAsFailed('No saved card to charge.', 'NO_SAVED_CARD');

            return false;
        }

        try {
            $credentials = $this->credentialsForGym($gym);

            // Saved on the gym's old Stripe account: Stripe would only answer
            // "No such customer", and every retry would fail the same way.
            if ($this->profileIsFromAnotherAccount($profile, $credentials['connected_account_id'])) {
                $this->retireProfileIds($profile, self::profileAccountId($profile), self::SET_ASIDE_ACCOUNT_CHANGE);
                $this->failForNoUsableCard($payment);

                return $payment->status === 'succeeded';
            }

            $client = $this->client($credentials['secret']);

            // Whole yen or won, not hundredths: see StripeMinorUnits.
            $intentPayload = [
                'amount' => StripeMinorUnits::fromAmount($payment->amount, (string) ($payment->currency ?: 'GBP')),
                'currency' => strtolower((string) ($payment->currency ?: 'GBP')),
                'customer' => $customerId,
                'payment_method' => $paymentMethodId,
                'off_session' => true,
                'confirm' => true,
                'description' => 'Membership - ' . (string) ($membership->membershipPlan?->name ?? 'renewal'),
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'membership_id' => (string) $membership->id,
                    'payment_id' => (string) $payment->id,
                    'payment_uuid' => (string) $payment->uuid,
                    'source' => 'membership_off_session',
                ],
            ];

            $applicationFee = $this->applicationFeeMinorUnits(
                $credentials,
                (float) $payment->amount,
                (string) ($payment->currency ?: 'GBP')
            );
            if ($applicationFee !== null) {
                $intentPayload['application_fee_amount'] = $applicationFee;
            }

            $intent = $client->paymentIntents->create($intentPayload, [
                'stripe_account' => $credentials['connected_account_id'],
                'idempotency_key' => 'membership-charge:' . $payment->uuid,
            ]);

            $status = (string) ($intent->status ?? '');
            $intentId = (string) ($intent->id ?? '');

            if ($status === 'succeeded') {
                $this->rememberCardDetails($profile, $intent, $credentials['connected_account_id']);
                $written = $this->writeUnlessSettled(
                    $payment,
                    static fn () => $payment->markAsSuccessful($intentId !== '' ? $intentId : null)
                );

                if (! $written && $payment->status !== 'succeeded') {
                    // Withdrawn while the charge was on its way (the member
                    // paid at the desk, say). The money still arrived.
                    Log::warning('Stripe took a saved-card payment for an attempt withdrawn while it was being charged; the member may have paid twice for this period', [
                        'membership_id' => $membership->id,
                        'payment_id' => $payment->id,
                        'status' => $payment->status,
                        'payment_intent' => $intentId,
                    ]);
                }

                return $payment->status === 'succeeded';
            }

            if ($status === 'processing') {
                // Rare for cards, but honest: leave it pending; a webhook or
                // the next sweep settles it.
                $this->writeUnlessSettled($payment, static fn () => $payment->forceFill([
                    'status' => 'processing',
                    'provider_payment_id' => $intentId !== '' ? $intentId : $payment->provider_payment_id,
                ])->save());

                return $payment->status === 'succeeded';
            }

            $message = $status === 'requires_action'
                ? 'Your bank asked for extra confirmation, which cannot happen without you present.'
                : 'Card payment was not completed (' . ($status !== '' ? $status : 'unknown') . ').';

            $this->writeUnlessSettled($payment, static function () use ($payment, $intentId, $message, $status): void {
                if ($intentId !== '') {
                    $payment->forceFill(['provider_payment_id' => $intentId])->save();
                }
                $payment->markAsFailed($message, $status !== '' ? strtoupper($status) : 'STRIPE_INCOMPLETE');
            });

            return $payment->status === 'succeeded';
        } catch (CardException $e) {
            $error = $e->getError();
            $intentId = (string) ($error?->payment_intent?->id ?? '');
            $this->writeUnlessSettled($payment, function () use ($payment, $intentId, $error, $e): void {
                if ($intentId !== '') {
                    $payment->forceFill(['provider_payment_id' => $intentId])->save();
                }
                $payment->markAsFailed(
                    $this->declineMessage((string) ($error?->decline_code ?? ''), (string) ($error?->message ?? $e->getMessage())),
                    (string) ($error?->code ?? 'card_declined')
                );
            });

            return $payment->status === 'succeeded';
        } catch (\Throwable $e) {
            // Only when Stripe names the very customer or card on file: an
            // error about anything else says nothing about the saved card.
            $missingCustomer = $e instanceof InvalidRequestException && (string) $e->getStripeParam() === 'customer';
            if ($this->isMissingOnAccount($e) && self::errorNamesId($e, $missingCustomer ? $customerId : $paymentMethodId)) {
                // The card or customer is not on the account connected now,
                // most likely saved before the gym changed Stripe account.
                // Set it aside so the member is asked for a card, instead of
                // retrying one that can never be charged here.
                Log::warning('Saved card is not on the gym\'s Stripe account; set aside and the member asked to add a card', [
                    'membership_id' => $membership->id,
                    'payment_id' => $payment->id,
                    'error' => $e->getMessage(),
                ]);

                // The attempt is still written off below when this fails, so
                // the row is never left pending. When only the card is
                // missing, the customer is fine and stays.
                try {
                    $this->retireProfileIds($profile, self::profileAccountId($profile), self::SET_ASIDE_MISSING_AT_STRIPE, customerToo: $missingCustomer);
                } catch (\Throwable $retireError) {
                    Log::warning('Could not set aside a saved card Stripe does not know', [
                        'membership_id' => $membership->id,
                        'error' => $retireError->getMessage(),
                    ]);
                }
                $this->failForNoUsableCard($payment);

                return $payment->status === 'succeeded';
            }

            Log::warning('Stripe off-session membership charge failed', [
                'membership_id' => $membership->id,
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
            $this->writeUnlessSettled(
                $payment,
                static fn () => $payment->markAsFailed('Card payment could not be taken: ' . $e->getMessage(), 'STRIPE_ERROR')
            );

            return $payment->status === 'succeeded';
        }
    }

    /**
     * Write Stripe's answer on the row unless the webhook from the gym's
     * account got there first. Both carry the same charge and can arrive
     * together: without the lock the member was told twice about one
     * payment, or one decline counted twice towards the retry schedule.
     *
     * The row is only written while it is still pending or processing. When
     * it is not, $payment is brought up to what the row says and false is
     * returned.
     */
    private function writeUnlessSettled(Payment $payment, callable $write): bool
    {
        return DB::transaction(function () use ($payment, $write): bool {
            $current = Payment::query()
                ->withoutGlobalScopes()
                ->whereKey($payment->getKey())
                ->lockForUpdate()
                ->first();

            if ($current instanceof Payment && ! in_array((string) $current->status, ['pending', 'processing'], true)) {
                $payment->setRawAttributes($current->getAttributes(), true);

                return false;
            }

            $write();

            return true;
        });
    }

    /**
     * Start saving a card: a Stripe Checkout session in setup mode on the
     * gym's connected account. Returns the hosted URL to send the member to.
     *
     * @return array{url: string, session_id: string}
     */
    public function createCardSetupSession(Gym $gym, User $member, string $successUrl, string $cancelUrl): array
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $options = ['stripe_account' => $credentials['connected_account_id']];

        $session = $this->createMemberCheckoutSession($client, $options, $gym, $member, static fn (string $customerId): array => [
            'mode' => 'setup',
            'payment_method_types' => ['card'],
            'customer' => $customerId,
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'member_id' => (string) $member->id,
                'source' => 'member_portal_card_setup',
            ],
        ]);

        return [
            'url' => (string) ($session->url ?? ''),
            'session_id' => (string) ($session->id ?? ''),
        ];
    }

    /**
     * The member came back from a setup-mode Checkout: read the payment
     * method Stripe attached and store it as the member's saved card.
     */
    public function completeCardSetup(Gym $gym, User $member, string $sessionId): MemberBillingProfile
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $options = ['stripe_account' => $credentials['connected_account_id']];

        $session = $client->checkout->sessions->retrieve($sessionId, ['expand' => ['setup_intent.payment_method']], $options);

        if ((string) ($session->mode ?? '') !== 'setup') {
            throw new RuntimeException('That checkout was not a card setup.');
        }

        if ((int) data_get($session, 'metadata.member_id', 0) !== (int) $member->id
            || (int) data_get($session, 'metadata.gym_id', 0) !== (int) $gym->id) {
            throw new RuntimeException('That checkout does not belong to this member.');
        }

        $setupIntent = $session->setup_intent;
        if (is_string($setupIntent)) {
            $setupIntent = $client->setupIntents->retrieve($setupIntent, ['expand' => ['payment_method']], $options);
        }

        if ((string) ($setupIntent->status ?? '') !== 'succeeded') {
            throw new RuntimeException('The card was not saved. Please try again.');
        }

        $paymentMethod = $setupIntent->payment_method;
        $paymentMethodId = is_object($paymentMethod) ? (string) ($paymentMethod->id ?? '') : (string) $paymentMethod;
        if ($paymentMethodId === '') {
            throw new RuntimeException('Stripe did not return a saved card.');
        }

        $customerId = (string) ($session->customer ?? ($setupIntent->customer ?? ''));

        $profile = $this->storeSavedCard($gym, $member, $customerId, $paymentMethodId, is_object($paymentMethod) ? $paymentMethod : null, $credentials['connected_account_id']);
        $this->useCardForLiveSubscription($client, $options, $profile, $paymentMethodId);

        return $profile;
    }

    /**
     * A member billed by a Stripe subscription is charged with the card the
     * subscription holds, not the one on their billing profile. Saving a new
     * card only on the profile left every renewal on the old, often expired,
     * card: it kept failing and the member was stopped at the door. So the
     * subscription, and the customer's card for invoices, move to the new card.
     *
     * The card is saved either way. A Stripe error here is logged and
     * reported for support to fix by hand; it does not undo the save.
     *
     * @param  array<string, mixed>  $options
     */
    private function useCardForLiveSubscription(StripeClient $client, array $options, MemberBillingProfile $profile, string $paymentMethodId): void
    {
        if ($paymentMethodId === '' || ! $this->hasLiveSubscription($profile)) {
            return;
        }

        $subscriptionId = trim((string) $profile->provider_subscription_id);
        $customerId = trim((string) $profile->provider_customer_id);

        try {
            $client->subscriptions->update($subscriptionId, [
                'default_payment_method' => $paymentMethodId,
            ], $options);

            if ($customerId !== '') {
                $client->customers->update($customerId, [
                    'invoice_settings' => ['default_payment_method' => $paymentMethodId],
                ], $options);
            }
        } catch (\Throwable $e) {
            Log::warning('A card saved in the member portal could not be set on the member\'s Stripe subscription; renewals may still use the old card', [
                'gym_id' => $profile->gym_id,
                'user_id' => $profile->user_id,
                'subscription_id' => $subscriptionId,
                'error' => $e->getMessage(),
            ]);
            report($e);
        }
    }

    /**
     * Pay an outstanding membership amount now, with the member present, via
     * Checkout in payment mode. Saves the card for next time too.
     *
     * @return array{url: string, session_id: string}
     */
    public function createPayNowSession(Membership $membership, float $amount, string $currency, string $successUrl, string $cancelUrl, bool $saveCard = false): array
    {
        $gym = $membership->gym;
        $member = $membership->user;
        if (! $gym instanceof Gym || ! $member instanceof User) {
            throw new RuntimeException('Membership is missing its gym or member.');
        }

        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $options = ['stripe_account' => $credentials['connected_account_id']];

        $planName = (string) ($membership->membershipPlan?->name ?? 'Membership');

        $session = $this->createMemberCheckoutSession($client, $options, $gym, $member, fn (string $customerId): array => [
            'mode' => 'payment',
            'payment_method_types' => ['card'],
            'customer' => $customerId,
            'payment_intent_data' => array_filter([
                // Only kept for later charges when the member ticked the box.
                'setup_future_usage' => $saveCard ? 'off_session' : null,
                'application_fee_amount' => $this->applicationFeeMinorUnits($credentials, $amount, $currency),
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'membership_id' => (string) $membership->id,
                    'source' => 'member_portal_pay_now',
                ],
            ]),
            'line_items' => [[
                'price_data' => [
                    'currency' => strtolower($currency),
                    'product_data' => ['name' => 'Membership payment - ' . $planName],
                    'unit_amount' => StripeMinorUnits::fromAmount($amount, $currency),
                ],
                'quantity' => 1,
            ]],
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'member_id' => (string) $member->id,
                'membership_id' => (string) $membership->id,
                'source' => 'member_portal_pay_now',
                'save_card' => $saveCard ? '1' : '0',
            ],
            'success_url' => $successUrl,
            'cancel_url' => $cancelUrl,
        ]);

        return [
            'url' => (string) ($session->url ?? ''),
            'session_id' => (string) ($session->id ?? ''),
        ];
    }

    /**
     * A Checkout session for the member's Stripe customer. When Stripe says
     * that customer is not on the gym's account (made on an account the gym
     * used before accounts were noted on profiles), it is set aside and the
     * session is made once more for a new customer. Before, the member was
     * refused every time and could neither pay nor save a card.
     *
     * @param  array<string, mixed>  $options
     * @param  callable(string): array<string, mixed>  $payload
     */
    private function createMemberCheckoutSession(StripeClient $client, array $options, Gym $gym, User $member, callable $payload): object
    {
        $customerId = $this->ensureCustomer($client, $options, $gym, $member);

        try {
            return $client->checkout->sessions->create($payload($customerId), $options);
        } catch (InvalidRequestException $e) {
            $profile = $this->isMissingOnAccount($e, ['customer']) && self::errorNamesId($e, $customerId)
                && MemberBillingProfile::storageReady()
                ? MemberBillingProfile::findForGymMember((int) $gym->id, (int) $member->id, 'stripe')
                : null;

            if (! $profile || trim((string) $profile->provider_customer_id) !== $customerId) {
                throw $e;
            }

            Log::warning('Member\'s Stripe customer is not on the gym\'s account; set aside and a new one made', [
                'gym_id' => $gym->id,
                'member_id' => $member->id,
                'error' => $e->getMessage(),
            ]);
            $this->retireProfileIds($profile, null, self::SET_ASIDE_MISSING_AT_STRIPE);

            return $client->checkout->sessions->create($payload($this->ensureCustomer($client, $options, $gym, $member)), $options);
        }
    }

    /**
     * Verify a payment-mode Checkout the member just came back from.
     *
     * @return array{session_id: string, payment_intent_id: string, customer_id: string, payment_method_id: string, amount: float, currency: string, membership_id: int}
     */
    public function verifyPayNowSession(Gym $gym, User $member, string $sessionId): array
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $options = ['stripe_account' => $credentials['connected_account_id']];

        $session = $client->checkout->sessions->retrieve($sessionId, ['expand' => ['payment_intent.payment_method']], $options);

        if ((string) ($session->mode ?? '') !== 'payment') {
            throw new RuntimeException('That checkout was not a payment.');
        }

        if ((int) data_get($session, 'metadata.member_id', 0) !== (int) $member->id
            || (int) data_get($session, 'metadata.gym_id', 0) !== (int) $gym->id) {
            throw new RuntimeException('That checkout does not belong to this member.');
        }

        if ((string) ($session->payment_status ?? '') !== 'paid') {
            throw new RuntimeException('The payment has not completed yet.');
        }

        $paymentIntent = $session->payment_intent;
        $paymentIntentId = is_object($paymentIntent) ? (string) ($paymentIntent->id ?? '') : (string) $paymentIntent;
        $paymentMethod = is_object($paymentIntent) ? ($paymentIntent->payment_method ?? null) : null;
        $paymentMethodId = is_object($paymentMethod) ? (string) ($paymentMethod->id ?? '') : (string) ($paymentMethod ?? '');
        $customerId = (string) ($session->customer ?? '');

        $saveCard = (string) data_get($session, 'metadata.save_card', '0') === '1';
        if ($saveCard && $customerId !== '' && $paymentMethodId !== '') {
            try {
                $profile = $this->storeSavedCard($gym, $member, $customerId, $paymentMethodId, is_object($paymentMethod) ? $paymentMethod : null, $credentials['connected_account_id']);
                // Otherwise the next period fails on the old card again.
                $this->useCardForLiveSubscription($client, $options, $profile, $paymentMethodId);
            } catch (\Throwable $e) {
                Log::info('Could not save the card used for a pay-now checkout', [
                    'member_id' => $member->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return [
            'session_id' => (string) ($session->id ?? $sessionId),
            'payment_intent_id' => $paymentIntentId,
            'customer_id' => $customerId,
            'payment_method_id' => $paymentMethodId,
            'amount' => StripeMinorUnits::toAmount($session->amount_total ?? 0, (string) ($session->currency ?? 'GBP')),
            'currency' => strtoupper((string) ($session->currency ?? 'GBP')),
            'membership_id' => (int) data_get($session, 'metadata.membership_id', 0),
        ];
    }

    /**
     * Stop a Stripe subscription that was set up for this member (for
     * example when a contract with an "end" rule reaches its term).
     */
    public function cancelSubscription(Gym $gym, string $subscriptionId): void
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);

        $client->subscriptions->cancel($subscriptionId, [], [
            'stripe_account' => $credentials['connected_account_id'],
        ]);
    }

    /**
     * Let a member's Stripe subscription run to the end of the period paid
     * for, then stop: no further invoice is raised. For a contract that ends
     * at its term, once its last period is paid.
     */
    public function cancelSubscriptionAtPeriodEnd(Gym $gym, string $subscriptionId): void
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);

        $client->subscriptions->update($subscriptionId, ['cancel_at_period_end' => true], [
            'stripe_account' => $credentials['connected_account_id'],
        ]);
    }

    /**
     * Stop Stripe chasing a subscription invoice the member has already paid
     * another way. Only open invoices can be voided; anything else is left.
     */
    public function voidOpenInvoice(Gym $gym, string $invoiceId): void
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $options = ['stripe_account' => $credentials['connected_account_id']];

        $invoice = $client->invoices->retrieve($invoiceId, [], $options);
        if ((string) ($invoice->status ?? '') === 'open') {
            $client->invoices->voidInvoice($invoiceId, [], $options);
        }
    }

    /**
     * Read back an off-session charge we started, for the reconciliation the
     * connect webhook does when the answer never reached us.
     */
    public function retrievePaymentIntent(Gym $gym, string $paymentIntentId): object
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);

        return $client->paymentIntents->retrieve($paymentIntentId, [], [
            'stripe_account' => $credentials['connected_account_id'],
        ]);
    }

    /**
     * Read a Stripe object on the gym's connected account, for the card and
     * auto-renewal details the membership page shows. Nothing is changed.
     *
     * @param  'subscriptions'|'paymentMethods'|'customers'|'paymentIntents'|'invoices'|'checkout.sessions'  $resource
     * @param  array<int, string>  $expand
     */
    public function retrieveForDisplay(Gym $gym, string $resource, string $id, array $expand = []): object
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);
        $service = $resource === 'checkout.sessions' ? $client->checkout->sessions : $client->{$resource};

        return $service->retrieve($id, $expand === [] ? [] : ['expand' => $expand], [
            'stripe_account' => $credentials['connected_account_id'],
        ]);
    }

    /**
     * Checkout sessions made on the gym's account since $since (a Unix
     * time), newest first, for support's reports. Nothing is changed.
     *
     * @return array<int, object>
     */
    public function recentCheckoutSessions(Gym $gym, int $since, int $max = 1000): array
    {
        $credentials = $this->credentialsForGym($gym);
        $client = $this->client($credentials['secret']);

        $page = $client->checkout->sessions->all(
            ['created' => ['gte' => $since], 'limit' => 100],
            ['stripe_account' => $credentials['connected_account_id']]
        );

        $sessions = [];
        foreach ($page->autoPagingIterator() as $session) {
            $sessions[] = $session;
            if (count($sessions) >= $max) {
                break;
            }
        }

        return $sessions;
    }

    protected function client(string $secret): StripeClient
    {
        return new StripeClient($secret);
    }

    /**
     * @param array<string, mixed> $options
     */
    protected function ensureCustomer(StripeClient $client, array $options, Gym $gym, User $member): string
    {
        $accountId = trim((string) ($options['stripe_account'] ?? ''));
        $existing = MemberBillingProfile::storageReady()
            ? MemberBillingProfile::findForGymMember((int) $gym->id, (int) $member->id, 'stripe')
            : null;

        // A customer made on the gym's old Stripe account does not exist on
        // this one, and Checkout refuses it: the member could not save a new
        // card or pay at all. Set it aside and make one here.
        if ($existing && $this->profileIsFromAnotherAccount($existing, $accountId)) {
            $this->retireProfileIds($existing, self::profileAccountId($existing), self::SET_ASIDE_ACCOUNT_CHANGE);
        }

        $customerId = trim((string) ($existing?->provider_customer_id ?? ''));
        if ($customerId !== '') {
            return $customerId;
        }

        $customer = $client->customers->create([
            'email' => $member->email,
            'name' => trim((string) ($member->name ?? trim($member->first_name . ' ' . $member->last_name))),
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'member_id' => (string) $member->id,
            ],
        ], $options);

        $customerId = (string) ($customer->id ?? '');

        if ($customerId !== '' && MemberBillingProfile::storageReady()) {
            $profile = MemberBillingProfile::query()->firstOrNew(
                ['gym_id' => (int) $gym->id, 'user_id' => (int) $member->id, 'provider' => 'stripe']
            );
            $metadata = is_array($profile->metadata) ? $profile->metadata : [];
            if ($accountId !== '') {
                $metadata[self::PROFILE_ACCOUNT_KEY] = $accountId;
            }

            $profile->forceFill([
                'payment_mode' => 'card',
                'provider_customer_id' => $customerId,
                'metadata' => $metadata,
            ])->save();
        }

        return $customerId;
    }

    /**
     * A card the member paid with at the kiosk or website, kept for the
     * membership's automatic renewals (the plan says it renews by itself).
     */
    public function rememberCard(Gym $gym, User $member, string $customerId, string $paymentMethodId, ?string $brand = null, ?string $last4 = null): MemberBillingProfile
    {
        $details = (object) ['card' => (object) ['brand' => (string) $brand, 'last4' => (string) $last4]];

        return $this->storeSavedCard($gym, $member, $customerId, $paymentMethodId, $details);
    }

    protected function storeSavedCard(Gym $gym, User $member, string $customerId, string $paymentMethodId, ?object $paymentMethod, ?string $accountId = null): MemberBillingProfile
    {
        MemberBillingProfile::requireStorage();

        // The card was saved through the account connected now.
        $accountId = trim((string) ($accountId ?? $this->connectedAccountIdForGym((int) $gym->id)));

        $profile = MemberBillingProfile::query()->firstOrNew([
            'gym_id' => (int) $gym->id,
            'user_id' => (int) $member->id,
            'provider' => 'stripe',
        ]);

        // A customer from the gym's old account is not kept next to a card
        // from this one; it is set aside for support first.
        if ($profile->exists && $this->profileIsFromAnotherAccount($profile, $accountId)) {
            $this->retireProfileIds($profile, self::profileAccountId($profile), self::SET_ASIDE_ACCOUNT_CHANGE);
        }

        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $metadata['payment_method_id'] = $paymentMethodId;
        $metadata['card_brand'] = (string) data_get($paymentMethod, 'card.brand', $metadata['card_brand'] ?? '');
        $metadata['card_last4'] = (string) data_get($paymentMethod, 'card.last4', $metadata['card_last4'] ?? '');
        $metadata['card_saved_at'] = now()->toIso8601String();
        if ($accountId !== '') {
            $metadata[self::PROFILE_ACCOUNT_KEY] = $accountId;
        }

        $profile->forceFill([
            'payment_mode' => 'card',
            'provider_customer_id' => $customerId !== '' ? $customerId : $profile->provider_customer_id,
            'action_required' => false,
            'action_reason' => null,
            'metadata' => $metadata,
        ])->save();

        return $profile;
    }

    private function rememberCardDetails(MemberBillingProfile $profile, object $intent, string $accountId = ''): void
    {
        $charges = data_get($intent, 'charges.data', []);
        $card = is_array($charges) && isset($charges[0]) ? data_get($charges[0], 'payment_method_details.card') : null;
        $metadata = is_array($profile->metadata) ? $profile->metadata : [];
        $changed = false;

        // The charge went through, so the card is on this account: note it,
        // so a later change of account can tell this card apart.
        if (trim($accountId) !== '' && self::profileAccountId($profile) === '') {
            $metadata[self::PROFILE_ACCOUNT_KEY] = trim($accountId);
            $changed = true;
        }

        if ($card) {
            $metadata['card_brand'] = (string) data_get($card, 'brand', $metadata['card_brand'] ?? '');
            $metadata['card_last4'] = (string) data_get($card, 'last4', $metadata['card_last4'] ?? '');
            $changed = true;
        }

        if ($changed) {
            $profile->forceFill(['metadata' => $metadata])->saveQuietly();
        }
    }

    private function declineMessage(string $declineCode, string $fallback): string
    {
        return match ($declineCode) {
            'insufficient_funds' => 'The card had insufficient funds.',
            'expired_card' => 'The card has expired.',
            'lost_card', 'stolen_card' => 'The card was reported lost or stolen.',
            'authentication_required' => 'Your bank asked for extra confirmation, which cannot happen without you present.',
            'do_not_honor', 'generic_decline', 'card_declined' => 'The card was declined.',
            default => trim($fallback) !== '' ? trim($fallback) : 'The card was declined.',
        };
    }
}
