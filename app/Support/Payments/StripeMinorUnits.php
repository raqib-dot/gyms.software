<?php

namespace App\Support\Payments;

use App\Support\Geo\CountryLocales;

/**
 * Money as Stripe counts it, and back again.
 *
 * Stripe takes and reports amounts in the smallest unit of the currency:
 * pence and cents for most, but whole yen, won and dong for the currencies it
 * has no hundredths for. Multiplying a 5,000 JPY price by a hundred asks the
 * member's card for 500,000 JPY, and dividing Stripe's answer by a hundred
 * then writes that overcharge down as the normal price. Every membership
 * charge and every read-back goes through here so the two always agree.
 */
final class StripeMinorUnits
{
    /**
     * An amount in the currency's normal units (12.50 GBP, 5000 JPY) as the
     * whole number Stripe wants (1250, 5000).
     */
    public static function fromAmount(float|int|string|null $amount, ?string $currency): int
    {
        $amount = (float) $amount;

        return (int) round(self::isZeroDecimal($currency) ? $amount : $amount * 100);
    }

    /**
     * A Stripe amount (amount_total, amount_paid, amount_due) back in the
     * currency's normal units.
     */
    public static function toAmount(float|int|string|null $minor, ?string $currency): float
    {
        $minor = (int) round((float) $minor);

        return self::isZeroDecimal($currency) ? (float) $minor : round($minor / 100, 2);
    }

    public static function isZeroDecimal(?string $currency): bool
    {
        return CountryLocales::isZeroDecimalCurrency($currency);
    }
}
