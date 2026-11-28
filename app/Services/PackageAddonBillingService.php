<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Stripe\Exception\ApiErrorException;
use Stripe\Stripe;
use Stripe\Subscription as StripeSubscription;
use Stripe\SubscriptionItem as StripeSubscriptionItem;

class PackageAddonBillingService
{
    public function __construct(
        protected StripeBillingConfigService $stripeBillingConfig,
        protected PackageAddonConfigService $packageAddonConfig,
    ) {}

    public function enable(Gym $gym, string $key, int $quantity = 1): GymPackageAddon
    {
        return $this->upsert($gym, $key, $quantity);
    }

    public function updateQuantity(Gym $gym, string $key, int $quantity): GymPackageAddon
    {
        return $this->upsert($gym, $key, $quantity);
    }

    /**
     * @param  array<int, mixed>  $selectedAddons
     */
    public function activateLocalSignupSelections(Gym $gym, array $selectedAddons, array $subscriptionItemIdsByKey = []): void
    {
        foreach ($this->normalizeSignupSelections($selectedAddons) as $addon) {
            $this->activateLocalSignupSelection(
                $gym,
                (string) $addon['key'],
                (int) $addon['quantity'],
                (string) ($subscriptionItemIdsByKey[(string) $addon['key']] ?? ''),
            );
        }
    }

    /**
     * Lower how many of an add-on the gym pays for, on the price it already
     * has. Used for an add-on its plan no longer sells: sending the current
     * catalogue price would move the gym onto that price, which may be higher.
     */
    public function lowerQuantity(Gym $gym, string $key, int $quantity): GymPackageAddon
    {
        $this->assertKnownAddon($key);
        GymPackageAddon::requireStorage();

        $normalizedQuantity = $this->normalizeQuantity($key, $quantity);

        $failure = null;
        $addon = DB::transaction(function () use ($gym, $key, $normalizedQuantity, &$failure): GymPackageAddon {
            $addon = $this->findAddonForUpdate($gym, $key);
            if (! $addon instanceof GymPackageAddon || ! $addon->isActive()) {
                throw new \InvalidArgumentException("Package add-on [{$key}] is not active.");
            }

            if ($normalizedQuantity >= (int) $addon->quantity) {
                throw new \InvalidArgumentException("Package add-on [{$key}] can only be lowered.");
            }

            $subscriptionItemId = trim((string) $addon->stripe_subscription_item_id);
            if ($subscriptionItemId !== '') {
                $this->configureStripe($gym);

                try {
                    // No price here: the item keeps the price it was bought at.
                    StripeSubscriptionItem::update($subscriptionItemId, [
                        'quantity' => $normalizedQuantity,
                        'proration_behavior' => 'always_invoice',
                        'payment_behavior' => 'error_if_incomplete',
                    ]);
                } catch (\Throwable $e) {
                    // Saved, not rolled back, so the error stays on the row.
                    $addon->forceFill(['last_error' => $e->getMessage()])->save();
                    $failure = $e;

                    return $addon;
                }
            }

            $addon->forceFill([
                'quantity' => $normalizedQuantity,
                'last_error' => null,
            ])->save();

            return $addon;
        });

        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        return $addon->fresh() ?? $addon;
    }

    public function activateLocalSignupSelection(
        Gym $gym,
        string $key,
        int $quantity = 1,
        ?string $stripeSubscriptionItemId = null
    ): GymPackageAddon
    {
        GymPackageAddon::requireStorage();

        $normalizedQuantity = $this->normalizeQuantity($key, $quantity);
        $addonConfig = $this->resolveAddonConfig($key, $gym);
        $priceId = trim((string) $addonConfig['stripe_price_id']);
        $subscriptionItemId = trim((string) $stripeSubscriptionItemId);
        $reconciledAt = now();

        $addon = DB::transaction(function () use ($gym, $key, $normalizedQuantity, $addonConfig, $priceId, $subscriptionItemId, $reconciledAt): GymPackageAddon {
            $addon = $this->reserveAddon($gym, $key);
            $currentSubscriptionItemId = trim((string) $addon->stripe_subscription_item_id);
            if (
                $addon->status === 'active'
                && (int) $addon->quantity >= $normalizedQuantity
                && ($subscriptionItemId === '' || $currentSubscriptionItemId === $subscriptionItemId)
            ) {
                return $addon;
            }

            $metadata = $this->withoutActivationAttemptToken($addon) ?? [];
            $metadata['signup_selection_reconciled_at'] = $reconciledAt->toIso8601String();

            $addon->forceFill([
                'gym_id' => $gym->id,
                'key' => $key,
                'status' => 'active',
                'quantity' => $normalizedQuantity,
                'unit_amount_pence' => (int) $addonConfig['unit_amount_pence'],
                'currency' => $addonConfig['currency'],
                'stripe_price_id' => $priceId !== '' ? $priceId : $addon->stripe_price_id,
                'stripe_subscription_item_id' => $subscriptionItemId !== '' ? $subscriptionItemId : ($currentSubscriptionItemId ?: null),
                'last_error' => null,
                'metadata' => $metadata,
                'activated_at' => $addon->activated_at ?? $reconciledAt,
                'cancelled_at' => null,
            ])->save();

            return $addon;
        });

        return $addon->fresh() ?? $addon;
    }

