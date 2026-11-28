<?php

namespace App\Support\Settings;

use App\Support\Geo\CountryLocales;
use Illuminate\Support\Carbon;

/**
 * The option tables behind the General Settings page (/settings/gym).
 *
 * Everything the page offers in a dropdown is listed here so the React payload
 * and the update validator agree on what is selectable.
 */
class GymGeneralOptions
{
    public const DAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /** Storage format => the sample date shown in the picker. */
    public const DATE_FORMATS = [
        'j M Y' => 'DD MMM YYYY',
        'd/m/Y' => 'DD/MM/YYYY',
        'm/d/Y' => 'MM/DD/YYYY',
        'Y-m-d' => 'YYYY-MM-DD',
        'D, j M Y' => 'DDD, DD MMM YYYY',
    ];

    public const TIME_FORMATS = ['24', '12'];

    public const WEEK_STARTS = ['monday', 'sunday', 'saturday'];

    public const SOCIAL_NETWORKS = ['facebook', 'twitter', 'instagram', 'tiktok', 'youtube', 'linkedin'];

    /**
     * Currencies the gym can price memberships in. The list lives in
     * CountryLocales (it covers every trading country's local currency,
     * including all of Asia); these are only the ones pinned to the top of
     * the picker.
     *
     * @var array<int, string>
     */
    private const PINNED_CURRENCIES = ['GBP', 'EUR', 'USD', 'AUD', 'CAD'];

    /**
     * Countries a gym can trade from, with the dial code the phone field uses.
     * `gyms.country` holds the two-letter code, so that is the key here too.
     * Asian countries (and their currencies, locales and languages) come from
     * CountryLocales and are merged in by countries().
     *
     * @var array<string, array{name: string, dial: string}>
     */
    private const COUNTRIES = [
        'GB' => ['name' => 'United Kingdom', 'dial' => '+44'],
        'IE' => ['name' => 'Ireland', 'dial' => '+353'],
        'US' => ['name' => 'United States', 'dial' => '+1'],
        'CA' => ['name' => 'Canada', 'dial' => '+1'],
        'AU' => ['name' => 'Australia', 'dial' => '+61'],
        'NZ' => ['name' => 'New Zealand', 'dial' => '+64'],
        'AT' => ['name' => 'Austria', 'dial' => '+43'],
        'BE' => ['name' => 'Belgium', 'dial' => '+32'],
        'BG' => ['name' => 'Bulgaria', 'dial' => '+359'],
        'BR' => ['name' => 'Brazil', 'dial' => '+55'],
        'CH' => ['name' => 'Switzerland', 'dial' => '+41'],
        'CY' => ['name' => 'Cyprus', 'dial' => '+357'],
        'CZ' => ['name' => 'Czechia', 'dial' => '+420'],
        'DE' => ['name' => 'Germany', 'dial' => '+49'],
        'DK' => ['name' => 'Denmark', 'dial' => '+45'],
        'EE' => ['name' => 'Estonia', 'dial' => '+372'],
        'ES' => ['name' => 'Spain', 'dial' => '+34'],
        'FI' => ['name' => 'Finland', 'dial' => '+358'],
        'FR' => ['name' => 'France', 'dial' => '+33'],
        'GR' => ['name' => 'Greece', 'dial' => '+30'],
        'HK' => ['name' => 'Hong Kong', 'dial' => '+852'],
        'HR' => ['name' => 'Croatia', 'dial' => '+385'],
        'HU' => ['name' => 'Hungary', 'dial' => '+36'],
        'IN' => ['name' => 'India', 'dial' => '+91'],
        'IT' => ['name' => 'Italy', 'dial' => '+39'],
        'JP' => ['name' => 'Japan', 'dial' => '+81'],
        'LT' => ['name' => 'Lithuania', 'dial' => '+370'],
        'LU' => ['name' => 'Luxembourg', 'dial' => '+352'],
        'LV' => ['name' => 'Latvia', 'dial' => '+371'],
        'MT' => ['name' => 'Malta', 'dial' => '+356'],
        'MX' => ['name' => 'Mexico', 'dial' => '+52'],
        'MY' => ['name' => 'Malaysia', 'dial' => '+60'],
        'NL' => ['name' => 'Netherlands', 'dial' => '+31'],
        'NO' => ['name' => 'Norway', 'dial' => '+47'],
        'PL' => ['name' => 'Poland', 'dial' => '+48'],
        'PT' => ['name' => 'Portugal', 'dial' => '+351'],
        'RO' => ['name' => 'Romania', 'dial' => '+40'],
        'SE' => ['name' => 'Sweden', 'dial' => '+46'],
        'SG' => ['name' => 'Singapore', 'dial' => '+65'],
        'SI' => ['name' => 'Slovenia', 'dial' => '+386'],
        'SK' => ['name' => 'Slovakia', 'dial' => '+421'],
        'TH' => ['name' => 'Thailand', 'dial' => '+66'],
        'AE' => ['name' => 'United Arab Emirates', 'dial' => '+971'],
        'ZA' => ['name' => 'South Africa', 'dial' => '+27'],
    ];

