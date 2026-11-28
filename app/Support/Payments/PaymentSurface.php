<?php

namespace App\Support\Payments;

final class PaymentSurface
{
    public const PUBLIC_WEBSITE = 'public_website';
    public const MEMBER_PORTAL = 'member_portal';
    public const KIOSK_REGISTRATION = 'kiosk_registration';
    public const KIOSK_REGISTRATION_HANDOFF = 'kiosk_registration_handoff';
    public const KIOSK_RENEWAL = 'kiosk_renewal';
    public const POS = 'pos';

    /**
     * @return array<int, string>
     */
    public static function all(): array
    {
        return [
            self::PUBLIC_WEBSITE,
            self::MEMBER_PORTAL,
            self::KIOSK_REGISTRATION,
            self::KIOSK_REGISTRATION_HANDOFF,
            self::KIOSK_RENEWAL,
            self::POS,
        ];
    }
}
