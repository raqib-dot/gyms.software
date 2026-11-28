<?php

namespace App\Support\Payments;

class PaymentProviderCountryEligibility
{
    /**
     * Stripe dashboard-supported countries checked from stripe.com/global on 2026-05-13.
     *
     * @var array<int, string>
     */
    private const STRIPE_COUNTRIES = [
        'AU', 'AT', 'BE', 'BR', 'BG', 'CA', 'HR', 'CY', 'CZ', 'DK', 'EE',
        'FI', 'FR', 'DE', 'GI', 'GR', 'HK', 'HU', 'IN', 'IE', 'IT', 'JP',
        'LV', 'LI', 'LT', 'LU', 'MY', 'MT', 'MX', 'NL', 'NZ', 'NO', 'PL',
        'PT', 'RO', 'SG', 'SK', 'SI', 'ES', 'SE', 'CH', 'TH', 'AE', 'GB',
        'US',
    ];

    /**
     * GoCardless business onboarding countries checked from support.gocardless.com on 2026-05-13.
     *
     * @var array<int, string>
     */
    private const GOCARDLESS_COUNTRIES = [
        'AT', 'AU', 'BE', 'BG', 'CA', 'HR', 'CY', 'CZ', 'DK', 'FI', 'FR',
        'DE', 'HU', 'IT', 'LU', 'MT', 'NL', 'NZ', 'NO', 'PL', 'PT', 'IE',
        'RO', 'SK', 'SI', 'ZA', 'ES', 'SE', 'CH', 'GB', 'US',
    ];

    /**
     * @var array<string, string>
     */
    private const COUNTRY_ALIASES = [
        'GREAT BRITAIN' => 'GB',
        'IRELAND' => 'IE',
        'REPUBLIC OF IRELAND' => 'IE',
        'UK' => 'GB',
        'UNITED KINGDOM' => 'GB',
        'UNITED STATES' => 'US',
        'UNITED STATES OF AMERICA' => 'US',
        'US' => 'US',
        'USA' => 'US',
    ];

    public function normalizeCountryCode(?string $country): ?string
    {
        $normalized = strtoupper(trim((string) $country));
        if ($normalized === '') {
            return null;
        }

        $normalized = preg_replace('/\s+/', ' ', $normalized) ?: '';
        if (array_key_exists($normalized, self::COUNTRY_ALIASES)) {
            return self::COUNTRY_ALIASES[$normalized];
        }

        if (preg_match('/^[A-Z]{2}$/', $normalized) === 1) {
            return $normalized;
        }

        return null;
    }

    public function stripeSupported(?string $country): bool
    {
        $countryCode = $this->normalizeCountryCode($country);

        return $countryCode !== null && in_array($countryCode, self::STRIPE_COUNTRIES, true);
    }

    public function goCardlessSupported(?string $country): bool
    {
        $countryCode = $this->normalizeCountryCode($country);

        return $countryCode !== null && in_array($countryCode, self::GOCARDLESS_COUNTRIES, true);
    }

    public function cashAtReceptionSupported(?string $country): bool
    {
        return true;
    }
}
