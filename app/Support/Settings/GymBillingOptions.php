<?php

namespace App\Support\Settings;

/**
 * The option tables behind the Billing & Payments page (/settings/payments).
 *
 * Every dropdown on that page picks from a list here, and the update validator
 * checks against the same lists, so the form can only save something the page
 * actually offered.
 */
class GymBillingOptions
{
    /**
     * How many times a failed payment is tried again, and over how long.
     * `attempts` counts the first try, so "3 attempts over 7 days" means the
     * original charge plus two retries spread across a week.
     *
     * @var array<string, array{label: string, attempts: int, days: int}>
     */
    public const RETRY_RULES = [
        'none' => ['label' => 'Do not retry', 'attempts' => 1, 'days' => 0],
        '2_over_5' => ['label' => '2 attempts over 5 days', 'attempts' => 2, 'days' => 5],
        '3_over_7' => ['label' => '3 attempts over 7 days', 'attempts' => 3, 'days' => 7],
        '4_over_14' => ['label' => '4 attempts over 14 days', 'attempts' => 4, 'days' => 14],
    ];

    public const DEFAULT_RETRY_RULE = '3_over_7';

    /**
     * When GoCardless takes a Direct Debit, counted from the day the payment
     * is due.
     *
     * @var array<int, string>
     */
    public const COLLECTION_SCHEDULES = [
        0 => 'On the due date',
        1 => '1 day after due date',
        3 => '3 days after due date',
        5 => '5 days after due date',
        7 => '7 days after due date',
    ];

    public const DEFAULT_COLLECTION_SCHEDULE = 3;

    /**
     * How much warning a member gets before a Direct Debit leaves their
     * account. Direct Debit scheme rules set a floor of two working days.
     *
     * @var array<int, string>
     */
    public const PRENOTIFICATION_DAYS = [
        2 => '2 days',
        3 => '3 days',
        5 => '5 days',
        10 => '10 days',
    ];

    public const DEFAULT_PRENOTIFICATION_DAYS = 2;

    /**
     * How long a member can still sign in after a payment fails. With no
     * grace period the kiosk stops them straight away.
     *
     * @var array<int, string>
     */
    public const GRACE_PERIODS = [
        0 => 'None - stop them at the kiosk straight away',
        3 => '3 days',
        7 => '7 days',
        14 => '14 days',
        30 => '30 days',
    ];

    public const DEFAULT_GRACE_PERIOD = 0;

    /**
     * What happens to a membership nobody has paid for.
     *
     * @var array<string, string>
     */
    public const CANCEL_RULES = [
        'after_grace' => 'After grace period',
        'after_retries' => 'When retries run out',
        'manual' => 'Only when staff cancel it',
    ];

    public const DEFAULT_CANCEL_RULE = 'after_grace';

    /**
     * Which payment method a new membership is set to before anyone changes
     * it. Only methods the gym has switched on are offered.
     *
     * @var array<string, string>
     */
    public const METHOD_LABELS = [
        'stripe' => 'Stripe',
        'gocardless' => 'GoCardless',
        'paypal' => 'PayPal',
        'cash_at_reception' => 'Cash at the till',
    ];

    /**
     * The settings this page owns, and what they are before anyone touches
     * them. Read back through Gym::getSetting('payments.…').
     *
     * @return array<string, array<string, mixed>>
     */
    public static function defaults(): array
    {
        return [
            'billing' => [
                'default_method' => '',
                'auto_select_recurring' => true,
                'retry_rule' => self::DEFAULT_RETRY_RULE,
                'partial_payments' => false,
                'require_billing_address' => false,
                'automatic_receipts' => true,
                'store_cards' => true,
            ],
            'tax' => [
                'percentage' => 20.0,
                'label' => 'VAT',
                'invoice_prefix' => 'INV',
                'receipt_prefix' => 'RCP',
                'next_invoice_number' => 1,
                'next_receipt_number' => 1,
                'inclusive_pricing' => true,
                'pdf_receipts' => true,
                // Off until the owner turns it on. The rate above has a default
                // no gym chose, so it alone must never put tax on a receipt.
                'show_on_receipts' => false,
            ],
            'direct_debit' => [
                'collection_schedule_days' => self::DEFAULT_COLLECTION_SCHEDULE,
                'prenotification_days' => self::DEFAULT_PRENOTIFICATION_DAYS,
                'retry_failed' => true,
                'grace_period_days' => self::DEFAULT_GRACE_PERIOD,
                'cancel_rule' => self::DEFAULT_CANCEL_RULE,
                'refund_policy' => '',
            ],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function retryRules(): array
    {
        return array_values(array_map(
            static fn (string $key, array $rule): array => ['value' => $key, 'label' => $rule['label']],
            array_keys(self::RETRY_RULES),
            self::RETRY_RULES
        ));
    }

    /**
     * The attempt count and spacing behind a saved retry rule key.
     *
     * @return array{label: string, attempts: int, days: int}
     */
    public static function retryRule(?string $key): array
    {
        return self::RETRY_RULES[$key] ?? self::RETRY_RULES[self::DEFAULT_RETRY_RULE];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function collectionSchedules(): array
    {
        return self::numberOptions(self::COLLECTION_SCHEDULES);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function prenotificationDays(): array
    {
        return self::numberOptions(self::PRENOTIFICATION_DAYS);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function gracePeriods(): array
    {
        return self::numberOptions(self::GRACE_PERIODS);
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function cancelRules(): array
    {
        return array_values(array_map(
            static fn (string $value, string $label): array => ['value' => $value, 'label' => $label],
            array_keys(self::CANCEL_RULES),
            self::CANCEL_RULES
        ));
    }

    /**
     * @param  array<int, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private static function numberOptions(array $map): array
    {
        return array_values(array_map(
            static fn (int $value, string $label): array => ['value' => (string) $value, 'label' => $label],
            array_keys($map),
            $map
        ));
    }
}
