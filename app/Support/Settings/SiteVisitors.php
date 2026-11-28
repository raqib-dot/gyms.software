<?php

namespace App\Support\Settings;

use App\Models\Gym;

/**
 * Whether site visitors — contractors, deliveries, emergency services and
 * other authorised callers — may use this gym's kiosks.
 *
 * One switch for the whole gym, set on the Terminals page and read by every
 * terminal type: the Site visitor tile on sign-in and registration terminals,
 * and the Visitor tile on sign-out terminals. It lives on the gym and is never
 * copied into a terminal's own settings snapshot, so a terminal cannot hold a
 * stale answer the owner has no way to see.
 */
class SiteVisitors
{
    public const KEY = 'site_visitors_enabled';

    public static function enabledFor(Gym $gym): bool
    {
        $settings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];

        return (bool) ($settings[self::KEY] ?? true);
    }
}
