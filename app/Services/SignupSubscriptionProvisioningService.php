<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Support\Carbon;
use Stripe\Checkout\Session as StripeCheckoutSession;
use Stripe\Customer as StripeCustomer;
use Stripe\PaymentIntent as StripePaymentIntent;
use Stripe\PaymentMethod as StripePaymentMethod;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;

class SignupSubscriptionProvisioningService
{
    public function __construct(
        private readonly StripeBillingConfigService $stripeBillingConfig,
        private readonly PackageAddonBillingService $packageAddonBilling,
    ) {}

    /**
     * @return array{success: bool, billing_skipped?: bool, message?: string, error?: string, subscription_id?: string}
     */
    public function ensureForPaidSignup(
        Gym $gym,
        ?User $owner = null,
        ?GymPackage $package = null,
        bool $activateSelectedAddons = true,
    ): array {
        // An admin skipped this gym's billing, so no subscription is started
        // for it — creating one here would charge a gym that was put live on
        // the understanding that it pays nothing yet.
        if ($gym->isBillingSkipped()) {
            return [
                'success' => false,
                'billing_skipped' => true,
                'message' => 'Billing is paused for this gym, so there is no subscription to charge.',
            ];
        }

        $trialEndsAt = $gym->paidSignupTrialEndsAt();
        if (! $trialEndsAt instanceof Carbon || ! $trialEndsAt->isFuture()) {
            return [
                'success' => false,
                'message' => 'The launch trial is not active for this gym.',
            ];
        }

        $package ??= $gym->effectiveGymPackage();
        if (! $package instanceof GymPackage) {
            return [
                'success' => false,
                'message' => 'Selected package could not be resolved for recurring billing.',
            ];
        }

        $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($subscriptionId === '') {
            $subscription = $this->createSubscription($gym, $owner, $package, $trialEndsAt);
            if (! ($subscription['success'] ?? false)) {
                return $subscription;
            }

            $subscriptionId = (string) ($subscription['subscription_id'] ?? '');
            $freshGym = $gym->fresh();
            if ($freshGym instanceof Gym) {
                $gym = $freshGym;
            }
        }

        if ($activateSelectedAddons) {
            $addonActivation = $this->activateSelectedAddons($gym->fresh() ?? $gym);
            if (! ($addonActivation['success'] ?? false)) {
                return $addonActivation;
            }
        }

        return [
            'success' => true,
            'subscription_id' => $subscriptionId,
        ];
    }

    /**
     * @return array{success: bool, message?: string, error?: string, subscription_id?: string}
     */
    public function alignExistingSignupSubscriptionPackage(Gym $gym): array
    {
        $subscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($subscriptionId === '') {
            return ['success' => true];
        }

        $trialEndsAt = $gym->paidSignupTrialEndsAt();
        if (! $trialEndsAt instanceof Carbon || ! $trialEndsAt->isFuture()) {
            return [
                'success' => true,
                'subscription_id' => $subscriptionId,
            ];
        }

        $package = $gym->effectiveGymPackage();
        if (! $package instanceof GymPackage) {
            return [
                'success' => false,
                'message' => 'Selected package could not be resolved for recurring billing.',
            ];
        }

        $stripePriceId = $this->packageStripePriceIdForGym($gym, $package) ?: $this->storedSignupSubscriptionPriceId($gym);
        if ($stripePriceId === '') {
            return [
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ];
        }

        $stripeConfig = $this->stripeBillingConfig->resolveConfig();
        if (! (bool) ($stripeConfig['billing_enabled'] ?? false) || trim((string) ($stripeConfig['secret'] ?? '')) === '') {
            return [
                'success' => false,
                'message' => 'Stripe billing is not configured for recurring subscriptions yet.',
            ];
        }

        Stripe::setApiKey(trim((string) $stripeConfig['secret']));

        try {
            $subscription = StripeSubscription::retrieve($subscriptionId, [
                'expand' => ['items'],
            ]);

            $subscription = $this->repairRecoveredSubscriptionBasePackage($gym, $package, $subscription, $stripePriceId);
        } catch (\Throwable $e) {
            \Log::error('Existing signup Stripe subscription could not be aligned with current package', [
                'gym_id' => $gym->id,
                'subscription_id' => $subscriptionId,
                'price_id' => $stripePriceId,
                'package_id' => $package->id,
                'message' => $e->getMessage(),
            ]);

            return [
                'success' => false,
                'message' => 'Your Stripe subscription could not be aligned with your current package. Please retry in a moment.',
                'error' => $e->getMessage(),
            ];
        }

        $subscriptionId = $this->persistRecoveredSignupSubscription($gym, $package, $subscription, $trialEndsAt, $stripePriceId);

        return [
            'success' => true,
            'subscription_id' => $subscriptionId,
        ];
    }

