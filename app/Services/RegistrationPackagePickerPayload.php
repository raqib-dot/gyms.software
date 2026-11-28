<?php

namespace App\Services;

use App\Models\GymPackage;
use App\Support\Billing\OnboardingCommitmentFee;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Step 4 of the owner signup: "Choose your launch package".
 *
 * Everything the page prints comes from the live catalogue (gym_packages and
 * package_addons rows) and OnboardingCommitmentFee. Every money label is
 * printed in the currency the price actually resolved to, which is the base
 * currency when the catalogue has no entry in the visitor's currency, and a
 * price is only "buyable" when it resolved in the billing currency and has a
 * Stripe price id, since the recurring subscription cannot mix currencies.
 */
class RegistrationPackagePickerPayload
{
    /**
     * The add-ons sold at signup, in the order the tiles are shown. POS is
     * not sold on its own (it ships with extra kiosks) and Classes is not
     * sold at signup, so neither is listed.
     *
     * @var array<int, string>
     */
    public const ADDON_TILE_ORDER = [
        PackageAddonConfigService::EXTRA_KIOSK,
        PackageAddonConfigService::CUSTOM_WEBSITE,
        PackageAddonConfigService::QR_ACCESS,
        PackageAddonConfigService::FINGERPRINT_ACCESS,
        PackageAddonConfigService::RFID_ACCESS,
        PackageAddonConfigService::BRANDED_APP,
        PackageAddonConfigService::TELEPHONE_APP,
    ];

    private const VARIABLE_MAX_QUANTITY = 99;

    public function __construct(
        private readonly PackageAddonConfigService $addons,
    ) {}

    /**
     * @param  Collection<int, GymPackage>  $packages  Public packages, already sorted by price in the billing currency.
     * @return array<string, mixed>
     */
    public function build(
        Collection $packages,
        string $billingCurrency,
        bool $currencyLocked,
        ?int $requestedPackageId,
        bool $platformBillingEnabled,
        int $trialDays = 14,
    ): array {
        $currency = (string) PlatformCurrency::normalize($billingCurrency);
        $packages = $packages->filter(static fn ($package): bool => $package instanceof GymPackage)->values();

        $recommendedPackageId = $this->recommendedPackageId($packages, $requestedPackageId);
        $addonTiles = $this->addonTiles($currency);
        $tileKeys = array_map(static fn (array $tile): string => $tile['key'], $addonTiles);

        $packageRows = $packages
            ->map(fn (GymPackage $package): array => $this->packageRow($package, $currency, $recommendedPackageId, $tileKeys))
            ->all();

        // The Monthly/Yearly switch is only worth showing when a plan can
        // really be bought yearly, and the saving is only quoted for those.
        $anyAnnual = false;
        $savings = null;
        foreach ($packageRows as $row) {
            if ($row['yearly'] === null || ! $row['yearly']['buyable']) {
                continue;
            }

            $anyAnnual = true;

            // A plan that is billed yearly to begin with has one price, so
            // there is nothing to compare it against.
            $yearOfMonths = 12 * $row['monthly']['priceMinor'];
            if (
                $row['basePeriod'] === 'yearly'
                || $yearOfMonths <= 0
                || $row['monthly']['currency'] !== $row['yearly']['currency']
            ) {
                continue;
            }

            // Whole numbers throughout: (1 - 0.8) * 100 is 19.99... in floats.
            $percent = intdiv(($yearOfMonths - $row['yearly']['priceMinor']) * 100, $yearOfMonths);
            if ($percent >= 1 && ($savings === null || $percent > $savings)) {
                $savings = $percent;
            }
        }

        return [
            'currency' => [
                'code' => $currency,
                'symbol' => PlatformCurrency::symbol($currency),
                'locale' => PlatformCurrency::locale($currency),
                'locked' => $currencyLocked,
                'options' => array_values(array_map(static fn (array $option): array => [
                    'code' => $option['code'],
                    'symbol' => $option['symbol'],
                    'name' => $option['name'],
                ], PlatformCurrency::options())),
            ],
            'trial' => [
                'days' => $trialDays,
                'feeLabel' => OnboardingCommitmentFee::label($currency),
                'feeMinor' => OnboardingCommitmentFee::minor($currency),
                'firstChargeDate' => now()->addDays($trialDays)->format('j M Y'),
            ],
            'billing' => [
                'platformEnabled' => $platformBillingEnabled,
                'anyAnnual' => $anyAnnual,
                'savingsPercent' => $savings,
            ],
            'recommendedPackageId' => $recommendedPackageId,
            'packages' => $packageRows,
            'addons' => $addonTiles,
        ];
    }

