<?php

namespace App\Models;

use App\Support\Billing\PlatformCurrency;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;

class GymPackage extends Model
{
    use HasFactory;

    protected $fillable = [
        'code',
        'name',
        'description',
        'display_order',
        'is_active',
        'is_public',
        'currency',
        'price',
        'billing_period',
        'stripe_price_id',
        'annual_price',
        'annual_stripe_price_id',
        'prices',
        'features',
        'limits',
    ];

    protected function casts(): array
    {
        return [
            'is_active' => 'boolean',
            'is_public' => 'boolean',
            'price' => 'decimal:2',
            'annual_price' => 'decimal:2',
            'prices' => 'array',
            // Deliberately absent from $fillable: the archive is written once by
            // the USD migration and must survive every later admin save.
            'legacy_stripe_price_ids' => 'array',
            'features' => 'array',
            'limits' => 'array',
        ];
    }

    public function scopeActive($query)
    {
        return $query->where('is_active', true);
    }

    // ------------------------------------------------------------------
    // Multi-currency pricing
    //
    // price/currency/stripe_price_id are the base price (GBP on the shipped
    // catalogue). `prices` holds the other platform currencies keyed by code:
    //   ['USD' => ['price' => 149.0, 'stripe_price_id' => 'price_…'], 'EUR' => …]
    // ------------------------------------------------------------------

    public function baseCurrency(): string
    {
        $currency = strtoupper(trim((string) ($this->currency ?? '')));

        return $currency !== '' ? $currency : PlatformCurrency::DEFAULT;
    }

    /**
     * Normalized additional-currency price map (never includes the base currency).
     * Entries may also carry an annual variant (annual_price / annual_stripe_price_id).
     *
     * @return array<string, array{price: float, stripe_price_id: string, annual_price: float|null, annual_stripe_price_id: string}>
     */
    public function additionalPrices(): array
    {
        return static::normalizePrices($this->prices, $this->baseCurrency());
    }

    /**
     * The price a gym billed in $currency pays: the exact entry when one is
     * configured, otherwise the base price (in the base currency). Callers must
     * read `currency` from the result rather than assume the one they asked for.
     *
     * @return array{currency: string, price: float, stripe_price_id: string, is_base: bool}
     */
    public function priceFor(?string $currency): array
    {
        $requested = strtoupper(trim((string) $currency));
        $base = $this->baseCurrency();

        if ($requested !== '' && $requested !== $base) {
            $entry = $this->additionalPrices()[$requested] ?? null;
            if ($entry !== null && ($entry['price'] !== null || $entry['stripe_price_id'] !== '')) {
                return [
                    'currency' => $requested,
                    'price' => (float) ($entry['price'] ?? 0),
                    'stripe_price_id' => (string) $entry['stripe_price_id'],
                    'is_base' => false,
                ];
            }
        }

        return [
            'currency' => $base,
            'price' => (float) ($this->price ?? 0),
            'stripe_price_id' => trim((string) ($this->stripe_price_id ?? '')),
            'is_base' => true,
        ];
    }

    /**
     * The annual price a gym billed in $currency pays, or null when no annual
     * price is configured. Mirrors priceFor(): the exact currency entry wins,
     * otherwise the base-currency annual price (callers must read `currency`
     * from the result rather than assume the one they asked for).
     *
     * @return array{currency: string, price: float, stripe_price_id: string, is_base: bool}|null
     */
    public function annualPriceFor(?string $currency): ?array
    {
        $requested = strtoupper(trim((string) $currency));
        $base = $this->baseCurrency();

        if ($requested !== '' && $requested !== $base) {
            $entry = $this->additionalPrices()[$requested] ?? null;
            if ($entry !== null && ($entry['annual_price'] !== null || $entry['annual_stripe_price_id'] !== '')) {
                return [
                    'currency' => $requested,
                    'price' => (float) ($entry['annual_price'] ?? 0),
                    'stripe_price_id' => (string) $entry['annual_stripe_price_id'],
                    'is_base' => false,
                ];
            }
        }

        $basePrice = $this->annual_price;
        $baseStripePriceId = trim((string) ($this->annual_stripe_price_id ?? ''));

        if ($basePrice === null && $baseStripePriceId === '') {
            return null;
        }

        return [
            'currency' => $base,
            'price' => (float) ($basePrice ?? 0),
            'stripe_price_id' => $baseStripePriceId,
            'is_base' => true,
        ];
    }

