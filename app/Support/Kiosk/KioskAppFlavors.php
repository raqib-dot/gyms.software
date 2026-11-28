<?php

namespace App\Support\Kiosk;

use App\Models\KioskLink;

/**
 * The Android kiosk wrapper ships one app per terminal type. Gradle names its
 * product flavors without the underscore ("checkin"), while the rest of the
 * platform uses the KioskLink type ("check_in"), so downloads are keyed on the
 * KioskLink type and the flavor name is derived when a file needs naming.
 *
 * See android-kiosk-webview/app/build.gradle for the flavor list and each
 * flavor's kiosk_pairing_type string.
 */
final class KioskAppFlavors
{
    /**
     * Terminal types that have an app build, in the order gyms set them up.
     *
     * @return list<string>
     */
    public static function types(): array
    {
        return KioskLink::validTypes();
    }

    public static function isValidType(?string $type): bool
    {
        return in_array($type, self::types(), true);
    }

    /**
     * The Gradle product flavor for a terminal type: "check_in" -> "checkin".
     */
    public static function gradleFlavor(string $type): string
    {
        return str_replace('_', '', $type);
    }

    /**
     * The terminal type behind a Gradle product flavor: "checkin" -> "check_in".
     * Returns null for a directory that is not one of our flavors.
     */
    public static function typeForGradleFlavor(string $flavor): ?string
    {
        $flavor = strtolower(trim($flavor));

        foreach (self::types() as $type) {
            if (self::gradleFlavor($type) === $flavor) {
                return $type;
            }
        }

        return null;
    }

    /**
     * Strip the flavor suffix Gradle appends to the version name, so
     * "1.4.0-checkin" reads back as "1.4.0" on the downloads page.
     */
    public static function stripVersionSuffix(string $versionName, string $type): string
    {
        $suffix = '-'.self::gradleFlavor($type);

        return str_ends_with($versionName, $suffix)
            ? substr($versionName, 0, -strlen($suffix))
            : $versionName;
    }

    /**
     * What the tablet's home screen calls the app once it is installed.
     */
    public static function appName(string $type): string
    {
        return match ($type) {
            KioskLink::TYPE_CHECK_IN => 'Check In',
            KioskLink::TYPE_CHECK_OUT => 'Check Out',
            KioskLink::TYPE_REGISTRATION => 'Registration',
            KioskLink::TYPE_CLASSES => 'Classes',
            KioskLink::TYPE_POS => 'POS',
            default => KioskLink::typeLabel($type),
        };
    }

    /**
     * One line telling an owner which terminal a build is for.
     */
    public static function description(string $type): string
    {
        return match ($type) {
            KioskLink::TYPE_CHECK_IN => 'Members sign in here at the door.',
            KioskLink::TYPE_CHECK_OUT => 'Members check out here as they leave.',
            KioskLink::TYPE_REGISTRATION => 'New members sign up here.',
            KioskLink::TYPE_CLASSES => 'Members book classes here.',
            KioskLink::TYPE_POS => 'Staff sell drinks and add-ons here.',
            default => '',
        };
    }
}
