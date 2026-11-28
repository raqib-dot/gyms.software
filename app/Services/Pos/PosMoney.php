<?php

declare(strict_types=1);

namespace App\Services\Pos;

/**
 * Money, in whole pence.
 *
 * The till promises pounds and pennies: three GBP 34.99 tubs cost GBP 104.97,
 * not GBP 104.98. The only way to keep that promise is to stop working in
 * floats. Every figure here is an integer count of minor units, so a quantity
 * multiplies a price rather than a rounding error, and pounds only reappear at
 * the edge — on the screen, on the receipt, and in the decimal(10,2) columns.
 *
 * The JavaScript in resources/js/pos-register/util/money.js does exactly the
 * same arithmetic, function for function. The server is what decides the price,
 * so a divergence between the two is a till that refuses to sell.
 */
final class PosMoney
{
    /**
     * Pence in a pound. Every currency the till trades in has two minor units,
     * and this is the single place that assumption is written down — a currency
     * with a different one only has to change here.
     */
    public const MINOR_UNITS_PER_MAJOR = 100;

    /**
     * Tax and discount rates are held as basis points (20% = 2000) so a half
     * or a quarter of a percent stays an integer all the way through.
     */
    private const BASIS_POINTS = 10000;

    /**
     * Pounds in, pence out.
     */
    public static function toMinor(mixed $amount): int
    {
        if (! is_numeric($amount)) {
            return 0;
        }

        $amount = (float) $amount;

        // Nudge before rounding, exactly as the till's toMinor does: 2.385 is
        // held as 2.38499…, and a bare round() takes it DOWN to 238p while the
        // till charges 239p.
        return (int) round($amount * self::MINOR_UNITS_PER_MAJOR + ($amount < 0 ? -1e-6 : 1e-6));
    }

    /**
     * Pence in, pounds out. This is the boundary — nothing downstream of it
     * should be doing arithmetic.
     */
    public static function toMajor(int $minor): float
    {
        return $minor / self::MINOR_UNITS_PER_MAJOR;
    }

    /**
     * A whole-number percentage as basis points, e.g. 20 -> 2000, 2.5 -> 250.
     */
    public static function basisPoints(float $percent): int
    {
        return (int) round($percent * 100);
    }

    /**
     * Divide two positive integers, rounding a half up.
     *
     * Written as (2n + d) / 2d so it never leaves integer arithmetic: the
     * float version of this is where a stored 87.475 quietly becomes 87.47.
     */
    public static function divRoundHalfUp(int $numerator, int $denominator): int
    {
        if ($denominator <= 0) {
            return 0;
        }

        if ($numerator < 0) {
            return -intdiv(2 * -$numerator + $denominator, 2 * $denominator);
        }

        return intdiv(2 * $numerator + $denominator, 2 * $denominator);
    }

    /**
     * A percentage of an amount in pence, rounded half up.
     */
    public static function percentOf(int $minor, float $percent): int
    {
        $rate = self::basisPoints($percent);
        if ($rate <= 0 || $minor === 0) {
            return 0;
        }

        return self::divRoundHalfUp($minor * $rate, self::BASIS_POINTS);
    }

    /**
     * The net hiding inside a tax-inclusive amount.
     */
    public static function netFromGross(int $grossMinor, float $ratePercent): int
    {
        $rate = self::basisPoints($ratePercent);
        if ($rate <= 0 || $grossMinor === 0) {
            return $grossMinor;
        }

        return self::divRoundHalfUp($grossMinor * self::BASIS_POINTS, self::BASIS_POINTS + $rate);
    }

    /**
     * The tax inside a tax-inclusive amount. Taken out of the gross rather
     * than worked out on the net, so gross = net + tax always closes.
     */
    public static function taxFromGross(int $grossMinor, float $ratePercent): int
    {
        return $grossMinor - self::netFromGross($grossMinor, $ratePercent);
    }

    /**
     * The tax that goes on top of a net amount.
     */
    public static function taxOnNet(int $netMinor, float $ratePercent): int
    {
        return self::percentOf($netMinor, $ratePercent);
    }

    /**
     * A net amount with its tax added on.
     */
    public static function grossFromNet(int $netMinor, float $ratePercent): int
    {
        return $netMinor + self::taxOnNet($netMinor, $ratePercent);
    }

    /**
     * Share one amount out across several lines, in pence.
     *
     * Each line gets its share in proportion to what it can absorb, and no
     * line is ever given more than that. Two things make the shares add up to
     * the amount exactly:
     *
     *   - only the pence a line ACTUALLY takes are counted, so the last line's
     *     remainder is the real remainder rather than one measured against
     *     shares that were trimmed on the way past;
     *   - anything a line could not absorb is handed round again to the lines
     *     that still have room.
     *
     * What comes back therefore sums to the amount, or — when the lines
     * between them cannot absorb that much — to everything they could take.
     * The caller reports THAT figure as the discount, because it is the money
     * that actually came off the bill.
     *
     * resources/js/pos-register/util/money.js allocateCartDiscountMinor does
     * the same thing on the device, line for line.
     *
     * @param  array<int, int>  $capacities  what each line can absorb, in pence
     * @return array<int, int> the pence each line takes, same keys, same order
     */
    public static function allocate(array $capacities, int $amountMinor): array
    {
        $shares = array_map(static fn (): int => 0, $capacities);

        if ($amountMinor <= 0 || $capacities === []) {
            return $shares;
        }

        $capacityTotal = 0;
        foreach ($capacities as $capacity) {
            $capacityTotal += max(0, $capacity);
        }

        if ($capacityTotal <= 0) {
            return $shares;
        }

        $toGive = min($amountMinor, $capacityTotal);
        $remaining = $toGive;
        $lastKey = array_key_last($capacities);

        foreach ($capacities as $key => $capacity) {
            if ($remaining <= 0) {
                break;
            }

            $share = $key === $lastKey
                ? $remaining
                : self::divRoundHalfUp($toGive * max(0, $capacity), $capacityTotal);

            $taken = max(0, min($share, max(0, $capacity), $remaining));
            $shares[$key] = $taken;
            $remaining -= $taken;
        }

        // A line that could not take its share leaves pence on the table; give
        // them to the lines that still have room so the total comes out right.
        foreach ($capacities as $key => $capacity) {
            if ($remaining <= 0) {
                break;
            }

            $room = max(0, $capacity) - $shares[$key];
            if ($room <= 0) {
                continue;
            }

            $extra = min($room, $remaining);
            $shares[$key] += $extra;
            $remaining -= $extra;
        }

        return $shares;
    }
}
