<?php

namespace App\Services;

use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Support\Billing\PlatformCurrency;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

class PackageAddonConfigService
{
    public const EXTRA_KIOSK = 'extra_kiosk';

    public const POS = 'pos';

    public const POS_ADDON_LICENSE_LIMIT = 1;

    public const QR_ACCESS = 'qr_access';

    public const FINGERPRINT_ACCESS = 'fingerprint_access';

    public const RFID_ACCESS = 'rfid_access';

    public const BRANDED_APP = 'branded_app';

    public const CUSTOM_WEBSITE = 'custom_website';

    public const TELEPHONE_APP = 'telephone_app';

    public const CLASSES = 'classes';

    // Caps that apply when the classes feature comes from the add-on rather
    // than the gym's package.
    public const CLASSES_ADDON_MAX_TRAINERS = 10;

    public const CLASSES_ADDON_MAX_CLASSES = 35;

    /**
     * Shape of a catalogue row once normalized.
     */
    private const DEFINITION_SHAPE = [
        'key' => '',
        'label' => '',
        'description' => '',
        'stripe_price_id' => '',
        'annual_stripe_price_id' => '',
        'unit_amount_pence' => 0,
        // Minor units; null means "no annual price configured".
        'annual_unit_amount_pence' => null,
        'currency' => PlatformCurrency::DEFAULT,
        'price_suffix' => '/month',
        // Additional platform currencies: ['USD' => ['unit_amount_minor' => 2900, 'stripe_price_id' => '…',
        //   'annual_unit_amount_minor' => 29000, 'annual_stripe_price_id' => '…'], …]
        'prices' => [],
        'category' => 'General',
        'category_tone' => 'blue',
        'icon' => 'addon',
        'grants_feature' => null,
        'eligibility_rule' => PackageAddon::RULE_PAID_PACKAGE,
        'quantity_mode' => PackageAddon::QUANTITY_FIXED,
        'is_active' => true,
        'is_system' => false,
        'sort_order' => 0,
    ];

    /**
     * Only used when the catalogue table is missing — a node part-way through a
     * deploy still needs the shipped add-ons to resolve rather than erroring.
     *
     * @var array<string, array<string, mixed>>
     */
    private const FALLBACK_DEFINITIONS = [
        self::EXTRA_KIOSK => [
            'label' => 'Extra Kiosks Including POS',
            'unit_amount_pence' => 2600,
            'annual_unit_amount_pence' => 26000,
            'price_suffix' => '/month/kiosk',
            'eligibility_rule' => PackageAddon::RULE_EXTRA_KIOSK,
            'quantity_mode' => PackageAddon::QUANTITY_VARIABLE,
            'is_system' => true,
            'sort_order' => 10,
        ],
        self::POS => [
            'label' => 'POS Terminal',
            'unit_amount_pence' => 9900,
            'eligibility_rule' => PackageAddon::RULE_POS,
            'is_system' => true,
            'sort_order' => 20,
        ],
        self::QR_ACCESS => [
            'label' => 'QR Access',
            'description' => 'Let members check in from QR codes on their own device. BYOD required.',
            'unit_amount_pence' => 2200,
            'annual_unit_amount_pence' => 2200,
            'eligibility_rule' => PackageAddon::RULE_ACCESS_QR,
            'is_system' => true,
            'sort_order' => 30,
        ],
        self::FINGERPRINT_ACCESS => [
            'label' => 'Fingerprint Access',
            'description' => 'Enable fingerprint check-in for supported terminals. Fingerprint scanner and internet connection required.',
            'unit_amount_pence' => 2200,
            'annual_unit_amount_pence' => 2200,
            'eligibility_rule' => PackageAddon::RULE_ACCESS_FINGERPRINT,
            'is_system' => true,
            'sort_order' => 40,
        ],
        self::RFID_ACCESS => [
            'label' => 'RFID Access',
            'description' => 'Enable RFID card or fob check-in. Internet connection and custom app required.',
            'unit_amount_pence' => 2200,
            'annual_unit_amount_pence' => 2200,
            'eligibility_rule' => PackageAddon::RULE_ACCESS_RFID,
            'is_system' => true,
            'sort_order' => 50,
        ],
        self::BRANDED_APP => [
            'label' => 'Custom App (Android + iOS + Web)',
            'unit_amount_pence' => 33700,
            'annual_unit_amount_pence' => 337000,
            'eligibility_rule' => PackageAddon::RULE_PAID_PACKAGE,
            'is_system' => true,
            'sort_order' => 60,
        ],
        self::TELEPHONE_APP => [
            'label' => 'Telephone Management App',
            'description' => 'A gym-branded telephone management app across Android, iOS and web. Provisioned manually after purchase.',
            'unit_amount_pence' => 33700,
            'annual_unit_amount_pence' => 337000,
            'eligibility_rule' => PackageAddon::RULE_PAID_PACKAGE,
            'is_system' => true,
            'sort_order' => 80,
        ],
    ];