    public function disable(Gym $gym, string $key): void
    {
        $this->assertKnownAddon($key);
        GymPackageAddon::requireStorage();

        $addon = $this->findAddon($gym, $key);
        if (! $addon instanceof GymPackageAddon) {
            return;
        }

        $subscriptionItemId = trim((string) $addon->stripe_subscription_item_id);
        if ($subscriptionItemId !== '') {
            try {
                $this->configureStripe($gym);
                StripeSubscriptionItem::retrieve($subscriptionItemId)->delete();
            } catch (\Throwable $e) {
                $addon->forceFill(['last_error' => $e->getMessage()])->save();

                throw $e;
            }
        }

        $addon->forceFill([
            'status' => 'inactive',
            'quantity' => 0,
            'stripe_subscription_item_id' => null,
            'last_error' => null,
            'metadata' => $this->withoutActivationAttemptToken($addon),
            'cancelled_at' => now(),
        ])->save();
    }

    public function removeAddonsIncludedByPackage(Gym $gym, GymPackage $package): void
    {
        foreach ($this->packageAddonConfig->keys() as $addonKey) {
            if ($this->packageAddonConfig->packageIncludes($package, $addonKey)) {
                $this->disable($gym, $addonKey);
            }
        }
    }

    private function upsert(Gym $gym, string $key, int $quantity): GymPackageAddon
    {
        GymPackageAddon::requireStorage();

        $normalizedQuantity = $this->normalizeQuantity($key, $quantity);
        $this->lockBillingCurrencyToSubscription($gym);
        $addonConfig = $this->resolveAddonConfig($key, $gym);
        $priceId = trim((string) $addonConfig['stripe_price_id']);

        if ($priceId === '') {
            $billingPeriod = (string) ($addonConfig['period'] ?? 'monthly');

            throw new \RuntimeException(match (true) {
                ! $addonConfig['available'] && $billingPeriod === 'yearly' =>
                    "Package add-on [{$key}] does not have an annual price in ".$this->gymBillingCurrency($gym).' yet.',
                ! $addonConfig['available'] =>
                    "Package add-on [{$key}] is not available in ".$this->gymBillingCurrency($gym).' yet.',
                default => "Package add-on [{$key}] is not connected to Stripe.",
            });
        }

        $this->configureStripe($gym);

        $failure = null;
        $addon = DB::transaction(function () use ($gym, $key, $normalizedQuantity, $addonConfig, $priceId, &$failure): GymPackageAddon {
            $addon = $this->reserveAddon($gym, $key);
            $subscriptionItemId = trim((string) $addon->stripe_subscription_item_id);

            try {
                $stripeItem = $this->sendStripeUpsert($gym, $addon, $key, $priceId, $normalizedQuantity);
            } catch (\Throwable $e) {
                // Saves the attempt token as sendStripeUpsert left it too.
                $addon->forceFill(['last_error' => $e->getMessage()])->save();
                $failure = $e;

                return $addon;
            }

            $stripeItemId = trim((string) ($stripeItem->id ?? ''));
            if ($stripeItemId === '') {
                $failure = new \RuntimeException('Stripe did not return a subscription item ID.');
                $addon->forceFill(['last_error' => $failure->getMessage()])->save();

                return $addon;
            }

            $addon->forceFill([
                'gym_id' => $gym->id,
                'key' => $key,
                'status' => 'active',
                'quantity' => $normalizedQuantity,
                'unit_amount_pence' => (int) $addonConfig['unit_amount_pence'],
                'currency' => $addonConfig['currency'],
                'stripe_price_id' => $priceId,
                'stripe_subscription_item_id' => $stripeItemId,
                'last_error' => null,
                'metadata' => $this->withoutActivationAttemptToken($addon),
                'activated_at' => now(),
                'cancelled_at' => null,
            ])->save();

            return $addon;
        });

        if ($failure instanceof \Throwable) {
            throw $failure;
        }

        return $addon->fresh();
    }