    /**
     * The price entry for a billing period: 'monthly' (the base billing_period
     * price) or 'yearly'. A package already billed yearly serves its base price
     * for the yearly period. Null when the period has no configured price.
     *
     * @return array{currency: string, price: float, stripe_price_id: string, is_base: bool}|null
     */
    public function priceForPeriod(?string $currency, string $period): ?array
    {
        $wantsYearly = in_array(strtolower(trim($period)), ['yearly', 'annual', 'annually'], true);

        if (! $wantsYearly || strtolower((string) $this->billing_period) === 'yearly') {
            return $this->priceFor($currency);
        }

        return $this->annualPriceFor($currency);
    }

    public function hasPriceFor(?string $currency): bool
    {
        $requested = strtoupper(trim((string) $currency));

        return $requested !== '' && ($requested === $this->baseCurrency() || isset($this->additionalPrices()[$requested]));
    }

    public function stripePriceIdFor(?string $currency): string
    {
        return $this->priceFor($currency)['stripe_price_id'];
    }

    public function priceAmountFor(?string $currency): float
    {
        return $this->priceFor($currency)['price'];
    }

    /**
     * Base currency first, then every configured additional currency.
     *
     * @return array<int, string>
     */
    public function availableCurrencies(): array
    {
        return array_values(array_unique([$this->baseCurrency(), ...array_keys($this->additionalPrices())]));
    }

    /**
     * Whether a Stripe price ID belongs to this package in any currency.
     */
    public function matchesStripePriceId(?string $stripePriceId): bool
    {
        return $this->currencyForStripePriceId($stripePriceId) !== null;
    }

    public function currencyForStripePriceId(?string $stripePriceId): ?string
    {
        $needle = trim((string) $stripePriceId);
        if ($needle === '') {
            return null;
        }

        if (trim((string) ($this->stripe_price_id ?? '')) === $needle
            || trim((string) ($this->annual_stripe_price_id ?? '')) === $needle) {
            return $this->baseCurrency();
        }

        foreach ($this->additionalPrices() as $code => $entry) {
            if ($entry['stripe_price_id'] === $needle || $entry['annual_stripe_price_id'] === $needle) {
                return $code;
            }
        }

        // A gym that subscribed before the catalogue moved to USD is still
        // billed on a Stripe price object held in its old currency. The row no
        // longer quotes that currency, but the subscription has to stay
        // recognisable, so the retired IDs are matched here.
        foreach ((array) ($this->legacy_stripe_price_ids ?? []) as $code => $ids) {
            if (in_array($needle, array_map('strval', (array) $ids), true)) {
                return strtoupper(trim((string) $code));
            }
        }

        return null;
    }

    /**
     * Full price table keyed by currency (base included), for payloads and mirrors.
     *
     * @return array<string, array{price: float, stripe_price_id: string, is_base: bool}>
     */
    public function priceTable(): array
    {
        $table = [
            $this->baseCurrency() => [
                'price' => (float) ($this->price ?? 0),
                'stripe_price_id' => trim((string) ($this->stripe_price_id ?? '')),
                'annual_price' => $this->annual_price !== null ? (float) $this->annual_price : null,
                'annual_stripe_price_id' => trim((string) ($this->annual_stripe_price_id ?? '')),
                'is_base' => true,
            ],
        ];

        foreach ($this->additionalPrices() as $code => $entry) {
            $table[$code] = [...$entry, 'is_base' => false];
        }

        return $table;
    }