    private const POS_ELIGIBLE_PACKAGE_CODES = ['basic', 'starter'];

    private const POS_INCLUDED_PACKAGE_CODES = ['growth', 'scale', 'business', 'pro'];

    private const INCLUDED_NON_POS_KIOSK_LIMITS_BY_PACKAGE_CODE = [
        'basic' => 1,
        'starter' => 2,
        'growth' => 3,
        'scale' => 8,
        'business' => 15,
        'pro' => 20,
    ];

    private const INCLUDED_ACCESS_METHODS_BY_PACKAGE_CODE = [
        'basic' => [
            'qr' => false,
            'fingerprint' => false,
            'rfid' => false,
        ],
        'starter' => [
            'qr' => true,
            'fingerprint' => false,
            'rfid' => false,
        ],
        'growth' => [
            'qr' => true,
            'fingerprint' => true,
            'rfid' => false,
        ],
        'scale' => [
            'qr' => true,
            'fingerprint' => true,
            'rfid' => true,
        ],
        'business' => [
            'qr' => true,
            'fingerprint' => true,
            'rfid' => true,
        ],
        'pro' => [
            'qr' => true,
            'fingerprint' => true,
            'rfid' => true,
        ],
    ];

    private const NON_POS_KIOSK_LIMIT_ALIASES = [
        'kiosk_licenses',
        'kiosks_included',
        'included_kiosks',
        'max_kiosks',
        'non_pos_kiosk_licenses',
    ];

    /**
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $resolvedDefinitions = null;

    public function __construct(
        private readonly ServerConnector $serverConnector,
    ) {}

    /**
     * Full catalogue rows, keyed by add-on key. Admin nodes read the catalogue
     * table directly; client nodes pull it from the admin node and mirror it
     * into their own table so every later read is local.
     *
     * @return array<string, array<string, mixed>>
     */
    public function definitions(): array
    {
        if ($this->resolvedDefinitions !== null) {
            return $this->resolvedDefinitions;
        }

        $local = $this->localDefinitions();
        $this->applyRuntimeConfig($local);

        if ($this->shouldUseLocalConfig()) {
            return $this->resolvedDefinitions = $local;
        }

        // The mirror exists precisely so reads stay local; refreshing it is
        // maintenance for a request every few minutes, not a blocking HTTP
        // call to the admin node (15s timeout) plus a burst of mirror writes
        // on every request that resolves a feature — kiosk screens included.
        // An empty mirror still fetches immediately: a freshly launched node
        // must not serve config fallbacks for five minutes.
        if ($this->localMirrorIsPopulated() && ! $this->shouldRefreshRemoteDefinitions()) {
            return $this->resolvedDefinitions = $local;
        }

        $remote = $this->fetchRemoteDefinitions();
        if ($remote === null) {
            return $this->resolvedDefinitions = $local;
        }

        $this->applyRuntimeConfig($remote);
        $this->persistCachedDefinitions($remote);

        return $this->resolvedDefinitions = $remote;
    }

    /**
     * Only the add-ons a gym can actually be sold right now.
     *
     * @return array<string, array<string, mixed>>
     */
    public function activeDefinitions(): array
    {
        return array_filter(
            $this->definitions(),
            static fn (array $definition): bool => (bool) $definition['is_active']
        );
    }

    /**
     * @return array<int, string>
     */
    public function keys(): array
    {
        return array_keys($this->definitions());
    }

    /**
     * @return array<int, string>
     */
    public function activeKeys(): array
    {
        return array_keys($this->activeDefinitions());
    }

    public function definition(string $key): ?array
    {
        return $this->definitions()[$key] ?? null;
    }

    public function usesVariableQuantity(string $key): bool
    {
        return ($this->definition($key)['quantity_mode'] ?? PackageAddon::QUANTITY_FIXED)
            === PackageAddon::QUANTITY_VARIABLE;
    }

    public function grantedFeature(string $key): ?string
    {
        $feature = trim((string) ($this->definition($key)['grants_feature'] ?? ''));

        return $feature !== '' ? $feature : null;
    }

    /**
     * Add-on keys that unlock the given package feature when active.
     *
     * @return array<int, string>
     */
    public function keysGrantingFeature(string $feature): array
    {
        $feature = self::canonicalFeatureKey($feature);
        if ($feature === '') {
            return [];
        }

        // Switched-off add-ons count too. "Available to gyms" only stops new
        // sales; a gym still paying for the add-on keeps what it unlocks, and
        // the caller only grants the feature to a gym with an active paid row.
        $keys = [];
        foreach ($this->definitions() as $key => $definition) {
            if (self::canonicalFeatureKey((string) ($definition['grants_feature'] ?? '')) === $feature) {
                $keys[] = $key;
            }
        }

        return $keys;
    }