    /** Timezones offered in the picker, in the order they are shown. */
    private const TIMEZONES = [
        'Europe/London',
        'Europe/Dublin',
        'Europe/Lisbon',
        'Europe/Paris',
        'Europe/Berlin',
        'Europe/Madrid',
        'Europe/Rome',
        'Europe/Amsterdam',
        'Europe/Brussels',
        'Europe/Zurich',
        'Europe/Stockholm',
        'Europe/Oslo',
        'Europe/Copenhagen',
        'Europe/Warsaw',
        'Europe/Prague',
        'Europe/Athens',
        'Europe/Bucharest',
        'Europe/Moscow',
        'Africa/Johannesburg',
        'Asia/Dubai',
        'Asia/Kolkata',
        'Asia/Bangkok',
        'Asia/Singapore',
        'Asia/Hong_Kong',
        'Asia/Tokyo',
        'Australia/Perth',
        'Australia/Brisbane',
        'Australia/Sydney',
        'Pacific/Auckland',
        'America/Sao_Paulo',
        'America/New_York',
        'America/Toronto',
        'America/Chicago',
        'America/Mexico_City',
        'America/Denver',
        'America/Los_Angeles',
        'America/Vancouver',
    ];

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function timezones(?string $current = null): array
    {
        $names = self::TIMEZONES;
        $current = trim((string) $current);

        if ($current !== '' && ! in_array($current, $names, true)) {
            array_unshift($names, $current);
        }

        $options = [];

        foreach ($names as $name) {
            $options[] = [
                'value' => $name,
                'label' => self::timezoneLabel($name),
            ];
        }

        return $options;
    }

    private static function timezoneLabel(string $timezone): string
    {
        try {
            $offset = Carbon::now($timezone)->getOffset();
        } catch (\Throwable) {
            return $timezone;
        }

        $sign = $offset < 0 ? '-' : '+';
        $offset = abs($offset);
        $hours = intdiv($offset, 3600);
        $minutes = intdiv($offset % 3600, 60);
        $city = str_replace('_', ' ', (string) (explode('/', $timezone)[1] ?? $timezone));

        return sprintf('(GMT%s%d%s) %s', $sign, $hours, $minutes > 0 ? ':'.$minutes : '', $city);
    }

