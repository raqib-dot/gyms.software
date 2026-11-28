<?php

namespace App\Support;

use libphonenumber\NumberParseException;
use libphonenumber\PhoneNumberFormat;
use libphonenumber\PhoneNumberUtil;

/**
 * Phone numbers are stored as people type them. Our own forms suggest
 * "+1 555 123 4567" and "+44 7700 900000", and people also type a local
 * number such as 07700 900123. Twilio needs +447700900123, so SMS code
 * reads numbers through here instead of expecting the stored text to
 * already be in that form.
 */
final class SmsPhoneNumber
{
    private const E164 = '/^\+[1-9]\d{6,14}$/';

    /**
     * The number in the +447700900123 form, or null when it cannot be one.
     * A number without a country code is read as a number in $defaultRegion
     * (a two-letter country code, such as the gym's country).
     */
    public static function toE164(?string $phone, ?string $defaultRegion = null): ?string
    {
        $compact = self::compact($phone);
        if ($compact === '') {
            return null;
        }

        if (preg_match(self::E164, $compact) === 1) {
            return $compact;
        }

        $region = strtoupper(trim((string) $defaultRegion));
        if (preg_match('/^\d{6,15}$/', $compact) !== 1 || preg_match('/^[A-Z]{2}$/', $region) !== 1) {
            return null;
        }

        try {
            $util = PhoneNumberUtil::getInstance();
            $number = $util->parse($compact, $region);
            // "Possible" checks the length for that country only. Checking
            // number ranges as well would turn away real numbers from ranges
            // newer than the library's data; Twilio says if one is not real.
            if (! $util->isPossibleNumber($number)) {
                return null;
            }

            $e164 = $util->format($number, PhoneNumberFormat::E164);
        } catch (NumberParseException) {
            return null;
        }

        return preg_match(self::E164, $e164) === 1 ? $e164 : null;
    }

    /**
     * Whether a number needs the gym's country to be read, because it was
     * typed without a country code.
     */
    public static function needsRegion(?string $phone): bool
    {
        $compact = self::compact($phone);

        return $compact !== '' && ! str_starts_with($compact, '+');
    }

    /**
     * Whether the text is already in the +447700900123 form, with nothing
     * around it. Before numbers were read through toE164(), this was the
     * only form a phone could be verified in.
     */
    public static function isE164(?string $phone): bool
    {
        return preg_match(self::E164, trim((string) $phone)) === 1;
    }

    /**
     * Whether two typed numbers are the same number written differently,
     * such as "+44 7700 900123" and "+447700900123". With the gym's country,
     * a local "07700 900123" also matches "+44 7700 900123".
     */
    public static function sameNumber(?string $a, ?string $b, ?string $defaultRegion = null): bool
    {
        if (self::compact($a) === self::compact($b)) {
            return true;
        }

        $e164 = self::toE164($a, $defaultRegion);

        return $e164 !== null && $e164 === self::toE164($b, $defaultRegion);
    }

    /**
     * The number with its formatting taken out: spaces, dashes, dots,
     * brackets and slashes, a "(0)" written after the country code, and a
     * leading 00 in place of +.
     */
    public static function compact(?string $phone): string
    {
        $value = trim((string) $phone);
        if ($value === '') {
            return '';
        }

        // "+44 (0)7700 900123": the 0 is dialled only inside the country.
        $value = (string) preg_replace('/\(\s*0\s*\)/', '', $value);
        $value = (string) preg_replace('/[\s\x{00A0}\-\.\(\)\/]+/u', '', $value);

        if (str_starts_with($value, '00')) {
            $value = '+' . substr($value, 2);
        }

        return $value;
    }
}