    /**
     * Legacy and canonical feature keys name the same thing (the classes
     * add-on grants `classes`; the kiosk checks `classes_enabled`), mirroring
     * GymPackage::hasFeature's aliases so an add-on unlocks both spellings.
     */
    public static function canonicalFeatureKey(string $feature): string
    {
        $feature = trim($feature);

        return match ($feature) {
            'classes_enabled' => 'classes',
            'kiosk_pos_enabled' => 'epos',
            'reports_enabled' => 'reports',
            'reach_enabled' => 'reach',
            'website_enabled' => 'website',
            default => $feature,
        };
    }

    /**
     * The narrow billing projection. Kept for the many callers that only need
     * the Stripe price and amount. Both are for the base currency; pass a
     * currency to addon()/priceFor() for the other platform currencies.
     *
     * @return array<string, array{stripe_price_id: string, annual_stripe_price_id: string, unit_amount_pence: int, annual_unit_amount_pence: int|null, currency: string, prices: array<string, array{unit_amount_minor: int, stripe_price_id: string, annual_unit_amount_minor: int|null, annual_stripe_price_id: string}>}>
     */
    public function resolveConfig(): array
    {
        $config = [];

        foreach ($this->definitions() as $key => $definition) {
            $config[$key] = [
                'stripe_price_id' => (string) $definition['stripe_price_id'],
                'annual_stripe_price_id' => (string) ($definition['annual_stripe_price_id'] ?? ''),
                'unit_amount_pence' => (int) $definition['unit_amount_pence'],
                'annual_unit_amount_pence' => isset($definition['annual_unit_amount_pence']) && is_numeric($definition['annual_unit_amount_pence'])
                    ? (int) $definition['annual_unit_amount_pence']
                    : null,
                'currency' => (string) $definition['currency'],
                'prices' => (array) $definition['prices'],
            ];
        }

        return $config;
    }

    /**
     * Billing projection for one add-on. Without a currency this is the base
     * price; with one, the exact entry for that currency when configured,
     * otherwise the base price (read `currency` from the result). With
     * $period 'yearly' the annual variant is returned instead, and the result
     * is null when the add-on has no annual price configured at all.
     *
     * @return array{stripe_price_id: string, unit_amount_pence: int, currency: string, is_base: bool, period: string, prices: array<string, array{unit_amount_minor: int, stripe_price_id: string, annual_unit_amount_minor: int|null, annual_stripe_price_id: string}>}|null
     */
    public function addon(string $key, ?string $currency = null, string $period = 'monthly'): ?array
    {
        $definition = $this->definition($key);
        if ($definition === null) {
            return null;
        }

        $period = self::normalizePeriod($period);
        $price = $this->priceFor($key, $currency, $period);

        if ($price === null) {
            // Monthly always resolves (the base price is the floor); a null
            // here means the add-on has no annual price configured.
            return null;
        }

        return [
            'stripe_price_id' => $price['stripe_price_id'],
            'unit_amount_pence' => $price['unit_amount_minor'],
            'currency' => $price['currency'],
            'is_base' => $price['is_base'],
            'period' => $period,
            'prices' => (array) $definition['prices'],
        ];
    }

    /**
     * The price a gym billed in $currency pays for this add-on in the given
     * billing period. Falls back to the base price when the currency has no
     * entry — callers must use the returned `currency`, not the requested one.
     * For the 'yearly' period the annual variant is returned, or null when no
     * annual price is configured.
     *
     * @return array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}|null
     */
    public function priceFor(string $key, ?string $currency = null, string $period = 'monthly'): ?array
    {
        $definition = $this->definition($key);
        if ($definition === null) {
            return null;
        }

        if (self::normalizePeriod($period) === 'yearly') {
            return $this->annualPriceFor($definition, $currency);
        }

        $base = strtoupper(trim((string) $definition['currency'])) ?: PlatformCurrency::DEFAULT;
        $requested = strtoupper(trim((string) $currency));

        if ($requested !== '' && $requested !== $base) {
            $entry = ((array) $definition['prices'])[$requested] ?? null;
            if (is_array($entry)) {
                return [
                    'currency' => $requested,
                    'unit_amount_minor' => (int) ($entry['unit_amount_minor'] ?? 0),
                    'stripe_price_id' => trim((string) ($entry['stripe_price_id'] ?? '')),
                    'is_base' => false,
                ];
            }
        }

        return [
            'currency' => $base,
            'unit_amount_minor' => (int) $definition['unit_amount_pence'],
            'stripe_price_id' => trim((string) $definition['stripe_price_id']),
            'is_base' => true,
        ];
    }