    private function sendStripeUpsert(
        Gym $gym,
        GymPackageAddon $addon,
        string $key,
        string $priceId,
        int $normalizedQuantity
    ): object {
        $subscriptionItemId = trim((string) $addon->stripe_subscription_item_id);

        if ($addon->status === 'active' && $subscriptionItemId !== '') {
            return $this->updateStripeSubscriptionItem($subscriptionItemId, $gym, $key, $priceId, $normalizedQuantity);
        }

        if ($addon->status === 'active') {
            $existingItem = $this->updateExistingStripeSubscriptionItem($gym, $key, $priceId, $normalizedQuantity);
            if ($existingItem !== null) {
                return $existingItem;
            }
        }

        if ($this->hasPendingActivationAttempt($addon)) {
            // An earlier try may have added the item without us hearing back.
            // If Stripe cannot be asked right now, stop here: creating anyway
            // could add the add-on a second time.
            $existingItem = $this->updateExistingStripeSubscriptionItem($gym, $key, $priceId, $normalizedQuantity);
            if ($existingItem !== null) {
                return $existingItem;
            }
        }

        $activationAttemptToken = $this->activationAttemptToken($addon);

        $payload = [
            'subscription' => (string) $gym->stripe_subscription_id,
            'price' => $priceId,
            'quantity' => $normalizedQuantity,
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'error_if_incomplete',
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'addon' => $key,
            ],
        ];

        try {
            $createdItem = StripeSubscriptionItem::create($payload, [
                'idempotency_key' => $this->createIdempotencyKey($gym, $key, $activationAttemptToken, $priceId, $normalizedQuantity),
            ]);
        } catch (\Throwable $e) {
            $existingItem = $this->tryUpdateExistingStripeSubscriptionItem($gym, $key, $priceId, $normalizedQuantity);
            if ($existingItem !== null) {
                return $existingItem;
            }

            $this->settleActivationAttemptAfterFailure($addon, $e);

            throw $e;
        }

        if (trim((string) ($createdItem->id ?? '')) !== '') {
            return $createdItem;
        }

