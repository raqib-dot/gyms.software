<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Support\Billing\PlatformCurrency;
use App\Support\Payments\StripeSubscriptionPeriod;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Stripe\Exception\ApiErrorException;
use Stripe\StripeClient;
use Throwable;

/**
 * Bills a gym's platform subscription out of the Stripe balance its own
 * members have paid into, instead of asking the owner for a card.
 *
 * Only works for gyms whose Stripe account the platform created
 * (StripeConnectedAccountService): the account has to be a customer of the
 * platform for Stripe to let the platform charge it, and that relationship is
 * set up during onboarding.
 *
 * The card route in SubscriptionController is untouched and still the default.
 * This is the alternative for gyms taking money through the platform already —
 * the subscription comes out of what they have taken, so there is no second
 * payment to collect and nothing to decline.
 */
class StripeBalanceSubscriptionService
{
    public const PAYMENT_METHOD_TYPE = 'stripe_balance';

    public function __construct(
        protected StripeConnectedAccountService $accounts,
        protected StripeSubscriptionPackageSyncService $packageSync,
        protected GymBillingSyncService $billingSync,
        protected SkipBillingService $skipBilling,
    ) {}

    public function isAvailableForGym(Gym $gym): bool
    {
        if (!$this->accounts->isEnabled()) {
            return false;
        }

        $connection = $this->accounts->connectionForGym($gym);

        return $connection instanceof GymPaymentConnection
            && StripeConnectedAccountService::isPlatformManaged($connection)
            && trim((string) $connection->provider_account_id) !== ''
            && (string) $connection->status === 'connected';
    }

    /**
     * Put the gym on $package, paid from its Stripe balance.
     *
     * @param  string  $billingPeriod  'monthly' or 'yearly'
     * @return array{subscription_id: string, price_id: string, payment_method_id: string, currency: string, amount: float}
     */
    public function subscribeGym(Gym $gym, GymPackage $package, string $billingPeriod = 'monthly'): array
    {
        $accountId = $this->accountIdForGym($gym);

        $existingSubscriptionId = trim((string) ($gym->stripe_subscription_id ?? ''));
        if ($existingSubscriptionId !== '') {
            throw new RuntimeException(
                'This gym is already on subscription ' . $existingSubscriptionId . '. Cancel that before starting a balance-funded one.'
            );
        }

        $currency = PlatformCurrency::normalize($gym->resolvedBillingCurrency(), PlatformCurrency::DEFAULT);
        $price = $package->priceForPeriod($currency, $billingPeriod);

        if ($price === null) {
            throw new RuntimeException(
                'Package "' . $package->name . '" has no ' . strtolower($billingPeriod) . ' price to bill.'
            );
        }

        $client = $this->accounts->client();
        $priceId = trim((string) $price['stripe_price_id']);

        if ($priceId === '') {
            $priceId = $this->createPlatformPrice($client, $package, $price, $billingPeriod);
            $this->rememberPriceId($package, $price, $billingPeriod, $priceId);
        }

        $paymentMethodId = $this->attachBalanceAsPaymentMethod($client, $accountId);
        $subscription = $this->createSubscription($client, $accountId, $priceId, $paymentMethodId, $gym, $package);

        $this->recordSubscription($gym, $subscription, (string) $price['currency']);

        return [
            'subscription_id' => (string) ($subscription->id ?? ''),
            'price_id' => $priceId,
            'payment_method_id' => $paymentMethodId,
            'currency' => (string) $price['currency'],
            'amount' => (float) $price['price'],
        ];
    }

    protected function accountIdForGym(Gym $gym): string
    {
        if (!$this->accounts->isEnabled()) {
            throw new RuntimeException('Stripe accounts are switched off on this node, or the platform Stripe key is missing.');
        }

        $connection = $this->accounts->connectionForGym($gym);
        if (!$connection instanceof GymPaymentConnection || !StripeConnectedAccountService::isPlatformManaged($connection)) {
            throw new RuntimeException('This gym has no platform-created Stripe account, so there is no balance to bill.');
        }

        $accountId = trim((string) ($connection->provider_account_id ?? ''));
        if ($accountId === '') {
            throw new RuntimeException('This gym\'s Stripe account has no ID recorded.');
        }

        return $accountId;
    }

