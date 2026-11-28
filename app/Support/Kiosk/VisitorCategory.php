<?php

namespace App\Support\Kiosk;

/**
 * Who a site visitor is, in the four kinds the registration kiosk offers.
 *
 * The kiosk asks this before it asks anything else, so the front desk and the
 * sign-out sheet can both say what somebody standing in the building is here
 * as. It is not the reason they gave for the visit — that stays in the gym's
 * own records; this is only the tile they tapped.
 */
final class VisitorCategory
{
    public const EMERGENCY = 'emergency';
    public const DELIVERY = 'delivery';
    public const CONTRACTOR = 'contractor';
    public const AUTHORISED = 'authorised';

    /** @var array<string, string> */
    private const LABELS = [
        self::EMERGENCY => 'Emergency services',
        self::DELIVERY => 'Delivery personnel',
        self::CONTRACTOR => 'Contractor',
        self::AUTHORISED => 'Authorised visit',
    ];

    /**
     * The reason each kiosk tile writes, so visits taken before the category
     * was stored can still be placed. Emergency is a prefix: that tile appends
     * the service ("Emergency services: Police").
     *
     * @var array<string, string>
     */
    private const REASONS = [
        'Emergency services' => self::EMERGENCY,
        'Delivery' => self::DELIVERY,
        'Contractor / tradesperson' => self::CONTRACTOR,
        'Authorised visit' => self::AUTHORISED,
    ];

    /** @return array<int, string> */
    public static function keys(): array
    {
        return array_keys(self::LABELS);
    }

    /** The key as stored, or null for anything that is not one of the four. */
    public static function normalise(mixed $value): ?string
    {
        $key = is_string($value) ? strtolower(trim($value)) : '';

        return array_key_exists($key, self::LABELS) ? $key : null;
    }

    /** What the desk and the sign-out sheet show, or null when unknown. */
    public static function label(mixed $key): ?string
    {
        $key = self::normalise($key);

        return $key === null ? null : self::LABELS[$key];
    }

    /**
     * Place a visit recorded before guest_category existed.
     *
     * Member-guest visits carry their own reasons ("Day pass", "Free trial"),
     * none of which collide with these four, so anything unrecognised is left
     * uncategorised rather than guessed at.
     */
    public static function fromReason(?string $reason): ?string
    {
        $reason = trim((string) $reason);
        if ($reason === '') {
            return null;
        }

        foreach (self::REASONS as $written => $key) {
            if ($reason === $written || str_starts_with($reason, $written.':')) {
                return $key;
            }
        }

        return null;
    }
}