    /**
     * Whether the signup may add this add-on to the chosen package. Mirrors
     * the checkout's own check so the page never offers what the POST then
     * refuses, and never sells what the package already comes with.
     */
    public function packageCanBuyAddon(GymPackage $package, string $addonKey): bool
    {
        if ($this->addons->packageIncludes($package, $addonKey)) {
            return false;
        }

        return match ($addonKey) {
            PackageAddonConfigService::EXTRA_KIOSK => $this->addons->packageCanBuyExtraKiosk($package),
            PackageAddonConfigService::POS => $this->addons->packageCanBuyPos($package),
            PackageAddonConfigService::QR_ACCESS => $this->addons->packageCanBuyAccessMethod($package, 'qr'),
            PackageAddonConfigService::FINGERPRINT_ACCESS => $this->addons->packageCanBuyAccessMethod($package, 'fingerprint'),
            PackageAddonConfigService::RFID_ACCESS => $this->addons->packageCanBuyAccessMethod($package, 'rfid'),
            PackageAddonConfigService::BRANDED_APP,
            PackageAddonConfigService::TELEPHONE_APP => $this->addons->packageCanBuyBrandedApp($package),
            default => $this->addons->packageCanBuy($package, $addonKey),
        };
    }

    /**
     * The requested package wins; otherwise the middle-priced plan when there
     * are three or more, else the first.
     *
     * @param  Collection<int, GymPackage>  $packages
     */
    private function recommendedPackageId(Collection $packages, ?int $requestedPackageId): ?int
    {
        if ($packages->isEmpty()) {
            return null;
        }

        if ($requestedPackageId !== null) {
            $requested = $packages->first(static fn (GymPackage $package): bool => (int) $package->id === $requestedPackageId);
            if ($requested instanceof GymPackage) {
                return (int) $requested->id;
            }
        }

        $index = $packages->count() >= 3 ? 1 : 0;

        return (int) $packages->get($index)->id;
    }

    /**
     * @param  array<int, string>  $tileKeys
     * @return array<string, mixed>
     */
    private function packageRow(GymPackage $package, string $currency, ?int $recommendedPackageId, array $tileKeys): array
    {
        // Same lookups the checkout makes. A package that is billed yearly to
        // begin with serves its one price for both periods, and basePeriod
        // tells the page that price is per year.
        $basePeriod = strtolower(trim((string) $package->billing_period)) === 'yearly' ? 'yearly' : 'monthly';
        $monthly = $this->packagePeriodPrice($package->priceFor($currency), $currency);
        $yearly = $this->packagePeriodPrice($package->priceForPeriod($currency, 'yearly'), $currency);

        // A yearly price that only exists in another currency than the
        // monthly one cannot be bought here, and printing it would put two
        // currencies on one card. The plan reads as monthly only instead.
        if ($yearly !== null && $yearly['currency'] !== $monthly['currency']) {
            $yearly = null;
        }

        $addons = [];
        foreach ($tileKeys as $key) {
            $addons[$key] = [
                'canBuy' => $this->packageCanBuyAddon($package, $key),
                'included' => $this->addons->packageIncludes($package, $key),
            ];
        }

        return [
            'id' => (int) $package->id,
            'code' => (string) ($package->code ?? ''),
            'name' => (string) ($package->name ?? ''),
            'description' => trim((string) ($package->description ?? '')),
            'icon' => $this->packageIcon($package),
            'recommended' => $recommendedPackageId !== null && (int) $package->id === $recommendedPackageId,
            'basePeriod' => $basePeriod,
            'monthly' => $monthly,
            'yearly' => $yearly,
            'features' => $this->packageFeatures($package, $currency),
            'addons' => $addons,
        ];
    }

