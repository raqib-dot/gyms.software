<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/**
 * The catalog of notifications a gym can send to its own staff, and each gym's
 * saved delivery preferences for them.
 *
 * The catalog is fixed in code: every entry maps to a real event the platform
 * fires (payment failures, membership changes, check-ins, feedback). What a
 * gym stores is only its overrides — which channels are on, who receives the
 * notification, and optional custom wording — under
 * `gyms.notification_settings['staff'][<key>]`. Anything not stored falls back
 * to the catalog defaults, so new catalog entries appear for existing gyms
 * without a migration.
 */
class GymStaffNotificationSettings
{
    public const STORAGE_KEY = 'staff';

    public const CATEGORIES = [
        'membership' => 'Membership',
        'payments' => 'Payments',
        'account_billing' => 'Account & Billing',
        'access_security' => 'Access & Security',
        'general' => 'General',
    ];

    public const SEND_TO_ALL = 'all';
    public const SEND_TO_ROLES = 'roles';

    /**
     * Delivery defaults preserve what the platform did before this page
     * existed: owner + manager get a web notification, and the payment
     * failure entries also email by default (GoCardless direct debit and
     * recurring Stripe payments are the two a gym most needs to act on).
     *
     * SMS is off for every entry. Staff texts are paid from the gym's SMS
     * credit, so a gym only gets one for an alert it ticked itself; see
     * GymStaffNotifier::gymChoseSms() before turning a default on.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function catalog(): array
    {
        $ownerAndManager = [User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER];

        return [
            'new_member_registered' => [
                'name' => 'New Member Registered',
                'description' => 'A member has signed up or started a new membership.',
                'category' => 'membership',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'New member registered',
                    'message' => 'Alex Morgan started a Gold membership.',
                ],
            ],
            'membership_expiring' => [
                'name' => 'Membership Expiring Soon',
                'description' => "A member's membership is about to expire.",
                'category' => 'membership',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Membership expiring soon',
                    'message' => "Alex Morgan's membership expires on 15 Aug 2026.",
                ],
            ],
            'membership_cancelled' => [
                'name' => 'Membership Cancelled',
                'description' => "A member's membership has been cancelled.",
                'category' => 'membership',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Membership cancelled',
                    'message' => "Alex Morgan's Gold membership was cancelled.",
                ],
            ],
            'payment_received' => [
                'name' => 'Payment Received',
                'description' => 'A payment has been received successfully.',
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Payment received',
                    'message' => 'Payment received: £39.99 from Alex Morgan.',
                ],
            ],
            'payment_failed' => [
                'name' => 'Payment Failed',
                'description' => 'A one-off or manual payment has failed.',
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Payment failed',
                    'message' => 'Payment failed: £39.99 from Alex Morgan. Card declined.',
                ],
            ],
            'gocardless_payment_failed' => [
                'name' => 'GoCardless Direct Debit Failed',
                'description' => 'A GoCardless direct debit payment has failed.',
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Direct debit failed',
                    'message' => 'Direct debit failed: £39.99 from Alex Morgan. Insufficient funds.',
                ],
            ],
            'stripe_payment_failed' => [
                'name' => 'Stripe Recurring Payment Failed',
                'description' => 'A recurring Stripe card payment has failed.',
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Recurring payment failed',
                    'message' => 'Recurring card payment failed: £39.99 from Alex Morgan.',
                ],
            ],
            'membership_payment_method_missing' => [
                'name' => 'Renewal Due With No Card or Direct Debit',
                'description' => "A membership set to renew automatically fell due and the member has no card or Direct Debit on file, so nothing could be taken.",
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Renewal due, nothing to charge',
                    'message' => 'Payment failed: £39.99 from Alex Morgan. No card or Direct Debit on file.',
                ],
            ],
            'unpaid_member_at_door' => [
                'name' => 'Unpaid Member at the Door',
                'description' => 'A member whose last membership payment failed has tried to sign in at the kiosk.',
                'category' => 'payments',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Unpaid member at the door',
                    'message' => 'Alex Morgan is at the gym. Their £39.99 Gold contract payment failed on 3 Sep (card declined). They were stopped at the kiosk.',
                ],
            ],
            'platform_billing_failed' => [
                'name' => 'Platform Invoice Payment Failed',
                'description' => "Your gym's own subscription payment to the platform has failed.",
                'category' => 'account_billing',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => [User::ROLE_GYM_OWNER],
                'sample' => [
                    'title' => 'Subscription payment failed',
                    'message' => 'Your subscription payment of £49.00 failed. Update your billing details to keep your plan active.',
                ],
            ],
            'member_checked_in' => [
                'name' => 'Member Checked In',
                'description' => 'A member has checked in at the gym.',
                'category' => 'access_security',
                'channels' => ['email' => false, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'Member checked in',
                    'message' => 'Alex Morgan checked in (kiosk).',
                ],
            ],
            'pos_manager_pin_lockout' => [
                'name' => 'Too Many Wrong Manager PINs',
                'description' => 'A till has stopped taking manager PINs after too many wrong ones. Sent at most once a day for each till.',
                'category' => 'access_security',
                'channels' => ['email' => true, 'sms' => false, 'web' => true],
                'roles' => [User::ROLE_GYM_OWNER],
                'sample' => [
                    'title' => 'Too many wrong manager PINs',
                    'message' => 'Alex Morgan has typed 5 wrong manager PINs today. They cannot get a manager approval on Front desk for 5 minutes.',
                ],
            ],
            'feedback_received' => [
                'name' => 'Feedback Received',
                'description' => 'A member has submitted feedback.',
                'category' => 'general',
                'channels' => ['email' => false, 'sms' => false, 'web' => true],
                'roles' => $ownerAndManager,
                'sample' => [
                    'title' => 'New feedback received',
                    'message' => 'Complaint (2★) from Alex Morgan.',
                ],
            ],
        ];
    }

    /**
     * Roles a notification can be sent to. Owner is included here even though
     * it is not owner-assignable in staff settings — owners receive
     * notifications too.
     *
     * @return array<string, string>
     */
    public static function staffRoles(): array
    {
        return [User::ROLE_GYM_OWNER => User::roleLabel(User::ROLE_GYM_OWNER)]
            + User::ownerAssignableStaffRoles();
    }

