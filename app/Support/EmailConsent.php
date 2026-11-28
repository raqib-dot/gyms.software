<?php

namespace App\Support;

class EmailConsent
{
    /**
     * Set by the member themself with the "Email notifications" switch in
     * the member portal. Kept apart from transactional_opt_in because many
     * sign-up screens store that as false when a box was simply left
     * unticked, and those members never asked for fewer emails.
     */
    public const MEMBER_EMAIL_OPT_OUT = 'member_email_opt_out';

    /**
     * Whether the member switched off the optional emails in the member
     * portal: class updates and "come back" nudges. Emails about payments
     * and their membership are always sent, because missing one can cost
     * them money or their access.
     */
    public static function memberTurnedOffOptionalEmails(object $notifiable): bool
    {
        $preferences = $notifiable->notification_preferences ?? null;
        if (!is_array($preferences)) {
            return false;
        }

        if (array_key_exists(self::MEMBER_EMAIL_OPT_OUT, $preferences)) {
            return (bool) $preferences[self::MEMBER_EMAIL_OPT_OUT];
        }

        // Switched off in the portal before the marker existed.
        return ($preferences['email_consent_source'] ?? null) === 'member_portal_profile'
            && array_key_exists('transactional_opt_in', $preferences)
            && $preferences['transactional_opt_in'] === false;
    }

    /**
     * @param array<string, mixed>|null $existing
     * @return array<string, mixed>
     */
    public static function mergePreferences(
        ?array $existing,
        ?bool $transactional,
        ?bool $marketing,
        string $source
    ): array {
        $preferences = is_array($existing) ? $existing : [];

        if ($transactional !== null) {
            $preferences['transactional_opt_in'] = $transactional;
        }

        if ($marketing !== null) {
            $preferences['marketing_opt_in'] = $marketing;
        }

        if ($transactional !== null || $marketing !== null) {
            $preferences['email_consent_collected_at'] = now()->toISOString();
            $preferences['email_consent_source'] = trim($source) !== '' ? trim($source) : 'unknown';
        }

        return $preferences;
    }
}