    /**
     * Coerce any stored/submitted price map into the canonical shape, dropping
     * the base currency, unsupported codes and empty entries. Annual variant
     * fields (annual_price / annual_stripe_price_id) are carried through.
     *
     * @return array<string, array{price: float, stripe_price_id: string, annual_price: float|null, annual_stripe_price_id: string}>
     */
    public static function normalizePrices(mixed $raw, ?string $baseCurrency = null): array
    {
        if (is_string($raw)) {
            $decoded = json_decode($raw, true);
            $raw = is_array($decoded) ? $decoded : [];
        }

        if (! is_array($raw)) {
            return [];
        }

        $base = strtoupper(trim((string) $baseCurrency));
        $normalized = [];

        foreach ($raw as $code => $entry) {
            $code = strtoupper(trim((string) $code));
            if ($code === '' || $code === $base || ! PlatformCurrency::isSupported($code) || ! is_array($entry)) {
                continue;
            }

            $priceRaw = $entry['price'] ?? $entry['amount'] ?? null;
            $price = is_numeric($priceRaw) ? round((float) $priceRaw, 2) : null;
            $stripePriceId = trim((string) ($entry['stripe_price_id'] ?? ''));

            $annualPriceRaw = $entry['annual_price'] ?? null;
            $annualPrice = is_numeric($annualPriceRaw) ? round((float) $annualPriceRaw, 2) : null;
            $annualStripePriceId = trim((string) ($entry['annual_stripe_price_id'] ?? ''));

            if (($price === null || $price < 0) && $stripePriceId === ''
                && ($annualPrice === null || $annualPrice < 0) && $annualStripePriceId === '') {
                continue;
            }

            $normalized[$code] = [
                // Null means "monthly not configured for this currency" — an
                // entry can exist for its annual variant alone.
                'price' => $price !== null ? max(0.0, $price) : null,
                'stripe_price_id' => $stripePriceId,
                'annual_price' => $annualPrice !== null ? max(0.0, $annualPrice) : null,
                'annual_stripe_price_id' => $annualStripePriceId,
            ];
        }

        ksort($normalized);

        return $normalized;
    }

    public function hasFeature(string $key): bool
    {
        $features = is_array($this->features) ? $this->features : [];

        $anyKioskStandard = (bool) (
            data_get($features, 'kiosk_signin_register_enabled', false)
            || data_get($features, 'kiosk_signout_enabled', false)
            || data_get($features, 'kiosk_register_enabled', false)
        );

        $anyKioskPlus = (bool) (
            data_get($features, 'kiosk_signin_register_plus_enabled', false)
            || data_get($features, 'kiosk_signout_plus_enabled', false)
            || data_get($features, 'kiosk_register_plus_enabled', false)
        );

        $accessMethodsAreAddonOnly = $this->accessMethodsAreAddonOnly();

        if ($key === 'kiosk_qr_code') {
            if ($accessMethodsAreAddonOnly) {
                return false;
            }

            return (bool) (
                data_get($features, 'kiosk_qr_code', false)
                || data_get($features, 'access_qr', false)
            );
        }

        if ($key === 'fingerprint') {
            if ($accessMethodsAreAddonOnly) {
                return false;
            }

            return (bool) (
                data_get($features, 'fingerprint', false)
                || data_get($features, 'access_fingerprint', false)
                || $anyKioskPlus
            );
        }

        if ($key === 'kiosk_rfid') {
            if ($accessMethodsAreAddonOnly) {
                return false;
            }

            return (bool) (
                data_get($features, 'kiosk_rfid', false)
                || data_get($features, 'access_rfid', false)
                || data_get($features, 'rfid_access', false)
            );
        }

        $value = data_get($features, $key, '__missing__');
        if ($value !== '__missing__') {
            return (bool) $value;
        }

        return match ($key) {
            // Legacy feature keys (still used by middleware/routes/views).
            'classes' => (bool) data_get($features, 'classes_enabled', false),
            'epos' => (bool) data_get($features, 'kiosk_pos_enabled', false),
            'kiosk' => $anyKioskStandard || $anyKioskPlus,
            'kiosk_pin' => $anyKioskStandard || $anyKioskPlus,
            'reports' => (bool) data_get($features, 'reports_enabled', false),
            'reach' => (bool) data_get($features, 'reach_enabled', false),
            'website' => (bool) data_get($features, 'website_enabled', false),

            // New canonical feature keys (fallback from legacy where needed).
            'classes_enabled' => (bool) data_get($features, 'classes', false),
            'kiosk_pos_enabled' => (bool) data_get($features, 'epos', false),
            'kiosk_signin_register_enabled' => (bool) data_get($features, 'kiosk', false),
            'kiosk_signout_enabled' => (bool) data_get($features, 'kiosk', false),
            'kiosk_register_enabled' => (bool) data_get($features, 'kiosk', false),
            'kiosk_signin_register_plus_enabled' => (bool) data_get($features, 'fingerprint', false),
            'kiosk_signout_plus_enabled' => (bool) data_get($features, 'fingerprint', false),
            'kiosk_register_plus_enabled' => (bool) data_get($features, 'fingerprint', false),
            'reports_enabled' => (bool) data_get($features, 'reports', false),
            'reach_enabled' => (bool) data_get($features, 'reach', false),
            'website_enabled' => (bool) data_get($features, 'website', false),

            default => false,
        };
    }