    /**
     * The annual price for a normalized definition row: the exact currency
     * entry's annual variant when configured, otherwise the base-currency
     * annual price, otherwise null.
     *
     * @param  array<string, mixed>  $definition
     * @return array{currency: string, unit_amount_minor: int, stripe_price_id: string, is_base: bool}|null
     */
    private function annualPriceFor(array $definition, ?string $currency): ?array
    {
        $base = strtoupper(trim((string) $definition['currency'])) ?: PlatformCurrency::DEFAULT;
        $requested = strtoupper(trim((string) $currency));

        if ($requested !== '' && $requested !== $base) {
            $entry = ((array) $definition['prices'])[$requested] ?? null;
            if (is_array($entry)) {
                $annualAmount = $entry['annual_unit_amount_minor'] ?? null;
                $annualStripePriceId = trim((string) ($entry['annual_stripe_price_id'] ?? ''));

                if ($annualAmount !== null || $annualStripePriceId !== '') {
                    return [
                        'currency' => $requested,
                        'unit_amount_minor' => max(0, (int) ($annualAmount ?? 0)),
                        'stripe_price_id' => $annualStripePriceId,
                        'is_base' => false,
                    ];
                }
            }
        }

        $baseAnnualAmount = $definition['annual_unit_amount_pence'] ?? null;
        $baseAnnualStripePriceId = trim((string) ($definition['annual_stripe_price_id'] ?? ''));

        if (! is_numeric($baseAnnualAmount) && $baseAnnualStripePriceId === '') {
            return null;
        }

        return [
            'currency' => $base,
            'unit_amount_minor' => max(0, (int) ($baseAnnualAmount ?? 0)),
            'stripe_price_id' => $baseAnnualStripePriceId,
            'is_base' => true,
        ];
    }

    /**
     * Whether the add-on has a price configured in exactly this currency
     * (base or additional) for the given billing period.
     */
    public function hasPriceFor(string $key, ?string $currency, string $period = 'monthly'): bool
    {
        $price = $this->priceFor($key, $currency, $period);

        return $price !== null && $price['currency'] === strtoupper(trim((string) $currency));
    }

    /**
     * Base currency first, then every configured additional currency.
     *
     * @return array<int, string>
     */
    public function availableCurrencies(string $key): array
    {
        $definition = $this->definition($key);
        if ($definition === null) {
            return [];
        }

        $base = strtoupper(trim((string) $definition['currency'])) ?: PlatformCurrency::DEFAULT;

        return array_values(array_unique([$base, ...array_keys((array) $definition['prices'])]));
    }

    /**
     * Drop the in-process cache so a write is visible to later reads in the
     * same request.
     */
    public function flush(): void
    {
        $this->resolvedDefinitions = null;
    }

    /**
     * The Stripe price for this add-on in the given currency and billing
     * period. When a currency is given and the add-on has no price in it, this
     * is '' — a subscription cannot mix currencies, so there is nothing to
     * fall back to. The same applies to a yearly price that was never
     * configured: a subscription cannot mix intervals either.
     */
    public function configuredStripePriceId(string $key, ?string $currency = null, string $period = 'monthly'): string
    {
        $price = $this->priceFor($key, $currency, $period);
        if ($price === null) {
            return '';
        }

        $requested = strtoupper(trim((string) $currency));
        if ($requested !== '' && $price['currency'] !== $requested) {
            return '';
        }

        return $price['stripe_price_id'];
    }

    /**
     * Unit amount in minor units (pence/cents) in the given currency, falling
     * back to the base price when the currency has no entry.
     */
    public function unitAmountPence(string $key, ?string $currency = null, string $period = 'monthly'): int
    {
        return (int) ($this->priceFor($key, $currency, $period)['unit_amount_minor'] ?? 0);
    }

    public function unitAmountMinor(string $key, ?string $currency = null, string $period = 'monthly'): int
    {
        return $this->unitAmountPence($key, $currency, $period);
    }

    /**
     * "£29/month/kiosk", "$29/month", "$260/year/kiosk". Falls back to the
     * base currency's price (with its own symbol) when the requested currency
     * has none. With $period 'yearly' the annual amount is used; callers
     * should pass a yearly suffix (e.g. '/year') to match.
     */
    public function formattedUnitAmountLabel(string $key, string $suffix = '', ?string $currency = null, string $period = 'monthly'): string
    {
        $price = $this->priceFor($key, $currency, $period);
        if ($price === null) {
            return '';
        }

        return PlatformCurrency::formatMinor($price['unit_amount_minor'], $price['currency'], true).$suffix;
    }

    /**
     * 'monthly' unless the period clearly says yearly.
     */
    public static function normalizePeriod(string $period): string
    {
        return in_array(strtolower(trim($period)), ['yearly', 'annual', 'annually'], true)
            ? 'yearly'
            : 'monthly';
    }

    public function packageCodeIncludesPos(?string $packageCode): bool
    {
        return in_array($this->normalizePackageCode($packageCode), self::POS_INCLUDED_PACKAGE_CODES, true);
    }

