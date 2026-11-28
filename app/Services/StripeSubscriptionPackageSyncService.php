<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

class StripeSubscriptionPackageSyncService
{
    /**
     * @param  Collection<int, GymPackage>|null  $candidatePackages
     */
    public function syncGymPackageFromSubscription(
        Gym $gym,
        mixed $subscription,
        ?Collection $candidatePackages = null
    ): ?GymPackage {
        if ($gym->gymNetwork?->gym_package_id) {
            return null;
        }

        $package = $this->resolvePackageFromSubscription($subscription, $candidatePackages);
        if (! $package instanceof GymPackage) {
            return null;
        }

        if ((int) $package->id <= 0) {
            return null;
        }

        $package = $this->ensureLocalPackageSnapshot($package);
        $settings = $this->packageAssignmentSettings($gym, $package);
        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            if (trim((string) data_get($item, 'metadata.addon', '')) !== '') {
                continue;
            }
            $interval = data_get($item, 'price.recurring.interval', data_get($item, 'plan.interval'));
            $count = (int) data_get($item, 'price.recurring.interval_count', data_get($item, 'plan.interval_count', 1));
            if ($count === 1 && in_array($interval, ['month', 'year'], true)) {
                data_set($settings, 'billing.billing_period', $interval === 'year' ? 'yearly' : 'monthly');
            }
            break;
        }
        $packageId = (int) $package->id;

        // Stripe pins a customer to the currency of its first invoice, so the
        // subscription's currency is the gym's billing currency. Fill it in
        // when nothing has been written yet; checkout writes it for new gyms.
        $billingCurrency = PlatformCurrency::normalize($gym->billing_currency, null)
            ?? static::subscriptionCurrency($subscription);

        $alreadySynced = (int) ($gym->gym_package_id ?? 0) === $packageId
            && (int) data_get($gym->settings, 'package_assignment.gym_package_id', 0) === $packageId
            && (int) data_get($gym->settings, 'package_assignment.effective_package_id', 0) === $packageId
            && data_get($gym->settings, 'billing.billing_period') === data_get($settings, 'billing.billing_period')
            && PlatformCurrency::normalize($gym->billing_currency, null) === $billingCurrency;

        if (! $alreadySynced) {
            $gym->forceFill([
                'gym_package_id' => $packageId,
                'settings' => $settings,
                'billing_currency' => $billingCurrency,
            ])->save();
        }

        return $package;
    }

    /**
     * @param  Collection<int, GymPackage>|null  $candidatePackages
     */
    public function resolvePackageFromSubscription(mixed $subscription, ?Collection $candidatePackages = null): ?GymPackage
    {
        $stripePriceId = $this->basePackagePriceId($subscription);
        if ($stripePriceId === '') {
            return null;
        }

        $candidate = $candidatePackages?->first(
            fn ($package): bool => $package instanceof GymPackage
                && $package->matchesStripePriceId($stripePriceId)
        );

        if ($candidate instanceof GymPackage) {
            return $candidate;
        }

        $baseMatch = GymPackage::query()
            ->where('stripe_price_id', $stripePriceId)
            ->orWhere('annual_stripe_price_id', $stripePriceId)
            ->first();
        if ($baseMatch instanceof GymPackage) {
            return $baseMatch;
        }

        // The subscription may be on one of the package's other-currency prices,
        // or — once the catalogue moved to USD — on a retired price object that
        // only survives in the archive. A gym that subscribed in GBP still bills
        // on its old Stripe price, so both columns have to be searched.
        $hasArchive = Schema::hasColumn('gym_packages', 'legacy_stripe_price_ids');

        return GymPackage::query()
            ->where(function ($query) use ($hasArchive): void {
                $query->whereNotNull('prices');
                if ($hasArchive) {
                    $query->orWhereNotNull('legacy_stripe_price_ids');
                }
            })
            ->get()
            ->first(fn (GymPackage $package): bool => $package->matchesStripePriceId($stripePriceId));
    }

    /**
     * The currency the subscription bills in: the subscription's own, or the
     * base package item's price currency on an older payload.
     */
    public static function subscriptionCurrency(mixed $subscription): ?string
    {
        $currency = PlatformCurrency::normalize(data_get($subscription, 'currency'), null);
        if ($currency !== null) {
            return $currency;
        }

        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            if (trim((string) data_get($item, 'metadata.addon', '')) !== '') {
                continue;
            }

            return PlatformCurrency::normalize(data_get($item, 'price.currency'), null);
        }

        return null;
    }

    private function basePackagePriceId(mixed $subscription): string
    {
        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            if (trim((string) data_get($item, 'metadata.addon', '')) !== '') {
                continue;
            }

            return trim((string) data_get($item, 'price.id', data_get($item, 'price', '')));
        }

        return '';
    }

    private function packageAssignmentSettings(Gym $gym, GymPackage $package): array
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'package_assignment.gym_package_id', (int) $package->id);
        data_set($settings, 'package_assignment.gym_network_package_id', null);
        data_set($settings, 'package_assignment.effective_package_id', (int) $package->id);

        return $settings;
    }

    private function ensureLocalPackageSnapshot(GymPackage $package): GymPackage
    {
        $packageId = (int) $package->id;
        $localPackage = GymPackage::query()->find($packageId) ?? new GymPackage();

        $localPackage->forceFill([
            'id' => $packageId,
            'code' => (string) ($package->code ?? ''),
            'name' => (string) ($package->name ?? ''),
            'description' => (string) ($package->description ?? ''),
            'display_order' => (int) ($package->display_order ?? 0),
            'is_active' => (bool) ($package->is_active ?? false),
            'is_public' => (bool) ($package->is_public ?? false),
            'currency' => (string) ($package->currency ?: PlatformCurrency::DEFAULT),
            'price' => (float) ($package->price ?? 0),
            'billing_period' => (string) ($package->billing_period ?: 'monthly'),
            'stripe_price_id' => (string) ($package->stripe_price_id ?? ''),
            'annual_price' => $package->annual_price !== null ? (float) $package->annual_price : null,
            'annual_stripe_price_id' => (string) ($package->annual_stripe_price_id ?? '') ?: null,
            'prices' => $package->additionalPrices(),
            'features' => is_array($package->features) ? $package->features : [],
            'limits' => is_array($package->limits) ? $package->limits : [],
        ]);
        // A package that carries no retired prices must not blank the ones this
        // row already holds: gyms still billed on them would stop matching.
        $retiredPriceIds = (array) $package->legacy_stripe_price_ids;
        if ($retiredPriceIds !== []) {
            $localPackage->forceFill(['legacy_stripe_price_ids' => $retiredPriceIds]);
        }
        if (! $localPackage->exists || $localPackage->isDirty()) {
            $localPackage->save();
        }

        return $localPackage;
    }
}