    /**
     * The full default state of one catalog entry.
     *
     * @return array<string, mixed>
     */
    public static function defaultsFor(string $key): array
    {
        $meta = self::catalog()[$key];

        return [
            'key' => $key,
            'name' => $meta['name'],
            'description' => $meta['description'],
            'category' => $meta['category'],
            'enabled' => true,
            'channels' => $meta['channels'],
            'send_to' => self::SEND_TO_ROLES,
            'roles' => $meta['roles'],
            'options' => [
                'include_member_details' => true,
                'include_support_contact' => true,
            ],
            'sample' => $meta['sample'],
        ];
    }

    /**
     * Every catalog entry with the gym's saved overrides applied.
     *
     * @return array<string, array<string, mixed>>
     */
    public static function effectiveFor(Gym $gym): array
    {
        $stored = data_get($gym->notification_settings, self::STORAGE_KEY);
        $stored = is_array($stored) ? $stored : [];
        $entries = [];

        foreach (array_keys(self::catalog()) as $key) {
            $entries[$key] = self::mergeEntry(self::defaultsFor($key), $stored[$key] ?? null);
        }

        return $entries;
    }

    /**
     * One catalog entry with the gym's saved overrides applied, or null for an
     * unknown key.
     *
     * @return array<string, mixed>|null
     */
    public static function entry(Gym $gym, string $key): ?array
    {
        if (! array_key_exists($key, self::catalog())) {
            return null;
        }

        $stored = data_get($gym->notification_settings, self::STORAGE_KEY.'.'.$key);

        return self::mergeEntry(self::defaultsFor($key), is_array($stored) ? $stored : null);
    }

