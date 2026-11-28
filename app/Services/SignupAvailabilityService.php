<?php

namespace App\Services;

use App\Models\Setting;

/**
 * Whether the public site is taking new gym signups.
 *
 * Software admins switch this from Settings → System Settings → Maintenance.
 * When it is off the marketing pages show the closed message where the trial
 * buttons were, and the /register wizard refuses to open.
 *
 * Kept separate from maintenance mode on purpose: maintenance takes the whole
 * platform down, this only stops new gyms signing up. Existing gyms, members
 * and kiosks carry on.
 */
class SignupAvailabilityService
{
    public const ENABLED_KEY = 'signups.enabled';

    public const CLOSED_MESSAGE_KEY = 'signups.closed_message';

    public const DEFAULT_CLOSED_MESSAGE = 'Registration will reopen soon';

    public function isOpen(): bool
    {
        try {
            return (bool) Setting::get(self::ENABLED_KEY, true);
        } catch (\Throwable) {
            // A missing settings table (fresh install, mid-migration) must not
            // take the marketing pages down, so signups stay open.
            return true;
        }
    }

    public function closedMessage(): string
    {
        try {
            $message = trim((string) Setting::get(self::CLOSED_MESSAGE_KEY, self::DEFAULT_CLOSED_MESSAGE));
        } catch (\Throwable) {
            $message = '';
        }

        return $message !== '' && $message !== self::DEFAULT_CLOSED_MESSAGE
            ? $message
            : __('marketing-waitlist.closed');
    }

    public function setOpen(bool $open): void
    {
        Setting::set(self::ENABLED_KEY, $open, 'boolean');
    }

    public function setClosedMessage(string $message): void
    {
        $message = trim($message);

        Setting::set(self::CLOSED_MESSAGE_KEY, $message !== '' ? $message : self::DEFAULT_CLOSED_MESSAGE);
    }
}