    public function packageCodeCanBuyPos(?string $packageCode): bool
    {
        return in_array($this->normalizePackageCode($packageCode), self::POS_ELIGIBLE_PACKAGE_CODES, true);
    }

    public function packageCanBuyPos(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        return (bool) $package->is_active
            && (float) $package->price > 0
            && $this->packageCodeCanBuyPos($package->code);
    }

    public function packageIncludesPos(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        if ($this->packageCodeCanBuyPos($package->code)) {
            return false;
        }

        if ($this->packageCodeIncludesPos($package->code)) {
            return true;
        }

        if (! ($package->hasFeature('kiosk_pos_enabled') || $package->hasFeature('epos'))) {
            return false;
        }

        $licenseLimit = $package->limit('kiosk_pos_licenses');

        return $licenseLimit === null || $licenseLimit > 0;
    }

    /**
     * Every extra kiosk also adds one POS terminal (Gym::kioskLicenseLimit),
     * so a plan that includes POS or can buy it may buy extra kiosks even
     * without the kiosk feature. That is how a gym gets a second POS terminal:
     * the POS add-on itself is one licence.
     */
    public function packageCanBuyExtraKiosk(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        if (! (bool) $package->is_active || (float) $package->price <= 0) {
            return false;
        }

        return $package->hasFeature('kiosk')
            || $this->packageIncludesPos($package)
            || $this->packageCodeCanBuyPos($package->code);
    }

    public function packageIncludedNonPosKioskLimit(?GymPackage $package): ?int
    {
        if (! $package instanceof GymPackage) {
            return 0;
        }

        $limits = is_array($package->limits) ? $package->limits : [];
        foreach (self::NON_POS_KIOSK_LIMIT_ALIASES as $key) {
            $value = data_get($limits, $key);
            if ($value === null || $value === '') {
                continue;
            }

            return is_numeric($value)
                ? max(0, (int) $value)
                : null;
        }

        $packageCode = $this->normalizePackageCode($package->code);
        $explicitTerminalLimits = [];
        foreach ([
            'kiosk_signin_register_enabled' => 'kiosk_signin_register_licenses',
            'kiosk_signout_enabled' => 'kiosk_signout_licenses',
            'kiosk_register_enabled' => 'kiosk_register_licenses',
        ] as $featureKey => $limitKey) {
            if (! $package->hasFeature($featureKey)) {
                continue;
            }

            $limit = $package->limit($limitKey);
            if ($limit === null) {
                return null;
            }

            // GymPackage::limit() preserves the legacy contract where the
            // old aggregate `kiosk` feature includes one terminal even when
            // the newer per-terminal limit keys have not been persisted.
            $explicitTerminalLimits[] = max(0, $limit);
        }

        if ($explicitTerminalLimits !== []) {
            if (count($explicitTerminalLimits) === 1) {
                return $explicitTerminalLimits[0];
            }

            if (array_key_exists($packageCode, self::INCLUDED_NON_POS_KIOSK_LIMITS_BY_PACKAGE_CODE)) {
                return self::INCLUDED_NON_POS_KIOSK_LIMITS_BY_PACKAGE_CODE[$packageCode];
            }

            return max($explicitTerminalLimits);
        }

        if (array_key_exists($packageCode, self::INCLUDED_NON_POS_KIOSK_LIMITS_BY_PACKAGE_CODE)) {
            return self::INCLUDED_NON_POS_KIOSK_LIMITS_BY_PACKAGE_CODE[$packageCode];
        }

        return 0;
    }

    public function packageCanBuyAccessMethod(?GymPackage $package, string $method): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        $includedKioskLimit = $this->packageIncludedNonPosKioskLimit($package);

        if (! (bool) $package->is_active || (float) $package->price <= 0) {
            return false;
        }

        if ($includedKioskLimit !== null && $includedKioskLimit <= 0) {
            return false;
        }

