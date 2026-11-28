<?php

namespace App\Support;

use Illuminate\Cache\TaggableStore;
use Illuminate\Support\Facades\Cache;

/**
 * Drops one gym's cached dashboard and report figures after a write that
 * changes them (a check-in, booking, class, membership, payment or feedback).
 *
 * A tagged store can drop them by tag. A file or database store cannot, and
 * the models used to call Cache::flush() there instead. That empties the
 * whole store, which also holds the kiosk PIN lockout counters, login and OTP
 * throttles, signup codes and settings. A wrong PIN writes a failed check-in,
 * so the flush wiped the very counter that PIN had just raised and the
 * lockout never engaged. So on an untaggable store we forget only the keys we
 * can name, for this gym only.
 *
 * ReportingService bakes the tag list into the key on those stores, so each
 * key is forgotten under every spelling it can have.
 *
 * Report keys carrying an arbitrary date range are not named here: they
 * cannot be enumerated, and they expire on their own (ten to thirty minutes).
 */
final class GymReportingCache
{
    /** Keys that carry no date range, as ReportingService and AnalyticsService build them. */
    private const KEY_TEMPLATES = [
        'dashboard_stats_%d',
        'owner_pulse_%d',
        'membership_breakdown_%d',
        'current_occupancy_%d',
        'member_stats_%d',
        'checkin_stats_%d',
        'class_stats_%d',
        'analytics:overview:%d',
        'analytics:projection:%d',
    ];

    /** The day windows the dashboard charts actually ask for. */
    private const TREND_WINDOWS = [7, 14, 30, 90];

    /**
     * @param  list<string>  $tags  the tags this model's figures are cached under
     */
    public static function forgetForGym(?int $gymId, array $tags): void
    {
        if (Cache::getStore() instanceof TaggableStore) {
            Cache::tags($tags)->flush();

            return;
        }

        $gymId = (int) $gymId;
        if ($gymId <= 0) {
            return;
        }

        $keys = array_map(static fn (string $template): string => sprintf($template, $gymId), self::KEY_TEMPLATES);

        foreach (self::TREND_WINDOWS as $days) {
            $keys[] = "checkin_trends_{$gymId}_{$days}";
            $keys[] = "revenue_trends_{$gymId}_{$days}";
            $keys[] = "revenue_momentum_{$gymId}_{$days}";
            $keys[] = "hourly_distribution_{$gymId}_{$days}";
        }

        foreach ($keys as $key) {
            Cache::forget($key);
            Cache::forget('tags:reporting|dashboard:'.$key);
            Cache::forget('tags:reporting:'.$key);
            Cache::forget('tags:analytics:'.$key);
        }
    }
}