    /**
     * @param  array{currency: string, price: float, stripe_price_id: string, is_base: bool}|null  $price
     * @return array{priceMinor: int, priceLabel: string, currency: string, stripePriceId: string, buyable: bool}|null
     */
    private function packagePeriodPrice(?array $price, string $billingCurrency): ?array
    {
        if ($price === null) {
            return null;
        }

        $resolvedCurrency = strtoupper((string) $price['currency']);
        $stripePriceId = trim((string) ($price['stripe_price_id'] ?? ''));

        return [
            'priceMinor' => (int) round(((float) $price['price']) * 100),
            'priceLabel' => PlatformCurrency::format((float) $price['price'], $resolvedCurrency),
            'currency' => $resolvedCurrency,
            'stripePriceId' => $stripePriceId,
            'buyable' => $resolvedCurrency === $billingCurrency && $stripePriceId !== '',
        ];
    }

    private function packageIcon(GymPackage $package): string
    {
        $haystack = Str::lower(trim((string) ($package->code ?? '')).' '.trim((string) ($package->name ?? '')));

        return match (true) {
            str_contains($haystack, 'basic'), str_contains($haystack, 'starter') => 'briefcase',
            str_contains($haystack, 'scale'), str_contains($haystack, 'growth') => 'chart',
            str_contains($haystack, 'pro'), str_contains($haystack, 'business') => 'crown',
            default => 'badge',
        };
    }

    /**
     * @return array<int, array{key: string, label: string, value: string, included: bool|null, dataFeature: string|null}>
     */
    private function packageFeatures(GymPackage $package, string $currency): array
    {
        $hasClasses = $package->hasFeature('classes_enabled');
        $hasReports = $package->hasFeature('reports_enabled');
        $hasReach = $package->hasFeature('reach_enabled');

        // POS is not sold on its own at signup: it comes with every extra
        // kiosk, so a plan that can buy kiosks shows the kiosk price here.
        $extraKioskLine = $this->addonPriceLine(PackageAddonConfigService::EXTRA_KIOSK, '/month/kiosk', $currency);
        $canBuyKiosks = $extraKioskLine !== null && $this->addons->packageCanBuyExtraKiosk($package);

        $kioskLimit = $this->addons->packageIncludedNonPosKioskLimit($package);
        $kioskRow = $kioskLimit !== null && (int) $kioskLimit <= 0 && $canBuyKiosks
            ? ['value' => $extraKioskLine, 'included' => null]
            : $this->limitRow($kioskLimit);

        $posIncluded = $this->addons->packageIncludesPos($package);
        $posRow = match (true) {
            $posIncluded => ['value' => 'Included', 'included' => true],
            $canBuyKiosks => ['value' => $extraKioskLine, 'included' => null],
            default => ['value' => 'Not included', 'included' => false],
        };

        return [
            ['key' => 'members', 'label' => 'Members', 'dataFeature' => null, ...$this->limitRow($package->limit('max_members'))],
            ['key' => 'classes', 'label' => 'Classes', 'dataFeature' => null, ...$this->toggleRow($hasClasses)],
            ['key' => 'reports', 'label' => 'Reports', 'dataFeature' => null, ...$this->toggleRow($hasReports)],
            ['key' => 'staff', 'label' => 'Staff Accounts', 'dataFeature' => null, ...$this->limitRow($package->limit('max_trainers'), '1')],
            ['key' => 'kiosks', 'label' => 'Kiosks', 'dataFeature' => 'kiosks-included', ...$kioskRow],
            ['key' => 'automations', 'label' => 'Automations', 'dataFeature' => $hasReach ? 'marketing-reach' : null, ...$this->toggleRow($hasReach)],
            ['key' => 'pos', 'label' => 'POS', 'dataFeature' => null, ...$posRow],
        ];
    }

