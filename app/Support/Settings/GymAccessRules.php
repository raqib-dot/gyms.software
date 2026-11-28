<?php

namespace App\Support\Settings;

use App\Models\Gym;

/**
 * The entry rules a gym can set for itself in Settings → Access.
 *
 * Two of them are kiosk behaviour and already live in `gyms.kiosk_settings`
 * next to the rest of the terminal settings. The PIN lockout is new, so it
 * sits under `access.` in `gyms.settings`, and the kiosk reads it on every
 * failed PIN entry.
 */
class GymAccessRules
{
    public const DEFAULT_PIN_MAX_ATTEMPTS = 5;

    public const DEFAULT_PIN_LOCKOUT_MINUTES = 5;

    public const MIN_PIN_MAX_ATTEMPTS = 3;

    public const MAX_PIN_MAX_ATTEMPTS = 20;

    public const MIN_PIN_LOCKOUT_MINUTES = 1;

    public const MAX_PIN_LOCKOUT_MINUTES = 120;

    /** Kiosk settings this page owns, with the default the kiosk falls back to. */
    public const KIOSK_TOGGLES = [
        'allow_guest_checkin' => true,
        'registration_fingerprint_precheck' => true,
        'registration_require_email_otp' => false,
        'registration_collect_photo' => true,
    ];

    /**
     * How many PIN entries a terminal may get wrong before it is locked out.
     */
    public static function pinMaxAttempts(Gym $gym): int
    {
        return self::clamp(
            (int) $gym->getSetting('access.pin_lockout.max_attempts', self::DEFAULT_PIN_MAX_ATTEMPTS),
            self::MIN_PIN_MAX_ATTEMPTS,
            self::MAX_PIN_MAX_ATTEMPTS,
            self::DEFAULT_PIN_MAX_ATTEMPTS,
        );
    }

    /**
     * How long that lockout lasts.
     */
    public static function pinLockoutMinutes(Gym $gym): int
    {
        return self::clamp(
            (int) $gym->getSetting('access.pin_lockout.minutes', self::DEFAULT_PIN_LOCKOUT_MINUTES),
            self::MIN_PIN_LOCKOUT_MINUTES,
            self::MAX_PIN_LOCKOUT_MINUTES,
            self::DEFAULT_PIN_LOCKOUT_MINUTES,
        );
    }

    public static function pinLockoutSeconds(Gym $gym): int
    {
        return self::pinLockoutMinutes($gym) * 60;
    }

    /**
     * A kiosk toggle as the gym has it, before any per-terminal override.
     */
    public static function kioskToggle(Gym $gym, string $key): bool
    {
        $settings = is_array($gym->kiosk_settings) ? $gym->kiosk_settings : [];

        return array_key_exists($key, $settings)
            ? (bool) $settings[$key]
            : (bool) (self::KIOSK_TOGGLES[$key] ?? false);
    }

    private static function clamp(int $value, int $min, int $max, int $fallback): int
    {
        if ($value < $min || $value > $max) {
            return $fallback;
        }

        return $value;
    }
}