    /**
     * Validate and persist a set of per-notification updates. Each update may
     * carry any subset of the editable fields; only values that differ from
     * the defaults are stored.
     *
     * @param  array<string, mixed>  $updates  notification key => fields
     */
    public static function apply(Gym $gym, array $updates): void
    {
        $catalog = self::catalog();
        $roleKeys = array_keys(self::staffRoles());
        $settings = is_array($gym->notification_settings) ? $gym->notification_settings : [];
        $stored = is_array($settings[self::STORAGE_KEY] ?? null) ? $settings[self::STORAGE_KEY] : [];

        foreach ($updates as $key => $fields) {
            if (! is_string($key) || ! array_key_exists($key, $catalog) || ! is_array($fields)) {
                throw ValidationException::withMessages([
                    'notifications' => ['Unknown notification "'.$key.'".'],
                ]);
            }

            $defaults = self::defaultsFor($key);
            $current = self::mergeEntry($defaults, $stored[$key] ?? null);
            $next = self::applyFields($current, $fields, $roleKeys, $key);

            $override = self::diffFromDefaults($next, $defaults);

            if ($override === []) {
                unset($stored[$key]);
            } else {
                $stored[$key] = $override;
            }
        }

        $settings[self::STORAGE_KEY] = $stored;
        $gym->notification_settings = $settings;
        $gym->save();
    }

    /**
     * The settings key a failed member payment should notify under.
     */
    public static function paymentFailureKey(Payment $payment): string
    {
        if ($payment->failure_code === \App\Services\MembershipBillingStateService::CODE_NO_PAYMENT_METHOD) {
            return 'membership_payment_method_missing';
        }

        if ($payment->payment_provider === 'gocardless') {
            return 'gocardless_payment_failed';
        }

        if ($payment->payment_provider === 'stripe' && $payment->is_recurring) {
            return 'stripe_payment_failed';
        }

        return 'payment_failed';
    }

    /**
     * @param  array<string, mixed>  $defaults
     * @param  array<string, mixed>|null  $stored
     * @return array<string, mixed>
     */
    private static function mergeEntry(array $defaults, ?array $stored): array
    {
        if (! is_array($stored)) {
            return $defaults;
        }

        $entry = $defaults;

        foreach (['name', 'description'] as $field) {
            $value = trim((string) ($stored[$field] ?? ''));
            if ($value !== '') {
                $entry[$field] = $value;
            }
        }

        $category = (string) ($stored['category'] ?? '');
        if (array_key_exists($category, self::CATEGORIES)) {
            $entry['category'] = $category;
        }

        if (array_key_exists('enabled', $stored)) {
            $entry['enabled'] = (bool) $stored['enabled'];
        }

        foreach (['email', 'sms', 'web'] as $channel) {
            if (isset($stored['channels']) && is_array($stored['channels']) && array_key_exists($channel, $stored['channels'])) {
                $entry['channels'][$channel] = (bool) $stored['channels'][$channel];
            }
        }

        if (in_array($stored['send_to'] ?? null, [self::SEND_TO_ALL, self::SEND_TO_ROLES], true)) {
            $entry['send_to'] = $stored['send_to'];
        }

        if (isset($stored['roles']) && is_array($stored['roles'])) {
            $roles = array_values(array_intersect($stored['roles'], array_keys(self::staffRoles())));
            if ($roles !== []) {
                $entry['roles'] = $roles;
            }
        }

        foreach (['include_member_details', 'include_support_contact'] as $option) {
            if (isset($stored['options']) && is_array($stored['options']) && array_key_exists($option, $stored['options'])) {
                $entry['options'][$option] = (bool) $stored['options'][$option];
            }
        }

        return $entry;
    }