    /**
     * @return array{success: bool, message?: string, error?: string, subscription_id?: string}
     */
    private function createSubscription(Gym $gym, ?User $owner, GymPackage $package, Carbon $trialEndsAt): array
    {
        $stripeCustomerId = trim((string) ($gym->stripe_customer_id ?? ''));
        $stripePaymentMethodId = $this->paymentMethodId($gym, $owner);
        $stripePriceId = $this->packageStripePriceIdForGym($gym, $package);

        $stripeConfig = $this->stripeBillingConfig->resolveConfig();
        if (! (bool) ($stripeConfig['billing_enabled'] ?? false) || trim((string) ($stripeConfig['secret'] ?? '')) === '') {
            return [
                'success' => false,
                'message' => 'Stripe billing is not configured for recurring subscriptions yet.',
            ];
        }

        Stripe::setApiKey(trim((string) $stripeConfig['secret']));

        [$stripeCustomerId, $stripePaymentMethodId] = $this->resolveSignupBillingIdentifiers(
            $gym,
            $stripeCustomerId,
            $stripePaymentMethodId
        );
        $stripePriceId = $stripePriceId !== '' ? $stripePriceId : $this->storedSignupSubscriptionPriceId($gym);

        if ($stripeCustomerId !== '') {
            try {
                $existingSubscription = $this->recoverExistingSignupSubscription($gym, $package, $stripeCustomerId, $stripePriceId);
            } catch (\Throwable $e) {
                \Log::error('Recovered signup Stripe subscription could not be aligned with current package', [
                    'gym_id' => $gym->id,
                    'customer_id' => $stripeCustomerId,
                    'price_id' => $stripePriceId,
                    'package_id' => $package->id,
                    'message' => $e->getMessage(),
                ]);

                return [
                    'success' => false,
                    'message' => 'Your Stripe subscription could not be aligned with your current package. Please retry in a moment.',
                    'error' => $e->getMessage(),
                ];
            }

            if ($existingSubscription !== null) {
                $this->persistRecoveredBillingIdentifiers($gym, $owner, $stripeCustomerId, $stripePaymentMethodId);
                $subscriptionId = $this->persistRecoveredSignupSubscription($gym, $package, $existingSubscription, $trialEndsAt, $stripePriceId);

                return [
                    'success' => true,
                    'subscription_id' => $subscriptionId,
                ];
            }
        }

        if ($stripePaymentMethodId === '' && $stripeCustomerId !== '') {
            $stripePaymentMethodId = $this->resolveStripeCustomerDefaultPaymentMethod($gym, $stripeCustomerId);
        }

        if ($stripePaymentMethodId === '' && $stripeCustomerId !== '') {
            $stripePaymentMethodId = $this->resolveStripeCustomerAttachedPaymentMethod($gym, $stripeCustomerId);
        }

        if ($stripePriceId === '') {
            return [
                'success' => false,
                'message' => 'Selected package is missing Stripe recurring price configuration.',
            ];
        }

        if ($stripeCustomerId === '' || $stripePaymentMethodId === '') {
            return [
                'success' => false,
                'message' => 'Recurring billing could not be prepared because customer/payment method details are missing.',
            ];
        }

        $this->persistRecoveredBillingIdentifiers($gym, $owner, $stripeCustomerId, $stripePaymentMethodId);

        $subscriptionPayload = [
            'customer' => $stripeCustomerId,
            'default_payment_method' => $stripePaymentMethodId,
            'items' => [[
                'price' => $stripePriceId,
            ]],
            'trial_end' => $trialEndsAt->getTimestamp(),
            'metadata' => [
                'flow' => 'gym_owner_registration_recovery',
                'gym_id' => (string) $gym->id,
                // The same on every node, so Stripe's webhook finds this gym after a move.
                'gym_uuid' => (string) $gym->uuid,
                'package_id' => (string) $package->id,
            ],
        ];

        try {
            $this->prepareStripePaymentMethodForSubscription($stripeCustomerId, $stripePaymentMethodId);

            $subscription = StripeSubscription::create($subscriptionPayload);
        } catch (\Throwable $e) {
            $replacementPaymentMethodId = $this->recoverStripeCustomerPaymentMethodForRetry(
                $gym,
                $stripeCustomerId,
                $stripePaymentMethodId
            );

            if ($replacementPaymentMethodId !== '') {
                try {
                    $this->persistRecoveredBillingIdentifiers($gym, $owner, $stripeCustomerId, $replacementPaymentMethodId, true);
                    $this->prepareStripePaymentMethodForSubscription($stripeCustomerId, $replacementPaymentMethodId);

                    $subscriptionPayload['default_payment_method'] = $replacementPaymentMethodId;
                    $subscription = StripeSubscription::create($subscriptionPayload);
                    $stripePaymentMethodId = $replacementPaymentMethodId;
                } catch (\Throwable $retryException) {
                    $this->logStripeSubscriptionCreationFailure(
                        $gym,
                        $stripeCustomerId,
                        $replacementPaymentMethodId,
                        $stripePriceId,
                        $retryException,
                        $e
                    );

                    return [
                        'success' => false,
                        'message' => $this->recurringBillingPreparationFailureMessage($retryException),
                        'error' => $retryException->getMessage(),
                    ];
                }
            } else {
                $this->logStripeSubscriptionCreationFailure(
                    $gym,
                    $stripeCustomerId,
                    $stripePaymentMethodId,
                    $stripePriceId,
                    $e
                );

                return [
                    'success' => false,
                    'message' => $this->recurringBillingPreparationFailureMessage($e),
                    'error' => $e->getMessage(),
                ];
            }
        }

        if (! isset($subscription)) {
            \Log::error('Failed to create missing signup Stripe subscription', [
                'gym_id' => $gym->id,
                'customer_id' => $stripeCustomerId,
                'payment_method_id' => $stripePaymentMethodId,
                'price_id' => $stripePriceId,
                'message' => 'Stripe did not return a subscription object.',
            ]);

            return [
                'success' => false,
                'message' => 'Stripe did not return a subscription ID.',
            ];
        }

        $subscriptionId = trim((string) ($subscription->id ?? ''));
        if ($subscriptionId === '') {
            return [
                'success' => false,
                'message' => 'Stripe did not return a subscription ID.',
            ];
        }

        $resolvedTrialEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription) ?? $trialEndsAt;

        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.subscription_provisioned_at', now()->toIso8601String());
        data_set($settings, 'onboarding.subscription_id', $subscriptionId);
        data_set($settings, 'onboarding.subscription_status', (string) ($subscription->status ?? 'trialing'));
        data_set($settings, 'onboarding.subscription_price_id', $stripePriceId);