    /**
     * Pinned currencies first, then the rest alphabetically.
     *
     * @return array<string, array{symbol: string, name: string}>
     */
    private static function currencyTable(): array
    {
        $all = CountryLocales::currencies();
        $ordered = [];

        foreach (self::PINNED_CURRENCIES as $code) {
            if (isset($all[$code])) {
                $ordered[$code] = $all[$code];
            }
        }

        $rest = array_diff_key($all, $ordered);
        ksort($rest);

        return $ordered + $rest;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function currencies(): array
    {
        $options = [];

        foreach (self::currencyTable() as $code => $currency) {
            $options[] = [
                'value' => $code,
                'label' => sprintf('%s (%s) — %s', $code, $currency['symbol'], $currency['name']),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, string>
     */
    public static function currencyCodes(): array
    {
        return array_keys(self::currencyTable());
    }

    /**
     * Code => symbol, for anything that renders an amount preview.
     *
     * @return array<string, string>
     */
    public static function currencySymbols(): array
    {
        return array_map(static fn (array $currency): string => $currency['symbol'], self::currencyTable());
    }

    /**
     * @return array<int, array{value: string, label: string, dial: string}>
     */
    public static function countries(?string $current = null): array
    {
        $countries = self::allCountries();
        $current = strtoupper(trim((string) $current));

        // A gym set up before this list existed may hold a code that is not on
        // it; keep the stored value selectable so saving does not lose it.
        if ($current !== '' && ! array_key_exists($current, $countries)) {
            $countries = [$current => ['name' => $current, 'dial' => '']] + $countries;
        }

        $options = [];

        foreach ($countries as $code => $country) {
            $options[] = [
                'value' => $code,
                'label' => $country['name'],
                'dial' => $country['dial'],
            ];
        }

        return $options;
    }

    /**
     * The shipped list followed by every CountryLocales country it lacks
     * (Asia, the Gulf, the rest of Europe), the additions sorted by name.
     *
     * @return array<string, array{name: string, dial: string}>
     */
    private static function allCountries(): array
    {
        $extra = [];
        foreach (CountryLocales::all() as $code => $country) {
            if (! array_key_exists($code, self::COUNTRIES)) {
                $extra[$code] = ['name' => $country['name'], 'dial' => $country['dial']];
            }
        }
        uasort($extra, static fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return self::COUNTRIES + $extra;
    }

    /**
     * @return array<int, string>
     */
    public static function countryCodes(): array
    {
        return array_keys(self::allCountries());
    }

    public static function dialCodeFor(?string $countryCode): string
    {
        return self::allCountries()[strtoupper(trim((string) $countryCode))]['dial'] ?? '';
    }

    /**
     * Dial codes for the phone field, one row per distinct code.
     *
     * @return array<int, array{value: string, label: string, code: string}>
     */
    public static function dialCodes(): array
    {
        $seen = [];
        $options = [];

        foreach (self::allCountries() as $code => $country) {
            if ($country['dial'] === '' || in_array($country['dial'], $seen, true)) {
                continue;
            }

            $seen[] = $country['dial'];
            $options[] = [
                'value' => $country['dial'],
                'label' => $country['name'],
                'code' => $code,
            ];
        }

        usort($options, static fn (array $a, array $b): int => strcmp($a['label'], $b['label']));

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function dateFormats(string $timezone = 'UTC'): array
    {
        try {
            $sample = Carbon::now($timezone);
        } catch (\Throwable) {
            $sample = Carbon::now();
        }

        $options = [];

        foreach (self::DATE_FORMATS as $format => $pattern) {
            $options[] = [
                'value' => $format,
                'label' => $sample->format($format).' ('.$pattern.')',
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function timeFormats(): array
    {
        return [
            ['value' => '24', 'label' => '24 hour (13:45)'],
            ['value' => '12', 'label' => '12 hour (1:45 PM)'],
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    public static function weekStarts(): array
    {
        return [
            ['value' => 'monday', 'label' => 'Monday'],
            ['value' => 'sunday', 'label' => 'Sunday'],
            ['value' => 'saturday', 'label' => 'Saturday'],
        ];
    }

    /**
     * Every half hour of the day, plus 23:59 so a gym can close at midnight.
     *
     * @return array<int, string>
     */
    public static function timesOfDay(): array
    {
        $times = [];

        for ($minutes = 0; $minutes < 24 * 60; $minutes += 30) {
            $times[] = sprintf('%02d:%02d', intdiv($minutes, 60), $minutes % 60);
        }

        $times[] = '23:59';

        return $times;
    }
}