    private function accessMethodsAreAddonOnly(): bool
    {
        return strtolower(trim((string) $this->code)) === 'basic';
    }

    /**
     * @return int|null null means unlimited
     */
    public function limit(string $key): ?int
    {
        $limits = $this->limits ?? [];
        $raw = data_get($limits, $key);
        $kioskLicenseLimitKeys = [
            'kiosk_signin_register_licenses',
            'kiosk_signin_register_plus_licenses',
            'kiosk_signout_licenses',
            'kiosk_signout_plus_licenses',
            'kiosk_register_licenses',
            'kiosk_register_plus_licenses',
            'kiosk_pos_licenses',
        ];
        $isKioskLicenseLimit = in_array($key, $kioskLicenseLimitKeys, true);
        $allowsZeroLimit = $isKioskLicenseLimit || in_array($key, ['max_classes', 'max_trainers', 'max_staff_seats'], true);

        if ($raw === null || $raw === '') {
            $raw = match ($key) {
                // Canonical keys fallback.
                'max_trainers' => data_get($limits, 'max_staff_seats'),
                'kiosk_pos_licenses' => data_get($limits, 'max_pos_terminals'),
                'monthly_email_limit' => data_get($limits, 'email_sends_monthly')
                    ?? data_get($limits, 'email_sends_per_month')
                    ?? data_get($limits, 'monthly_email_sends')
                    ?? data_get($limits, 'max_email_sends')
                    ?? data_get($limits, 'email_send_limit')
                    ?? data_get($limits, 'email_sends_limit'),

                // Legacy keys fallback.
                'max_staff_seats' => data_get($limits, 'max_trainers'),
                'max_pos_terminals' => data_get($limits, 'kiosk_pos_licenses'),
                'email_sends_monthly' => data_get($limits, 'monthly_email_limit'),

                // If old packages only had the boolean feature flag, default license pools to 1.
                'kiosk_signin_register_licenses' => $this->hasFeature('kiosk_signin_register_enabled') ? 1 : 0,
                'kiosk_signout_licenses' => $this->hasFeature('kiosk_signout_enabled') ? 1 : 0,
                'kiosk_register_licenses' => $this->hasFeature('kiosk_register_enabled') ? 1 : 0,
                'kiosk_signin_register_plus_licenses' => $this->hasFeature('kiosk_signin_register_plus_enabled') ? 1 : 0,
                'kiosk_signout_plus_licenses' => $this->hasFeature('kiosk_signout_plus_enabled') ? 1 : 0,
                'kiosk_register_plus_licenses' => $this->hasFeature('kiosk_register_plus_enabled') ? 1 : 0,

                default => $raw,
            };
        }

        if ($raw === null || $raw === '') {
            return null;
        }

        if (is_numeric($raw)) {
            $value = (int) $raw;
            if ($value < 0) {
                return null;
            }

            if ($value === 0) {
                if ($allowsZeroLimit) {
                    return 0;
                }

                return null;
            }

            return $value;
        }

        return null;
    }
}