        $gym->forceFill([
            'stripe_subscription_id' => $subscriptionId,
            'subscription_status' => $this->mapStripeSubscriptionStatus((string) ($subscription->status ?? 'trialing')),
            'trial_ends_at' => $resolvedTrialEndsAt,
            'subscription_ends_at' => $resolvedTrialEndsAt,
            'settings' => $settings,
        ])->save();

        return [
            'success' => true,
            'subscription_id' => $subscriptionId,
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function resolveSignupBillingIdentifiers(
        Gym $gym,
        string $stripeCustomerId,
        string $stripePaymentMethodId
    ): array {
        $settings = is_array($gym->settings) ? $gym->settings : [];

        $paymentIntentId = trim((string) data_get($settings, 'onboarding.initial_payment.payment_intent_id', ''));
        if ($stripePaymentMethodId === '' && $paymentIntentId !== '') {
            try {
                $paymentIntent = StripePaymentIntent::retrieve($paymentIntentId, [
                    'expand' => ['payment_method'],
                ]);

                $stripeCustomerId = $stripeCustomerId ?: $this->stripeObjectId(data_get($paymentIntent, 'customer'));
                $stripePaymentMethodId = $this->paymentMethodIdFromPaymentIntent($paymentIntent);
            } catch (\Throwable $e) {
                \Log::warning('Unable to recover signup payment method from payment intent', [
                    'gym_id' => $gym->id,
                    'payment_intent_id' => $paymentIntentId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        $checkoutSessionId = trim((string) data_get($settings, 'onboarding.initial_payment.checkout_session_id', ''));
        if (($stripeCustomerId === '' || $stripePaymentMethodId === '') && $checkoutSessionId !== '') {
            try {
                $checkoutSession = StripeCheckoutSession::retrieve($checkoutSessionId, [
                    'expand' => ['payment_intent', 'customer', 'payment_intent.payment_method'],
                ]);

                $stripeCustomerId = $stripeCustomerId ?: $this->stripeObjectId(data_get($checkoutSession, 'customer'));
                $stripePaymentMethodId = $stripePaymentMethodId ?: $this->paymentMethodIdFromPaymentIntent(
                    data_get($checkoutSession, 'payment_intent')
                );

                if ($stripePaymentMethodId === '') {
                    $sessionPaymentIntentId = $this->stripeObjectId(data_get($checkoutSession, 'payment_intent'));
                    if ($sessionPaymentIntentId !== '') {
                        $paymentIntent = StripePaymentIntent::retrieve($sessionPaymentIntentId, [
                            'expand' => ['payment_method'],
                        ]);
                        $stripeCustomerId = $stripeCustomerId ?: $this->stripeObjectId(data_get($paymentIntent, 'customer'));
                        $stripePaymentMethodId = $this->paymentMethodIdFromPaymentIntent($paymentIntent);
                    }
                }
            } catch (\Throwable $e) {
                \Log::warning('Unable to recover signup payment method from checkout session', [
                    'gym_id' => $gym->id,
                    'checkout_session_id' => $checkoutSessionId,
                    'message' => $e->getMessage(),
                ]);
            }
        }

        return [$stripeCustomerId, $stripePaymentMethodId];
    }

    private function resolveStripeCustomerDefaultPaymentMethod(Gym $gym, string $stripeCustomerId): string
    {
        try {
            $stripeCustomer = StripeCustomer::retrieve($stripeCustomerId, [
                'expand' => ['invoice_settings.default_payment_method'],
            ]);

            return $this->stripeObjectId(
                data_get($stripeCustomer, 'invoice_settings.default_payment_method')
            );
        } catch (\Throwable $e) {
            \Log::warning('Unable to recover signup payment method from Stripe customer', [
                'gym_id' => $gym->id,
                'customer_id' => $stripeCustomerId,
                'message' => $e->getMessage(),
            ]);

            return '';
        }
    }

    private function resolveStripeCustomerAttachedPaymentMethod(
        Gym $gym,
        string $stripeCustomerId,
        string $excludedPaymentMethodId = ''
    ): string
    {
        try {
            $paymentMethods = StripePaymentMethod::all([
                'customer' => $stripeCustomerId,
                'type' => 'card',
                'limit' => $excludedPaymentMethodId === '' ? 1 : 5,
            ]);

            foreach ((array) data_get($paymentMethods, 'data', []) as $paymentMethod) {
                $paymentMethodId = $this->stripeObjectId($paymentMethod);
                if ($paymentMethodId !== '' && $paymentMethodId !== $excludedPaymentMethodId) {
                    return $paymentMethodId;
                }
            }

            return '';
        } catch (\Throwable $e) {
            \Log::warning('Unable to recover signup payment method from Stripe customer payment methods', [
                'gym_id' => $gym->id,
                'customer_id' => $stripeCustomerId,
                'message' => $e->getMessage(),
            ]);

            return '';
        }
    }

    private function recoverExistingSignupSubscription(
        Gym $gym,
        GymPackage $package,
        string $stripeCustomerId,
        string $storedStripePriceId = ''
    ): ?object
    {
        try {
            $subscriptions = StripeSubscription::all([
                'customer' => $stripeCustomerId,
                'status' => 'all',
                'limit' => 10,
                'expand' => ['data.items'],
            ]);
        } catch (\Throwable $e) {
            \Log::warning('Unable to recover existing signup Stripe subscription', [
                'gym_id' => $gym->id,
                'customer_id' => $stripeCustomerId,
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        $candidates = array_values(array_filter(
            (array) data_get($subscriptions, 'data', []),
            fn (mixed $subscription): bool => $this->isReusableSignupSubscription($subscription)
        ));

        foreach ($candidates as $subscription) {
            if ((string) data_get($subscription, 'metadata.gym_id', '') === (string) $gym->id) {
                return $this->repairRecoveredSubscriptionBasePackage($gym, $package, $subscription, $storedStripePriceId);
            }
        }

        $stripePriceId = $this->packageStripePriceIdForGym($gym, $package) ?: $storedStripePriceId;
        if ($stripePriceId !== '') {
            foreach ($candidates as $subscription) {
                if ($this->subscriptionContainsPrice($subscription, $stripePriceId)) {
                    return $this->repairRecoveredSubscriptionBasePackage($gym, $package, $subscription, $storedStripePriceId);
                }
            }
        }

        if (count($candidates) === 1) {
            $subscription = $candidates[0];

            return $this->repairRecoveredSubscriptionBasePackage($gym, $package, $subscription, $storedStripePriceId);
        }

        return null;
    }

    private function repairRecoveredSubscriptionBasePackage(
        Gym $gym,
        GymPackage $package,
        mixed $subscription,
        string $storedStripePriceId = ''
    ): object {
        $subscription = is_object($subscription) ? $subscription : (object) $subscription;
        $subscriptionId = $this->stripeObjectId($subscription);
        $targetStripePriceId = $this->packageStripePriceIdForGym($gym, $package) ?: $storedStripePriceId;

        if ($subscriptionId === '' || $targetStripePriceId === '') {
            return $subscription;
        }

        $baseItem = $this->baseSubscriptionItem($subscription);
        if (! is_object($baseItem)) {
            return $subscription;
        }

        $baseItemPriceId = trim((string) data_get($baseItem, 'price.id', data_get($baseItem, 'price', '')));
        if ($baseItemPriceId === '' || $baseItemPriceId === $targetStripePriceId) {
            return $subscription;
        }

        // Already this package in the gym's currency, only on the other
        // billing period. This repair fixes a wrong package; it must never
        // move an owner between monthly and yearly billing.
        $baseItemCurrency = $package->currencyForStripePriceId($baseItemPriceId);
        if ($baseItemCurrency !== null && $baseItemCurrency === strtoupper((string) $gym->resolvedBillingCurrency())) {
            return $subscription;
        }

        $baseItemId = trim((string) data_get($baseItem, 'id', ''));
        if ($baseItemId === '') {
            throw new \RuntimeException('Recovered Stripe subscription has a mismatched package item without an item ID.');
        }

        try {
            $updated = StripeSubscription::update($subscriptionId, [
                'proration_behavior' => 'none',
                'items' => [[
                    'id' => $baseItemId,
                    'price' => $targetStripePriceId,
                ]],
                'metadata' => [
                    'flow' => 'gym_owner_registration_recovery',
                    'gym_id' => (string) $gym->id,
                    'package_id' => (string) $package->id,
                ],
            ]);
        } catch (\Throwable $e) {
            throw new \RuntimeException('Recovered Stripe subscription uses a different package price and could not be corrected.', 0, $e);
        }

        return is_object($updated) ? $updated : (object) $updated;
    }

    private function baseSubscriptionItem(mixed $subscription): ?object
    {
        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            if (trim((string) data_get($item, 'metadata.addon', '')) !== '') {
                continue;
            }

            return is_object($item) ? $item : (object) $item;
        }

        return null;
    }

    private function recoverStripeCustomerPaymentMethodForRetry(
        Gym $gym,
        string $stripeCustomerId,
        string $failedPaymentMethodId
    ): string {
        $defaultPaymentMethodId = $this->resolveStripeCustomerDefaultPaymentMethod($gym, $stripeCustomerId);
        if ($defaultPaymentMethodId !== '' && $defaultPaymentMethodId !== $failedPaymentMethodId) {
            return $defaultPaymentMethodId;
        }

        return $this->resolveStripeCustomerAttachedPaymentMethod($gym, $stripeCustomerId, $failedPaymentMethodId);
    }

    private function isReusableSignupSubscription(mixed $subscription): bool
    {
        return in_array((string) data_get($subscription, 'status', ''), [
            'active',
            'trialing',
            'past_due',
        ], true) && $this->stripeObjectId($subscription) !== '';
    }

    private function subscriptionContainsPrice(mixed $subscription, string $stripePriceId): bool
    {
        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            $itemPriceId = trim((string) data_get($item, 'price.id', data_get($item, 'price', '')));
            if ($itemPriceId === $stripePriceId) {
                return true;
            }
        }

        return false;
    }

    private function persistRecoveredSignupSubscription(
        Gym $gym,
        GymPackage $package,
        object $subscription,
        Carbon $trialEndsAt,
        string $storedStripePriceId = ''
    ): string {
        $subscriptionId = $this->stripeObjectId($subscription);
        if ($subscriptionId === '') {
            return '';
        }

        $resolvedTrialEndsAt = StripeSubscriptionPeriod::currentPeriodEndsAt($subscription) ?? $trialEndsAt;

        // Record the price the subscription is really on, which the repair
        // may have left on the other billing period on purpose.
        $basePrice = data_get($this->baseSubscriptionItem($subscription), 'price');
        $baseItemPriceId = trim((string) (is_string($basePrice) ? $basePrice : data_get($basePrice, 'id', '')));
        $stripePriceId = $baseItemPriceId !== ''
            ? $baseItemPriceId
            : ($this->packageStripePriceIdForGym($gym, $package) ?: $storedStripePriceId);
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.subscription_recovered_at', now()->toIso8601String());
        data_set($settings, 'onboarding.subscription_id', $subscriptionId);
        data_set($settings, 'onboarding.subscription_status', (string) ($subscription->status ?? 'trialing'));
        if ($stripePriceId !== '') {
            data_set($settings, 'onboarding.subscription_price_id', $stripePriceId);
        }

        $gym->forceFill([
            'stripe_subscription_id' => $subscriptionId,
            'subscription_status' => $this->mapStripeSubscriptionStatus((string) ($subscription->status ?? 'trialing')),
            'trial_ends_at' => $resolvedTrialEndsAt,
            'subscription_ends_at' => $resolvedTrialEndsAt,
            'settings' => $settings,
        ])->save();

        return $subscriptionId;
    }

    private function paymentMethodIdFromPaymentIntent(mixed $paymentIntent): string
    {
        return $this->stripeObjectId(data_get(
            $paymentIntent,
            'payment_method.id',
            data_get($paymentIntent, 'payment_method')
        ));
    }

    private function persistRecoveredBillingIdentifiers(
        Gym $gym,
        ?User $owner,
        string $stripeCustomerId,
        string $stripePaymentMethodId,
        bool $replacePaymentMethod = false
    ): void {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $updates = [];

        if ($stripeCustomerId !== '' && trim((string) ($gym->stripe_customer_id ?? '')) === '') {
            $updates['stripe_customer_id'] = $stripeCustomerId;
        }

        if ($stripePaymentMethodId !== '' && ($replacePaymentMethod || trim((string) data_get($settings, 'onboarding.initial_payment.payment_method_id', '')) === '')) {
            data_set($settings, 'onboarding.initial_payment.payment_method_id', $stripePaymentMethodId);
            $updates['settings'] = $settings;
        }

        if ($updates !== []) {
            $gym->forceFill($updates)->save();
        }

        if ($owner instanceof User && $stripePaymentMethodId !== '' && ($replacePaymentMethod || trim((string) ($owner->stripe_payment_method_id ?? '')) === '')) {
            $owner->forceFill(['stripe_payment_method_id' => $stripePaymentMethodId])->save();
        }
    }

    private function prepareStripePaymentMethodForSubscription(string $stripeCustomerId, string $stripePaymentMethodId): void
    {
        $paymentMethod = StripePaymentMethod::retrieve($stripePaymentMethodId);
        $attachedCustomerId = $this->stripeObjectId(data_get($paymentMethod, 'customer'));

        if ($attachedCustomerId === '') {
            $paymentMethod = $paymentMethod->attach([
                'customer' => $stripeCustomerId,
            ]);

            $attachedCustomerId = $this->stripeObjectId(data_get($paymentMethod, 'customer'));
        }

        if ($attachedCustomerId !== '' && $attachedCustomerId !== $stripeCustomerId) {
            throw new \RuntimeException('Stored Stripe payment method belongs to a different customer.');
        }

        StripeCustomer::update($stripeCustomerId, [
            'invoice_settings' => [
                'default_payment_method' => $stripePaymentMethodId,
            ],
        ]);
    }

    private function logStripeSubscriptionCreationFailure(
        Gym $gym,
        string $stripeCustomerId,
        string $stripePaymentMethodId,
        string $stripePriceId,
        \Throwable $e,
        ?\Throwable $previous = null
    ): void {
        \Log::error('Failed to create missing signup Stripe subscription', [
            'gym_id' => $gym->id,
            'customer_id' => $stripeCustomerId,
            'payment_method_id' => $stripePaymentMethodId,
            'price_id' => $stripePriceId,
            'message' => $e->getMessage(),
            'previous_message' => $previous?->getMessage(),
        ]);
    }

    private function recurringBillingPreparationFailureMessage(\Throwable $e): string
    {
        $message = $this->sanitizeStripeMessage($e->getMessage());

        if ($message === '') {
            return 'We could not prepare recurring billing at this time. Please retry in a moment.';
        }

        return 'Stripe rejected recurring billing setup: '.$message;
    }

    private function sanitizeStripeMessage(string $message): string
    {
        $patterns = [
            '/\bsk_(?:live|test)_[A-Za-z0-9_]+\b/',
            '/\bpk_(?:live|test)_[A-Za-z0-9_]+\b/',
            '/\bwhsec_[A-Za-z0-9_]+\b/',
        ];

        return trim(preg_replace($patterns, '[redacted]', $message) ?? '');
    }

    private function stripeObjectId(mixed $value): string
    {
        if (is_array($value)) {
            return trim((string) ($value['id'] ?? ''));
        }

        if (is_object($value)) {
            return trim((string) ($value->id ?? ''));
        }

        return trim((string) $value);
    }

    /**
     * The package price for the billing period the gym signed up on. The
     * monthly price alone moved yearly signups onto monthly billing whenever
     * this service tidied their subscription (billing portal, add-ons).
     * Empty when that period has no price, so callers keep the stored one.
     */
    private function packageStripePriceIdForGym(Gym $gym, GymPackage $package): string
    {
        // Same rule as PackageAddonBillingService::gymBillingPeriod(): a plan
        // switch writes billing.billing_period, signup writes the other.
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $period = strtolower(trim((string) data_get($settings, 'billing.billing_period', '')));
        if ($period === '') {
            $period = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', '')));
        }

        $pricing = $package->priceForPeriod(
            $gym->resolvedBillingCurrency(),
            $period === 'yearly' ? 'yearly' : 'monthly'
        );

        return trim((string) ($pricing['stripe_price_id'] ?? ''));
    }

    private function storedSignupSubscriptionPriceId(Gym $gym): string
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];

        return trim((string) data_get(
            $settings,
            'onboarding.subscription_price_id',
            data_get($settings, 'onboarding.initial_payment.package_stripe_price_id', '')
        ));
    }

    private function paymentMethodId(Gym $gym, ?User $owner): string
    {
        $ownerPaymentMethod = trim((string) ($owner?->stripe_payment_method_id ?? ''));
        if ($ownerPaymentMethod !== '') {
            return $ownerPaymentMethod;
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];

        return trim((string) data_get($settings, 'onboarding.initial_payment.payment_method_id', ''));
    }

    /**
     * @return array{success: bool, message?: string, error?: string}
     */
    private function activateSelectedAddons(Gym $gym): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        $storedAddons = $this->storedSelectedAddons($settings);
        if ($storedAddons === []) {
            return ['success' => true];
        }

        // Leave out picks a later decision overrode (turned off, now in the
        // plan, or already billed), so they are not switched on or charged again.
        $selectedAddons = app(SignupPackageAddonSelection::class)->stillWanted($gym, $storedAddons);

        try {
            if ((string) data_get($settings, 'onboarding.package_addons.status') === 'active') {
                $this->packageAddonBilling->activateLocalSignupSelections($gym, $selectedAddons);
            } else {
                foreach ($selectedAddons as $addon) {
                    $this->packageAddonBilling->enable(
                        $gym,
                        (string) $addon['key'],
                        (int) $addon['quantity'],
                    );
                }
            }
        } catch (\Throwable $e) {
            $message = 'Selected add-ons could not be activated. Please check the add-on Stripe price configuration and retry.';
            $this->persistAddonStatus($gym, 'failed', $message);

            return [
                'success' => false,
                'message' => $message,
                'error' => $e->getMessage(),
            ];
        }

        $this->persistAddonStatus($gym, 'active');

        return ['success' => true];
    }

    /**
     * @param  array<string, mixed>  $settings
     * @return array<int, array{key: string, quantity: int}>
     */
    private function storedSelectedAddons(array $settings): array
    {
        $storedAddons = data_get(
            $settings,
            'onboarding.selected_addons',
            data_get($settings, 'onboarding.initial_payment.selected_addons', [])
        );

        if (! is_array($storedAddons)) {
            return [];
        }

        $selected = [];
        foreach ($storedAddons as $storedAddon) {
            $addonKey = is_array($storedAddon)
                ? trim((string) ($storedAddon['key'] ?? ''))
                : trim((string) $storedAddon);

            if (! in_array($addonKey, [
                PackageAddonConfigService::EXTRA_KIOSK,
                PackageAddonConfigService::POS,
                PackageAddonConfigService::QR_ACCESS,
                PackageAddonConfigService::FINGERPRINT_ACCESS,
                PackageAddonConfigService::RFID_ACCESS,
                PackageAddonConfigService::BRANDED_APP,
                PackageAddonConfigService::TELEPHONE_APP,
            ], true)) {
                continue;
            }

            $quantity = is_array($storedAddon)
                ? (int) ($storedAddon['quantity'] ?? 1)
                : 1;

            $selected[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $addonKey === PackageAddonConfigService::EXTRA_KIOSK
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return array_values($selected);
    }

    private function persistAddonStatus(Gym $gym, string $status, ?string $message = null): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.package_addons.status', $status);
        data_set($settings, 'onboarding.package_addons.updated_at', now()->toIso8601String());

        if ($message === null) {
            data_forget($settings, 'onboarding.package_addons.message');
            data_set($settings, 'onboarding.package_addons.activated_at', now()->toIso8601String());
        } else {
            data_set($settings, 'onboarding.package_addons.message', $message);
        }

        $gym->forceFill(['settings' => $settings])->save();
    }

    private function mapStripeSubscriptionStatus(string $status): string
    {
        return match ($status) {
            'active' => 'active',
            'past_due' => 'past_due',
            default => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
        };
    }
}