        return ! $this->packageIncludesAccessMethod($package, $method);
    }

    public function accessMethodForAddonKey(string $addonKey): ?string
    {
        return match ($addonKey) {
            self::QR_ACCESS => 'qr',
            self::FINGERPRINT_ACCESS => 'fingerprint',
            self::RFID_ACCESS => 'rfid',
            default => null,
        };
    }

    public function addonKeyForAccessMethod(string $method): ?string
    {
        return match ($this->normalizeAccessMethod($method)) {
            'qr' => self::QR_ACCESS,
            'fingerprint' => self::FINGERPRINT_ACCESS,
            'rfid' => self::RFID_ACCESS,
            default => null,
        };
    }

    public function packageIncludesAllAccessMethods(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        return $this->packageIncludesAccessMethod($package, 'qr')
            && $this->packageIncludesAccessMethod($package, 'fingerprint')
            && $this->packageIncludesAccessMethod($package, 'rfid');
    }

    public function packageCanBuyBrandedApp(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        return (bool) $package->is_active
            && (float) $package->price > 0;
    }

    /**
     * Whether this package may purchase the given add-on, dispatching on the
     * catalogue's eligibility rule.
     */
    public function packageCanBuy(?GymPackage $package, string $key): bool
    {
        $definition = $this->definition($key);
        if ($definition === null || ! (bool) $definition['is_active']) {
            return false;
        }

        return match ((string) $definition['eligibility_rule']) {
            PackageAddon::RULE_EXTRA_KIOSK => $this->packageCanBuyExtraKiosk($package),
            PackageAddon::RULE_POS => $this->packageCanBuyPos($package),
            PackageAddon::RULE_ACCESS_QR => $this->packageCanBuyAccessMethod($package, 'qr'),
            PackageAddon::RULE_ACCESS_FINGERPRINT => $this->packageCanBuyAccessMethod($package, 'fingerprint'),
            PackageAddon::RULE_ACCESS_RFID => $this->packageCanBuyAccessMethod($package, 'rfid'),
            default => $this->packageCanBuyPaidAddon($package, $definition),
        };
    }

    /**
     * Whether the package already bundles what this add-on sells, in which case
     * it is shown as included rather than purchasable.
     */
    public function packageIncludes(?GymPackage $package, string $key): bool
    {
        $definition = $this->definition($key);
        if ($definition === null || ! $package instanceof GymPackage) {
            return false;
        }

        return match ((string) $definition['eligibility_rule']) {
            PackageAddon::RULE_POS => $this->packageIncludesPos($package),
            PackageAddon::RULE_ACCESS_QR => $this->packageIncludesAccessMethod($package, 'qr'),
            PackageAddon::RULE_ACCESS_FINGERPRINT => $this->packageIncludesAccessMethod($package, 'fingerprint'),
            PackageAddon::RULE_ACCESS_RFID => $this->packageIncludesAccessMethod($package, 'rfid'),
            default => $this->packageGrantsFeatureItself($package, $definition),
        };
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function packageCanBuyPaidAddon(?GymPackage $package, array $definition): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        if (! (bool) $package->is_active || (float) $package->price <= 0) {
            return false;
        }

        // Nothing to sell if the package already bundles the feature.
        return ! $this->packageGrantsFeatureItself($package, $definition);
    }

    /**
     * @param  array<string, mixed>  $definition
     */
    private function packageGrantsFeatureItself(GymPackage $package, array $definition): bool
    {
        $feature = trim((string) ($definition['grants_feature'] ?? ''));

        return $feature !== '' && $package->hasFeature($feature);
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function localDefinitions(): array
    {
        if (! PackageAddon::storageReady()) {
            return $this->fallbackDefinitions();
        }

        try {
            $rows = PackageAddon::query()->ordered()->get();
        } catch (\Throwable $e) {
            Log::warning('Failed to read the package add-on catalogue', [
                'message' => $e->getMessage(),
            ]);

            return $this->fallbackDefinitions();
        }

        if ($rows->isEmpty()) {
            return $this->fallbackDefinitions();
        }

        $definitions = [];
        foreach ($rows as $row) {
            $definitions[(string) $row->key] = $this->normalizeDefinition((string) $row->key, $row->toArray());
        }

        return $definitions;
    }

    /**
     * @return array<string, array<string, mixed>>
     */
    private function fallbackDefinitions(): array
    {
        $definitions = [];

        foreach (self::FALLBACK_DEFINITIONS as $key => $definition) {
            $annualAmountSetting = $this->settingString("services.package_addons.{$key}.annual_unit_amount_pence");

            $definitions[$key] = $this->normalizeDefinition($key, [
                ...$definition,
                // A node without the catalogue table may still have the legacy
                // per-key settings rows written by an older admin release.
                'stripe_price_id' => $this->settingString("services.package_addons.{$key}.stripe_price_id"),
                'annual_stripe_price_id' => $this->settingString("services.package_addons.{$key}.annual_stripe_price_id"),
                'unit_amount_pence' => $this->settingInteger(
                    "services.package_addons.{$key}.unit_amount_pence",
                    (int) $definition['unit_amount_pence']
                ),
                'annual_unit_amount_pence' => $annualAmountSetting !== '' && is_numeric($annualAmountSetting)
                    ? max(0, (int) $annualAmountSetting)
                    : ($definition['annual_unit_amount_pence'] ?? null),
                'prices' => $this->settingJson("services.package_addons.{$key}.prices"),
            ]);
        }

        return $definitions;
    }

    /**
     * @return array<string, array<string, mixed>>|null
     */
    private function fetchRemoteDefinitions(): ?array
    {
        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->get('/api/internal/config/package-addons');
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch package add-on config from admin node', [
                'message' => $e->getMessage(),
            ]);

            return null;
        }

        if (! $response->successful() || ! (bool) $response->json('success')) {
            Log::warning('Admin node returned non-success package add-on config response', [
                'status' => $response->status(),
                'message' => (string) ($response->json('message') ?? 'unknown error'),
            ]);

            return null;
        }

        $payload = $response->json('package_addons');
        if (! is_array($payload) || $payload === []) {
            Log::warning('Admin node package add-on config response missing package_addons payload');

            return null;
        }

        $definitions = [];
        foreach ($payload as $key => $row) {
            $key = trim((string) $key);
            if ($key === '' || ! is_array($row)) {
                continue;
            }

            $definitions[$key] = $this->normalizeDefinition($key, $row);
        }

        return $definitions === [] ? null : $definitions;
    }

    /**
     * Fill a partial row out to the full shape. An admin node running an older
     * release serves only {stripe_price_id, unit_amount_pence}, so the shipped
     * fallback supplies whatever presentation fields are missing.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function normalizeDefinition(string $key, array $row): array
    {
        $fallback = self::FALLBACK_DEFINITIONS[$key] ?? [];
        $merged = [...self::DEFINITION_SHAPE, ...$fallback, ...$row];

        $grantsFeature = trim((string) ($merged['grants_feature'] ?? ''));
        $label = trim((string) $merged['label']);
        $amount = $merged['unit_amount_pence'];
        $annualAmount = $merged['annual_unit_amount_pence'] ?? null;
        $currency = strtoupper(trim((string) $merged['currency'])) ?: PlatformCurrency::DEFAULT;

        return [
            'key' => $key,
            'label' => $label !== '' ? $label : $key,
            'description' => (string) ($merged['description'] ?? ''),
            'stripe_price_id' => trim((string) ($merged['stripe_price_id'] ?? '')),
            'annual_stripe_price_id' => trim((string) ($merged['annual_stripe_price_id'] ?? '')),
            'unit_amount_pence' => max(0, is_numeric($amount) ? (int) $amount : 0),
            'annual_unit_amount_pence' => is_numeric($annualAmount) ? max(0, (int) $annualAmount) : null,
            'currency' => $currency,
            'price_suffix' => (string) $merged['price_suffix'],
            'prices' => PackageAddon::normalizePrices($merged['prices'] ?? [], $currency),
            'category' => (string) $merged['category'],
            'category_tone' => (string) $merged['category_tone'],
            'icon' => (string) $merged['icon'],
            'grants_feature' => $grantsFeature !== '' ? $grantsFeature : null,
            'eligibility_rule' => (string) $merged['eligibility_rule'],
            'quantity_mode' => $merged['quantity_mode'] === PackageAddon::QUANTITY_VARIABLE
                ? PackageAddon::QUANTITY_VARIABLE
                : PackageAddon::QUANTITY_FIXED,
            'is_active' => (bool) $merged['is_active'],
            'is_system' => (bool) $merged['is_system'],
            'sort_order' => (int) $merged['sort_order'],
        ];
    }

    private function shouldUseLocalConfig(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }

    private function localMirrorIsPopulated(): bool
    {
        try {
            return PackageAddon::storageReady() && PackageAddon::query()->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * One refresh per five minutes across the whole node. A broken cache
     * store answers "no": the mirror keeps serving and a stale catalogue for
     * a while beats hammering the admin node from every request.
     */
    private function shouldRefreshRemoteDefinitions(): bool
    {
        try {
            return Cache::add('package_addons:catalogue-refresh', 1, 300);
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * @param  array<string, array<string, mixed>>  $definitions
     */
    private function applyRuntimeConfig(array $definitions): void
    {
        $runtime = [];

        foreach ($definitions as $key => $definition) {
            $runtime["services.package_addons.{$key}.stripe_price_id"] = $definition['stripe_price_id'];
            $runtime["services.package_addons.{$key}.annual_stripe_price_id"] = $definition['annual_stripe_price_id'] ?? '';
            $runtime["services.package_addons.{$key}.unit_amount_pence"] = $definition['unit_amount_pence'];
            $runtime["services.package_addons.{$key}.annual_unit_amount_pence"] = $definition['annual_unit_amount_pence'] ?? null;
            $runtime["services.package_addons.{$key}.prices"] = $definition['prices'];
        }

        config($runtime);
    }

    /**
     * Mirror the admin node's catalogue locally so subsequent reads on this
     * client node never depend on the admin node being reachable.
     *
     * @param  array<string, array<string, mixed>>  $definitions
     */
    private function persistCachedDefinitions(array $definitions): void
    {
        foreach ($definitions as $key => $definition) {
            Setting::set("services.package_addons.{$key}.stripe_price_id", $definition['stripe_price_id']);
            Setting::set("services.package_addons.{$key}.annual_stripe_price_id", (string) ($definition['annual_stripe_price_id'] ?? ''));
            Setting::set("services.package_addons.{$key}.unit_amount_pence", $definition['unit_amount_pence'], 'integer');
            Setting::set("services.package_addons.{$key}.annual_unit_amount_pence", $definition['annual_unit_amount_pence'] ?? '', $definition['annual_unit_amount_pence'] === null ? 'string' : 'integer');
            Setting::set("services.package_addons.{$key}.prices", $definition['prices'], 'json');
        }

        if (! PackageAddon::storageReady()) {
            return;
        }

        // Nodes mid-deploy may not have the annual columns yet; mirror the
        // rest of the row rather than failing the whole write.
        $hasAnnualColumns = $this->annualPricingColumnsReady();

        try {
            foreach ($definitions as $key => $definition) {
                $attributes = array_diff_key($definition, ['key' => null]);
                if (! $hasAnnualColumns) {
                    unset($attributes['annual_unit_amount_pence'], $attributes['annual_stripe_price_id']);
                }

                PackageAddon::query()->updateOrCreate(
                    ['key' => $key],
                    $attributes,
                );
            }

            // Add-ons retired on the admin node must stop being sellable here.
            PackageAddon::query()
                ->whereNotIn('key', array_keys($definitions))
                ->update(['is_active' => false]);
        } catch (\Throwable $e) {
            Log::warning('Failed to mirror the package add-on catalogue locally', [
                'message' => $e->getMessage(),
            ]);
        }
    }

    private static ?bool $resolvedAnnualPricingColumns = null;

    /**
     * Whether the catalogue table on this node has the annual pricing columns
     * (false mid-deploy, before the schema migration has run here).
     */
    private function annualPricingColumnsReady(): bool
    {
        if (self::$resolvedAnnualPricingColumns !== null) {
            return self::$resolvedAnnualPricingColumns;
        }

        try {
            $model = new PackageAddon();

            return self::$resolvedAnnualPricingColumns =
                \Illuminate\Support\Facades\Schema::connection($model->getConnectionName())
                    ->hasColumn($model->getTable(), 'annual_unit_amount_pence');
        } catch (\Throwable) {
            return self::$resolvedAnnualPricingColumns = false;
        }
    }

    private function settingString(string $key, string $fallback = ''): string
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return trim((string) Setting::get($key, ''));
            }
        } catch (\Throwable) {
            // Fall back to the default config.
        }

        return trim($fallback);
    }

    private function settingInteger(string $key, int $fallback = 0): int
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                return max(0, (int) Setting::get($key, $fallback));
            }
        } catch (\Throwable) {
            // Fall back to the default config.
        }

        return max(0, $fallback);
    }

    /**
     * @return array<string, mixed>
     */
    private function settingJson(string $key): array
    {
        try {
            if (Setting::query()->where('key', $key)->exists()) {
                $value = Setting::get($key, []);
                if (is_string($value)) {
                    $value = json_decode($value, true);
                }

                return is_array($value) ? $value : [];
            }
        } catch (\Throwable) {
            // Fall back to the default config.
        }

        return [];
    }

    private function normalizePackageCode(?string $packageCode): string
    {
        return strtolower(trim((string) $packageCode));
    }

    public function packageUsesAccessMethodAddons(?GymPackage $package): bool
    {
        if (! $package instanceof GymPackage) {
            return false;
        }

        $packageCode = $this->normalizePackageCode($package->code);

        return array_key_exists($packageCode, self::INCLUDED_ACCESS_METHODS_BY_PACKAGE_CODE)
            && ! $this->packageIncludesAllAccessMethods($package);
    }

    public function packageIncludesAccessMethod(GymPackage $package, string $method): bool
    {
        $normalizedMethod = $this->normalizeAccessMethod($method);
        $packageCode = $this->normalizePackageCode($package->code);

        if (array_key_exists($packageCode, self::INCLUDED_ACCESS_METHODS_BY_PACKAGE_CODE)) {
            return (bool) (self::INCLUDED_ACCESS_METHODS_BY_PACKAGE_CODE[$packageCode][$normalizedMethod] ?? false);
        }

        $features = is_array($package->features) ? $package->features : [];

        return match ($normalizedMethod) {
            'qr' => $package->hasFeature('kiosk_qr_code') || (bool) data_get($features, 'access_qr', false),
            'fingerprint' => $package->hasFeature('fingerprint') || (bool) data_get($features, 'access_fingerprint', false),
            'rfid' => $package->hasFeature('kiosk_rfid'),
            default => false,
        };
    }

    private function normalizeAccessMethod(string $method): string
    {
        return match (strtolower(trim($method))) {
            'qr_code', 'qr-access', 'qr_access' => 'qr',
            'fingerprint-access', 'fingerprint_access' => 'fingerprint',
            'rfid-access', 'rfid_access' => 'rfid',
            default => strtolower(trim($method)),
        };
    }
}