        return $this->tryUpdateExistingStripeSubscriptionItem($gym, $key, $priceId, $normalizedQuantity) ?? $createdItem;
    }

    private function tryUpdateExistingStripeSubscriptionItem(
        Gym $gym,
        string $key,
        string $priceId,
        int $normalizedQuantity
    ): ?object {
        try {
            return $this->updateExistingStripeSubscriptionItem($gym, $key, $priceId, $normalizedQuantity);
        } catch (\Throwable) {
            return null;
        }
    }

    private function updateExistingStripeSubscriptionItem(
        Gym $gym,
        string $key,
        string $priceId,
        int $normalizedQuantity
    ): ?object {
        $existingItem = $this->findExistingStripeSubscriptionItem($gym, $key, $priceId);
        if ($existingItem === null) {
            return null;
        }

        $existingItemId = trim((string) ($existingItem->id ?? ''));
        if ($existingItemId === '') {
            return null;
        }

        return $this->updateStripeSubscriptionItem($existingItemId, $gym, $key, $priceId, $normalizedQuantity);
    }

    private function updateStripeSubscriptionItem(
        string $subscriptionItemId,
        Gym $gym,
        string $key,
        string $priceId,
        int $normalizedQuantity
    ): object {
        return StripeSubscriptionItem::update($subscriptionItemId, [
            'price' => $priceId,
            'quantity' => $normalizedQuantity,
            'proration_behavior' => 'always_invoice',
            'payment_behavior' => 'error_if_incomplete',
            'metadata' => [
                'gym_id' => (string) $gym->id,
                'addon' => $key,
            ],
        ]);
    }

    private function findExistingStripeSubscriptionItem(Gym $gym, string $key, string $priceId): ?object
    {
        $subscriptionId = trim((string) $gym->stripe_subscription_id);
        if ($subscriptionId === '') {
            return null;
        }

        $subscription = StripeSubscription::retrieve($subscriptionId);

        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            $itemAddon = trim((string) data_get($item, 'metadata.addon', ''));
            $itemPriceId = trim((string) data_get($item, 'price.id', data_get($item, 'price', '')));

            if ($itemAddon === $key || ($itemAddon === '' && $itemPriceId === $priceId)) {
                return is_object($item) ? $item : (object) $item;
            }
        }

        return null;
    }

    private function reserveAddon(Gym $gym, string $key): GymPackageAddon
    {
        $addon = $this->findAddonForUpdate($gym, $key);
        if ($addon instanceof GymPackageAddon) {
            return $addon;
        }

        try {
            GymPackageAddon::query()->create([
                'gym_id' => $gym->id,
                'key' => $key,
                'status' => 'inactive',
                'quantity' => 0,
                'unit_amount_pence' => 0,
                'currency' => $this->gymBillingCurrency($gym) ?? PlatformCurrency::DEFAULT,
            ]);
        } catch (QueryException) {
            // Another request reserved the unique gym/add-on row first; lock and reuse it.
        }

        return $this->findAddonForUpdate($gym, $key)
            ?? throw new \RuntimeException("Unable to reserve package add-on [{$key}] for billing.");
    }

    private function activationAttemptToken(GymPackageAddon $addon): string
    {
        $metadata = is_array($addon->metadata) ? $addon->metadata : [];
        $token = trim((string) ($metadata['activation_attempt_token'] ?? ''));

        if ($token !== '') {
            return $token;
        }

        $token = (string) Str::uuid();
        $metadata['activation_attempt_token'] = $token;

        $addon->forceFill(['metadata' => $metadata])->save();

        return $token;
    }

    private function hasPendingActivationAttempt(GymPackageAddon $addon): bool
    {
        $metadata = is_array($addon->metadata) ? $addon->metadata : [];

        return trim((string) ($metadata['activation_attempt_token'] ?? '')) !== '';
    }

    /**
     * @return array<string, mixed>|null
     */
    private function withoutActivationAttemptToken(GymPackageAddon $addon): ?array
    {
        $metadata = is_array($addon->metadata) ? $addon->metadata : [];
        unset($metadata['activation_attempt_token']);

        return $metadata === [] ? null : $metadata;
    }

    /**
     * The price and quantity are part of the key: Stripe refuses a key sent
     * again with different parameters, so an owner who retried with another
     * number of kiosks got an error instead of the add-on. A retry that could
     * double up is still safe, because a pending attempt first looks for the
     * item on the subscription, and Stripe will not add the same price twice.
     */
    private function createIdempotencyKey(
        Gym $gym,
        string $key,
        string $activationAttemptToken,
        string $priceId,
        int $quantity
    ): string {
        return "package_addon:{$gym->id}:{$key}:create:{$activationAttemptToken}:{$priceId}:{$quantity}";
    }

    /**
     * After Stripe did not create the item, decide what the next try sends.
     * The change is saved with the failed attempt.
     *
     * - No answer (a timeout or dropped connection) or 409 (Stripe is still
     *   working on the same key): the outcome is unknown, and only the same
     *   key gets the real result, so it is kept.
     * - A Stripe server error (5xx): the outcome is unknown too, but Stripe
     *   replays a stored 500 to the same key for 24 hours. The next try gets
     *   a new key, and still looks for the item first.
     * - Any other answer (a declined card, a bad request): Stripe turned it
     *   down and nothing was added. Keeping the key made Stripe replay the
     *   refusal for 24 hours, even after the owner fixed their card.
     */
    private function settleActivationAttemptAfterFailure(GymPackageAddon $addon, \Throwable $e): void
    {
        if (! $e instanceof ApiErrorException) {
            return;
        }

        $status = (int) $e->getHttpStatus();
        if ($status === 0 || $status === 409) {
            return;
        }

        if ($status >= 500) {
            $metadata = is_array($addon->metadata) ? $addon->metadata : [];
            $metadata['activation_attempt_token'] = (string) Str::uuid();
            $addon->forceFill(['metadata' => $metadata]);

            return;
        }

        $addon->forceFill(['metadata' => $this->withoutActivationAttemptToken($addon)]);
    }

    /**
     * The add-on's price in the currency and billing period the gym is billed
     * in. A gym billed in a currency the add-on has no price for gets no
     * Stripe price — a subscription cannot mix currencies, so the base price
     * is not a fallback. The same goes for the period: a gym billed yearly
     * needs the add-on's annual price, because Stripe requires every item on
     * a subscription to share the same interval.
     *
     * @return array{stripe_price_id: string, unit_amount_pence: int, currency: string, available: bool, period: string}
     */
    private function resolveAddonConfig(string $key, ?Gym $gym = null, ?string $billingPeriod = null): array
    {
        $this->assertKnownAddon($key);

        $billingCurrency = $this->gymBillingCurrency($gym);
        $period = PackageAddonConfigService::normalizePeriod($billingPeriod ?? $this->gymBillingPeriod($gym));
        $addon = $this->packageAddonConfig->addon($key, $billingCurrency, $period);

        if (! is_array($addon)) {
            // Known add-on with no price for this period (annual pricing was
            // never configured), or a definition that vanished mid-request.
            return [
                'stripe_price_id' => '',
                'unit_amount_pence' => 0,
                'currency' => $billingCurrency ?? PlatformCurrency::DEFAULT,
                'available' => false,
                'period' => $period,
            ];
        }

        $available = $billingCurrency === null || (string) $addon['currency'] === $billingCurrency;

        return [
            'stripe_price_id' => $available ? trim((string) ($addon['stripe_price_id'] ?? '')) : '',
            'unit_amount_pence' => max(0, (int) ($addon['unit_amount_pence'] ?? 0)),
            'currency' => (string) ($addon['currency'] ?? PlatformCurrency::DEFAULT),
            'available' => $available,
            'period' => $period,
        ];
    }

    /**
     * The billing period the gym's subscription runs on. There is no
     * gyms.billing_period column; the period chosen at checkout is recorded
     * in the gym's settings — `billing.billing_period` is written on every
     * plan switch (SubscriptionController), and the registration flow records
     * the original choice under `onboarding.initial_payment.billing_period`.
     */
    public function gymBillingPeriod(?Gym $gym): string
    {
        if (! $gym instanceof Gym) {
            return 'monthly';
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];

        $period = strtolower(trim((string) data_get($settings, 'billing.billing_period', '')));
        if ($period === '') {
            $period = strtolower(trim((string) data_get($settings, 'onboarding.initial_payment.billing_period', '')));
        }

        return $period === 'yearly' ? 'yearly' : 'monthly';
    }

    /**
     * The subscription-item price updates needed to move the gym's active
     * add-ons onto the given billing period: one entry per active add-on that
     * has a Stripe subscription item to re-price. Throws a RuntimeException
     * with a clear message when an active add-on has no configured price for
     * the gym's billing currency in the target period — switching without it
     * would silently misbill.
     *
     * @return array<int, array{key: string, item_id: string, price: string, quantity: int}>
     */
    public function periodSwitchItems(Gym $gym, string $period): array
    {
        $period = PackageAddonConfigService::normalizePeriod($period);

        if (! GymPackageAddon::storageReady()) {
            return [];
        }

        $items = [];

        $activeAddons = GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('status', 'active')
            ->where('quantity', '>', 0)
            ->get();

        foreach ($activeAddons as $addon) {
            $key = (string) $addon->key;
            $config = $this->resolveAddonConfig($key, $gym, $period);

            if (trim($config['stripe_price_id']) === '') {
                $label = trim((string) ($this->packageAddonConfig->definition($key)['label'] ?? $key));

                throw new \RuntimeException($period === 'yearly'
                    ? "{$label} does not have an annual price in {$config['currency']} yet. Disable the add-on or stay on monthly billing."
                    : "{$label} does not have a monthly price in {$config['currency']} yet. Disable the add-on or stay on annual billing.");
            }

            $itemId = trim((string) $addon->stripe_subscription_item_id);
            if ($itemId === '') {
                continue;
            }

            $items[] = [
                'key' => $key,
                'item_id' => $itemId,
                'price' => $config['stripe_price_id'],
                'quantity' => max(1, (int) $addon->quantity),
            ];
        }

        return $items;
    }

    /**
     * After Stripe has re-priced the subscription items, bring the local
     * per-gym add-on rows onto the same period's amounts and price IDs.
     *
     * @param  array<int, array{key: string, item_id: string, price: string, quantity: int}>  $items
     */
    public function finalizePeriodSwitch(Gym $gym, array $items, string $period): void
    {
        $period = PackageAddonConfigService::normalizePeriod($period);

        foreach ($items as $item) {
            $key = (string) ($item['key'] ?? '');
            if ($key === '') {
                continue;
            }

            $config = $this->resolveAddonConfig($key, $gym, $period);

            GymPackageAddon::query()
                ->where('gym_id', $gym->id)
                ->where('key', $key)
                ->update([
                    'stripe_price_id' => $config['stripe_price_id'] !== ''
                        ? $config['stripe_price_id']
                        : (string) ($item['price'] ?? ''),
                    'unit_amount_pence' => (int) $config['unit_amount_pence'],
                    'currency' => $config['currency'],
                ]);
        }
    }

    /**
     * Stripe pins a subscription to the currency of its first invoice and
     * refuses an item priced in any other, so a subscribed gym's add-ons must
     * be priced in that currency whatever its country or package says.
     * gyms.billing_currency records it once checkout or the subscription sync
     * has written it; a gym subscribed before that was written down would
     * otherwise be quoted its country's currency, and Stripe would turn the
     * add-on away. Ask the subscription once and write the answer down.
     */
    private function lockBillingCurrencyToSubscription(Gym $gym): void
    {
        if (PlatformCurrency::normalize($gym->billing_currency, null) !== null) {
            return;
        }

        $subscriptionId = trim((string) $gym->stripe_subscription_id);
        if ($subscriptionId === '') {
            return;
        }

        $config = $this->stripeBillingConfig->resolveConfig();
        if (! (bool) $config['billing_enabled'] || trim((string) $config['secret']) === '') {
            return;
        }

        Stripe::setApiKey(trim((string) $config['secret']));

        try {
            $subscription = StripeSubscription::retrieve($subscriptionId);
        } catch (\Throwable $e) {
            Log::warning('Unable to read the Stripe subscription currency before an add-on change', [
                'gym_id' => $gym->id,
                'exception_class' => $e::class,
                'message' => $e->getMessage(),
            ]);

            return;
        }

        $currency = StripeSubscriptionPackageSyncService::subscriptionCurrency($subscription);
        if ($currency === null) {
            return;
        }

        $gym->forceFill(['billing_currency' => $currency])->save();
    }

    private function gymBillingCurrency(?Gym $gym): ?string
    {
        if (! $gym instanceof Gym) {
            return null;
        }

        return PlatformCurrency::normalize($gym->resolvedBillingCurrency(), null);
    }

    private function configureStripe(Gym $gym): void
    {
        $config = $this->stripeBillingConfig->resolveConfig();
        if (! (bool) $config['billing_enabled'] || trim((string) $config['secret']) === '') {
            throw new \RuntimeException('Stripe billing is not configured.');
        }

        if (! is_string($gym->stripe_subscription_id) || trim($gym->stripe_subscription_id) === '') {
            throw new \RuntimeException('Gym does not have an active Stripe subscription.');
        }

        Stripe::setApiKey(trim((string) $config['secret']));
    }

    private function normalizeQuantity(string $key, int $quantity): int
    {
        $this->assertKnownAddon($key);

        if ($quantity < 1) {
            throw new \InvalidArgumentException('Package add-on quantity must be at least 1.');
        }

        if (! $this->packageAddonConfig->usesVariableQuantity($key)) {
            return 1;
        }

        return $quantity;
    }

    /**
     * @param  array<int, mixed>  $selectedAddons
     * @return array<int, array{key: string, quantity: int}>
     */
    private function normalizeSignupSelections(array $selectedAddons): array
    {
        $selected = [];

        $knownAddons = $this->packageAddonConfig->keys();

        foreach ($selectedAddons as $selectedAddon) {
            $addonKey = is_array($selectedAddon)
                ? trim((string) ($selectedAddon['key'] ?? ''))
                : trim((string) $selectedAddon);

            if (! in_array($addonKey, $knownAddons, true)) {
                continue;
            }

            $quantity = is_array($selectedAddon)
                ? (int) ($selectedAddon['quantity'] ?? 1)
                : 1;

            $selected[$addonKey] = [
                'key' => $addonKey,
                'quantity' => $this->packageAddonConfig->usesVariableQuantity($addonKey)
                    ? max(1, min(999, $quantity))
                    : 1,
            ];
        }

        return array_values($selected);
    }

    private function assertKnownAddon(string $key): void
    {
        if (! in_array($key, $this->packageAddonConfig->keys(), true)) {
            throw new \InvalidArgumentException("Unknown package add-on [{$key}].");
        }
    }

    private function findAddon(Gym $gym, string $key): ?GymPackageAddon
    {
        return GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', $key)
            ->first();
    }

    private function findAddonForUpdate(Gym $gym, string $key): ?GymPackageAddon
    {
        return GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->where('key', $key)
            ->lockForUpdate()
            ->first();
    }
}
