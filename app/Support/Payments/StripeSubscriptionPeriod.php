<?php

namespace App\Support\Payments;

use Illuminate\Support\Carbon;

/**
 * Reads the current billing period off a Stripe subscription.
 *
 * Stripe removed `current_period_start`/`current_period_end` from the subscription
 * object in API version 2025-03-31.basil and moved them onto each subscription item.
 * stripe-php pins a newer version than that on every request (see Stripe\Util\ApiVersion),
 * so the top-level fields are always absent now and reads have to fall back to the items.
 *
 * Our subscriptions use Stripe's classic billing mode, where every item shares the
 * subscription's billing cycle, so the item timestamps are identical. We take the
 * latest one anyway: that is the date the subscription is paid through, which is what
 * `subscription_ends_at` and `trial_ends_at` mean to the rest of the app.
 */
class StripeSubscriptionPeriod
{
    public static function currentPeriodEnd(mixed $subscription): ?int
    {
        return static::timestamp($subscription, 'current_period_end');
    }

    public static function currentPeriodStart(mixed $subscription): ?int
    {
        return static::timestamp($subscription, 'current_period_start');
    }

    /**
     * The period end as a Carbon instance in the app's active timezone.
     *
     * Carbon 3's createFromTimestamp() returns a UTC-offset instance, but datetimes are
     * stored and parsed as wall time in the gym's timezone (TenantContext), so passing
     * the active timezone keeps the stored value from shifting by the offset.
     */
    public static function currentPeriodEndsAt(mixed $subscription): ?Carbon
    {
        $timestamp = static::currentPeriodEnd($subscription);

        return $timestamp === null
            ? null
            : Carbon::createFromTimestamp($timestamp, date_default_timezone_get());
    }

    private static function timestamp(mixed $subscription, string $field): ?int
    {
        $value = data_get($subscription, $field);
        if (is_numeric($value)) {
            return (int) $value;
        }

        $latest = null;
        foreach ((array) data_get($subscription, 'items.data', []) as $item) {
            $itemValue = data_get($item, $field);
            if (! is_numeric($itemValue)) {
                continue;
            }

            $latest = $latest === null ? (int) $itemValue : max($latest, (int) $itemValue);
        }

        return $latest;
    }
}
