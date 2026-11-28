<?php

namespace App\Support\Billing;

/**
 * The one-time signup commitment fee collected before the 14-day trial starts.
 *
 * GBP £9.99 is the base; every other supported currency is converted at
 * mid-September 2026 rates and rounded up to the next .99 (₹1,299 for INR).
 * This is a published price list, not live FX — update the map deliberately.
 */
final class OnboardingCommitmentFee
{
    public const BASE_MINOR = 999;

    /**
     * @var array<string, int>
     */
    private const MINOR_BY_CURRENCY = [
        PlatformCurrency::GBP => 999,
        PlatformCurrency::EUR => 1199,
        PlatformCurrency::USD => 1399,
        PlatformCurrency::CAD => 1899,
        PlatformCurrency::AED => 4999,
        PlatformCurrency::AUD => 1899,
        PlatformCurrency::NZD => 2399,
        PlatformCurrency::SGD => 1799,
        PlatformCurrency::HKD => 10599,
        PlatformCurrency::INR => 129900,
    ];

    /**
     * The fee in minor units for a billing currency; unsupported or unknown
     * currencies fall back to the GBP-base amount in the platform default.
     */
    public static function minor(?string $currency): int
    {
        return self::MINOR_BY_CURRENCY[strtoupper(trim((string) $currency))] ?? self::BASE_MINOR;
    }

    /**
     * "9.99", "1299.00" — plain decimal for Stripe payloads and stored amounts.
     */
    public static function display(?string $currency): string
    {
        return number_format(self::minor($currency) / 100, 2, '.', '');
    }

    /**
     * "£9.99", "₹1,299" — visitor-facing label. An unknown or blank currency
     * shows the platform default currency's own fee, never the GBP base amount
     * behind another currency's symbol.
     */
    public static function label(?string $currency): string
    {
        $resolved = strtoupper(trim((string) $currency));
        $code = PlatformCurrency::isSupported($resolved) ? $resolved : PlatformCurrency::DEFAULT;

        return PlatformCurrency::formatMinor(self::minor($code), $code, true);
    }
}