    /**
     * The platform's own product and recurring price for this package, made
     * once and then reused. Packages normally carry a price ID entered in
     * Software Admin; this fills the gap when one does not.
     *
     * @param  array{currency: string, price: float, stripe_price_id: string, is_base: bool}  $price
     */
    protected function createPlatformPrice(StripeClient $client, GymPackage $package, array $price, string $billingPeriod): string
    {
        $amount = (float) $price['price'];
        if ($amount <= 0) {
            throw new RuntimeException('Package "' . $package->name . '" is priced at zero, so there is nothing to subscribe to.');
        }

        try {
            $product = $client->products->create([
                'name' => trim((string) $package->name) . ' subscription',
                'default_price_data' => [
                    'currency' => strtolower((string) $price['currency']),
                    'recurring' => ['interval' => $this->intervalFor($billingPeriod)],
                    'unit_amount' => (int) round($amount * 100),
                ],
                'metadata' => [
                    'gym_package_id' => (string) $package->id,
                    'billing_period' => $this->intervalFor($billingPeriod),
                ],
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException('Stripe could not create the subscription price: ' . $this->readableApiError($e));
        }

        $priceId = trim((string) (data_get($product, 'default_price.id') ?? data_get($product, 'default_price') ?? ''));
        if ($priceId === '') {
            throw new RuntimeException('Stripe created the product without a price to bill against.');
        }

        return $priceId;
    }

    /**
     * Point the account's Stripe balance at the platform as a payment method,
     * so the subscription has something to charge when it renews.
     */
    protected function attachBalanceAsPaymentMethod(StripeClient $client, string $accountId): string
    {
        try {
            $setupIntent = $client->setupIntents->create([
                'payment_method_types' => [self::PAYMENT_METHOD_TYPE],
                'payment_method_data' => ['type' => self::PAYMENT_METHOD_TYPE],
                'customer_account' => $accountId,
                'usage' => 'off_session',
                'confirm' => true,
            ], [
                // A retried command must not leave a second payment method
                // pointed at the same balance.
                'idempotency_key' => 'balance-payment-method:' . $accountId,
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException('Stripe would not set the account balance up for billing: ' . $this->readableApiError($e));
        }

        $paymentMethodId = trim((string) (
            data_get($setupIntent, 'payment_method.id')
            ?? data_get($setupIntent, 'payment_method')
            ?? ''
        ));

        if ($paymentMethodId === '') {
            throw new RuntimeException('Stripe set the account up for billing without returning a payment method.');
        }

        return $paymentMethodId;
    }

    protected function createSubscription(
        StripeClient $client,
        string $accountId,
        string $priceId,
        string $paymentMethodId,
        Gym $gym,
        GymPackage $package
    ): object {
        try {
            return $client->subscriptions->create([
                'customer_account' => $accountId,
                'default_payment_method' => $paymentMethodId,
                'items' => [[
                    'price' => $priceId,
                    'quantity' => 1,
                ]],
                'payment_settings' => [
                    'payment_method_types' => [self::PAYMENT_METHOD_TYPE],
                ],
                'metadata' => [
                    'gym_id' => (string) $gym->id,
                    'gym_uuid' => (string) $gym->uuid,
                    'gym_package_id' => (string) $package->id,
                ],
            ], [
                // A retry after a timeout must not bill the gym twice.
                'idempotency_key' => 'balance-subscription:' . $accountId . ':' . $priceId,
            ]);
        } catch (ApiErrorException $e) {
            throw new RuntimeException('Stripe could not start the subscription: ' . $this->readableApiError($e));
        }
    }

    /**
     * Write the subscription onto the gym the same way the card checkout does,
     * so billing gates, the admin pages and MRR all see it.
     *
     * stripe_customer_id is deliberately left alone: there is no Stripe
     * Customer here, the account itself is the customer, and putting an
     * acct_ id in a column everything else retrieves as a Customer would
     * break the billing portal and the invoice preview.
     */
    protected function recordSubscription(Gym $gym, object $subscription, string $billedCurrency): void
    {
        $subscriptionId = trim((string) ($subscription->id ?? ''));

        $updates = [
            'stripe_subscription_id' => $subscriptionId !== '' ? $subscriptionId : null,
            'subscription_status' => 'active',
            'subscription_ends_at' => StripeSubscriptionPeriod::currentPeriodEndsAt($subscription),
        ];

        // A subscription pins the currency the gym is billed in from here on.
        // BillingCurrencyResolver treats it as locked the moment there is a
        // subscription id, so the currency actually charged has to be on the
        // record rather than inferred from the gym's member-facing currency.
        if (PlatformCurrency::normalize($gym->billing_currency, null) === null) {
            $updates['billing_currency'] = PlatformCurrency::normalize($billedCurrency, PlatformCurrency::DEFAULT);
        }

        $gym->forceFill($updates)->save();

        // Stripe bills the package from here, so a skip on this gym's billing
        // is over and it counts towards platform revenue again.
        $this->skipBilling->endForStripeBilling($gym, $subscriptionId);

        $this->packageSync->syncGymPackageFromSubscription($gym, $subscription);

        try {
            $this->billingSync->syncToAdmin($gym->fresh() ?? $gym);
        } catch (Throwable $e) {
            Log::warning('Could not report the balance-funded subscription to the admin node', [
                'gym_id' => $gym->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * @param  array{currency: string, price: float, stripe_price_id: string, is_base: bool}  $price
     */
    protected function rememberPriceId(GymPackage $package, array $price, string $billingPeriod, string $priceId): void
    {
        $isYearly = $this->intervalFor($billingPeriod) === 'year';
        $column = $isYearly ? 'annual_stripe_price_id' : 'stripe_price_id';

        if ($price['is_base']) {
            $package->forceFill([$column => $priceId])->save();

            return;
        }

        $currency = strtoupper((string) $price['currency']);
        $prices = is_array($package->prices) ? $package->prices : [];
        $entry = is_array($prices[$currency] ?? null) ? $prices[$currency] : [];
        $entry[$column] = $priceId;
        $prices[$currency] = $entry;

        $package->forceFill(['prices' => $prices])->save();
    }

    protected function intervalFor(string $billingPeriod): string
    {
        return in_array(strtolower(trim($billingPeriod)), ['yearly', 'annual', 'annually', 'year'], true)
            ? 'year'
            : 'month';
    }

    protected function readableApiError(ApiErrorException $e): string
    {
        $message = trim((string) ($e->getError()?->message ?? $e->getMessage()));

        return $message !== '' ? $message : 'Stripe rejected the request.';
    }
}
