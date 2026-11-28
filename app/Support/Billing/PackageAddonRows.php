<?php

namespace App\Support\Billing;

use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Services\PackageAddonConfigService;
use Illuminate\Support\Collection;

/**
 * The add-on cards a gym owner sees: on Settings → Billing and in the Shop.
 * One row per catalogue add-on, with the price for the gym's own currency
 * and billing period and the Stripe price that an Add would put on the
 * subscription.
 */
class PackageAddonRows
{
    public function __construct(
        private readonly PackageAddonConfigService $configService,
    ) {}

    /**
     * @param  Collection<string, GymPackageAddon>  $activePackageAddons  keyed by add-on key
     * @param  bool  $includeUnavailable  keep add-ons the plan cannot buy, marked
     *                                    `availability => 'unavailable'`, so the
     *                                    Shop can list the whole catalogue
     * @return array<int, array<string, mixed>>
     */
    public function build(
        ?GymPackage $package,
        Collection $activePackageAddons,
        ?string $billingCurrency = null,
        string $billingPeriod = 'monthly',
        bool $includeUnavailable = false,
    ): array {
        $billingPeriod = PackageAddonConfigService::normalizePeriod($billingPeriod);
        $rows = [];

        foreach ($this->configService->definitions() as $key => $definition) {
            $addon = $activePackageAddons->get($key);
            $isActive = $addon instanceof GymPackageAddon && $addon->isActive();

            // A switched-off add-on is no longer offered, but a gym still paying
            // for it must see it here, or it cannot tell what Stripe bills it
            // for or cancel it.
            if (! (bool) $definition['is_active'] && ! $isActive) {
                continue;
            }

            $eligible = $this->configService->packageCanBuy($package, $key);
            $included = $this->configService->packageIncludes($package, $key);

            if (! $eligible && ! $included && ! $isActive && ! $includeUnavailable) {
                continue;
            }

            $price = $this->configService->priceFor($key, $billingCurrency, $billingPeriod);
            $stripePriceId = $this->configService->configuredStripePriceId($key, $billingCurrency, $billingPeriod);
            $quantity = $addon instanceof GymPackageAddon ? max(1, (int) $addon->quantity) : 1;
            $suffix = $billingPeriod === 'yearly' ? '/year' : (string) $definition['price_suffix'];

            // What the gym actually pays for an active add-on is the amount it
            // bought at, which can differ from today's catalogue price.
            $paidUnitMinor = $isActive ? max(0, (int) $addon->unit_amount_pence) : null;
            $paidCurrency = $isActive && trim((string) $addon->currency) !== ''
                ? strtoupper(trim((string) $addon->currency))
                : ($price['currency'] ?? PlatformCurrency::normalize($billingCurrency));

            $rows[] = [
                'key' => $key,
                'title' => (string) $definition['label'],
                'description' => (string) $definition['description'],
                'icon' => (string) ($definition['icon'] ?? 'addon'),
                'category' => (string) ($definition['category'] ?? ''),
                'price_label' => $this->configService->formattedUnitAmountLabel($key, $suffix, $billingCurrency, $billingPeriod),
                'unit_amount_minor' => (int) ($price['unit_amount_minor'] ?? 0),
                'currency' => (string) ($price['currency'] ?? PlatformCurrency::normalize($billingCurrency)),
                'period' => $billingPeriod,
                'eligible' => $eligible,
                'included' => $included,
                'active' => $isActive,
                'availability' => match (true) {
                    $included => 'included',
                    $isActive => 'active',
                    $eligible => 'available',
                    default => 'unavailable',
                },
                'quantity' => $quantity,
                'quantity_based' => $this->configService->usesVariableQuantity($key),
                'configured' => trim($stripePriceId) !== '',
                'stripe_price_id' => trim($stripePriceId),
                'paid_unit_amount_minor' => $paidUnitMinor,
                'paid_total_label' => $paidUnitMinor !== null
                    ? PlatformCurrency::formatMinor($paidUnitMinor * $quantity, $paidCurrency, true).($billingPeriod === 'yearly' ? '/year' : '/month')
                    : '',
                'enable_url' => route('settings.billing.addons.enable', $key),
                'update_url' => route('settings.billing.addons.update', $key),
                'disable_url' => route('settings.billing.addons.disable', $key),
            ];
        }

        return $rows;
    }
}