    /**
     * Apply a partial update coming from the settings page onto the current
     * effective entry, validating as it goes.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $fields
     * @param  array<int, string>  $roleKeys
     * @return array<string, mixed>
     */
    private static function applyFields(array $current, array $fields, array $roleKeys, string $key): array
    {
        $next = $current;

        if (array_key_exists('name', $fields)) {
            $name = trim((string) $fields['name']);
            if ($name === '' || mb_strlen($name) > 120) {
                throw ValidationException::withMessages([
                    'name' => ['The notification name must be between 1 and 120 characters.'],
                ]);
            }
            $next['name'] = $name;
        }

        if (array_key_exists('description', $fields)) {
            $description = trim((string) $fields['description']);
            if (mb_strlen($description) > 500) {
                throw ValidationException::withMessages([
                    'description' => ['The description must be 500 characters or fewer.'],
                ]);
            }
            $next['description'] = $description;
        }

        if (array_key_exists('category', $fields)) {
            $category = (string) $fields['category'];
            if (! array_key_exists($category, self::CATEGORIES)) {
                throw ValidationException::withMessages([
                    'category' => ['Pick one of the listed categories.'],
                ]);
            }
            $next['category'] = $category;
        }

        if (array_key_exists('enabled', $fields)) {
            $next['enabled'] = filter_var($fields['enabled'], FILTER_VALIDATE_BOOLEAN);
        }

        if (array_key_exists('channels', $fields) && is_array($fields['channels'])) {
            foreach (['email', 'sms', 'web'] as $channel) {
                if (array_key_exists($channel, $fields['channels'])) {
                    $next['channels'][$channel] = filter_var($fields['channels'][$channel], FILTER_VALIDATE_BOOLEAN);
                }
            }
        }

        if (array_key_exists('send_to', $fields)) {
            if (! in_array($fields['send_to'], [self::SEND_TO_ALL, self::SEND_TO_ROLES], true)) {
                throw ValidationException::withMessages([
                    'send_to' => ['Choose all staff or specific staff roles.'],
                ]);
            }
            $next['send_to'] = $fields['send_to'];
        }

        if (array_key_exists('roles', $fields)) {
            if (! is_array($fields['roles'])) {
                throw ValidationException::withMessages([
                    'roles' => ['Pick at least one staff role.'],
                ]);
            }
            $roles = array_values(array_unique(array_intersect(
                array_map('strval', $fields['roles']),
                $roleKeys
            )));
            $next['roles'] = $roles;
        }

        if (array_key_exists('options', $fields) && is_array($fields['options'])) {
            foreach (['include_member_details', 'include_support_contact'] as $option) {
                if (array_key_exists($option, $fields['options'])) {
                    $next['options'][$option] = filter_var($fields['options'][$option], FILTER_VALIDATE_BOOLEAN);
                }
            }
        }

        if ($next['send_to'] === self::SEND_TO_ROLES && $next['roles'] === []) {
            throw ValidationException::withMessages([
                'roles' => ['Pick at least one staff role for "'.$current['name'].'", or send it to all staff.'],
            ]);
        }

        return $next;
    }

    /**
     * The subset of an entry worth storing: only what differs from defaults.
     *
     * @param  array<string, mixed>  $entry
     * @param  array<string, mixed>  $defaults
     * @return array<string, mixed>
     */
    private static function diffFromDefaults(array $entry, array $defaults): array
    {
        $override = [];

        foreach (['name', 'description', 'category', 'enabled', 'send_to'] as $field) {
            if ($entry[$field] !== $defaults[$field]) {
                $override[$field] = $entry[$field];
            }
        }

        $channels = [];
        foreach (['email', 'sms', 'web'] as $channel) {
            if ($entry['channels'][$channel] !== $defaults['channels'][$channel]) {
                $channels[$channel] = $entry['channels'][$channel];
            }
        }
        if ($channels !== []) {
            $override['channels'] = $channels;
        }

        // Role lists compare order-insensitively; the picker's order is not a
        // meaningful difference.
        $entryRoles = $entry['roles'];
        $defaultRoles = $defaults['roles'];
        sort($entryRoles);
        sort($defaultRoles);
        if ($entryRoles !== $defaultRoles) {
            $override['roles'] = $entry['roles'];
        }

        $options = [];
        foreach (['include_member_details', 'include_support_contact'] as $option) {
            if ($entry['options'][$option] !== $defaults['options'][$option]) {
                $options[$option] = $entry['options'][$option];
            }
        }
        if ($options !== []) {
            $override['options'] = $options;
        }

        return $override;
    }
}