    /**
     * @return array{value: string, included: bool}
     */
    private function toggleRow(bool $included): array
    {
        return ['value' => $included ? 'Included' : 'Not included', 'included' => $included];
    }

    /**
     * A numeric limit as the card prints it: null is "Unlimited", zero is the
     * zero label (which reads as not included unless told otherwise).
     *
     * @return array{value: string, included: bool}
     */
    private function limitRow(?int $limit, string $zeroLabel = 'Not included'): array
    {
        if ($limit === null) {
            return ['value' => 'Unlimited', 'included' => true];
        }

        if ($limit <= 0) {
            return ['value' => $zeroLabel, 'included' => $zeroLabel !== 'Not included'];
        }

        return ['value' => number_format($limit), 'included' => true];
    }

    /**
     * "Add-on – $26/month/kiosk", in the currency the price resolved to.
     */
    private function addonPriceLine(string $addonKey, string $suffix, string $currency): ?string
    {
        if (! isset($this->addons->activeDefinitions()[$addonKey])) {
            return null;
        }

        $label = $this->addons->formattedUnitAmountLabel($addonKey, $suffix, $currency);

        return $label !== '' ? 'Add-on – '.$label : null;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function addonTiles(string $currency): array
    {
        $definitions = $this->addons->activeDefinitions();
        $tiles = [];

        foreach (self::ADDON_TILE_ORDER as $key) {
            $definition = $definitions[$key] ?? null;
            if (! is_array($definition)) {
                continue;
            }

            $monthly = $this->addonPeriodPrice($this->addons->priceFor($key, $currency, 'monthly'), $currency, '/month');
            if ($monthly === null) {
                continue;
            }

            // As with plans: a yearly price in another currency than the
            // monthly one reads as "no yearly price" here.
            $yearly = $this->addonPeriodPrice($this->addons->priceFor($key, $currency, 'yearly'), $currency, '/year');
            if ($yearly !== null && $yearly['currency'] !== $monthly['currency']) {
                $yearly = null;
            }

            // The checkout only takes a quantity for extra kiosks; every
            // other add-on is billed as one whatever is posted.
            $variable = $key === PackageAddonConfigService::EXTRA_KIOSK
                && $this->addons->usesVariableQuantity($key);

            $tiles[] = [
                'key' => $key,
                'label' => trim((string) ($definition['label'] ?? '')),
                'description' => trim((string) ($definition['description'] ?? '')),
                'icon' => trim((string) ($definition['icon'] ?? '')) ?: 'addon',
                'variableQuantity' => $variable,
                'maxQuantity' => $variable ? self::VARIABLE_MAX_QUANTITY : 1,
                'unitLabel' => $variable ? 'per kiosk' : null,
                'monthly' => $monthly,
                'yearly' => $yearly,
            ];
        }

        return $tiles;
    }

    /**
     * @param  array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}|null  $price
     * @return array{unitMinor: int, label: string, currency: string, stripePriceId: string, buyable: bool}|null
     */
    private function addonPeriodPrice(?array $price, string $billingCurrency, string $suffix): ?array
    {
        if ($price === null) {
            return null;
        }

        $resolvedCurrency = strtoupper((string) $price['currency']);
        $unitMinor = (int) $price['unit_amount_minor'];
        $stripePriceId = trim((string) ($price['stripe_price_id'] ?? ''));

        return [
            'unitMinor' => $unitMinor,
            'label' => PlatformCurrency::formatMinor($unitMinor, $resolvedCurrency, true).$suffix,
            'currency' => $resolvedCurrency,
            'stripePriceId' => $stripePriceId,
            'buyable' => $resolvedCurrency === $billingCurrency && $stripePriceId !== '',
        ];
    }
}
