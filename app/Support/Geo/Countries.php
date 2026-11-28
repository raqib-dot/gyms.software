<?php

namespace App\Support\Geo;

/**
 * ISO 3166-1 alpha-2 countries with a rough centre point and the IANA time
 * zones each one observes.
 *
 * The centre points only need to be good enough to rank data-centre
 * locations by distance, so they are approximate (a large country's centroid
 * can sit hundreds of kilometres from its cities). Time zones come from PHP's
 * own tz database so they stay current with the runtime.
 */
class Countries
{
    /**
     * code => [name, latitude, longitude]
     *
     * @var array<string, array{0: string, 1: float, 2: float}>
     */
    private const COUNTRIES = [
        'AD' => ['Andorra', 42.55, 1.60],
        'AE' => ['United Arab Emirates', 24.00, 54.00],
        'AF' => ['Afghanistan', 33.00, 65.00],
        'AG' => ['Antigua and Barbuda', 17.05, -61.80],
        'AL' => ['Albania', 41.00, 20.00],
        'AM' => ['Armenia', 40.00, 45.00],
        'AO' => ['Angola', -12.50, 18.50],
        'AR' => ['Argentina', -34.00, -64.00],
        'AT' => ['Austria', 47.33, 13.33],
        'AU' => ['Australia', -27.00, 133.00],
        'AZ' => ['Azerbaijan', 40.50, 47.50],
        'BA' => ['Bosnia and Herzegovina', 44.00, 18.00],
        'BB' => ['Barbados', 13.17, -59.53],
        'BD' => ['Bangladesh', 24.00, 90.00],
        'BE' => ['Belgium', 50.83, 4.00],
        'BF' => ['Burkina Faso', 13.00, -2.00],
        'BG' => ['Bulgaria', 43.00, 25.00],
        'BH' => ['Bahrain', 26.00, 50.55],
        'BJ' => ['Benin', 9.50, 2.25],
        'BN' => ['Brunei', 4.50, 114.67],
        'BO' => ['Bolivia', -17.00, -65.00],
        'BR' => ['Brazil', -10.00, -55.00],
        'BS' => ['Bahamas', 24.25, -76.00],
        'BT' => ['Bhutan', 27.50, 90.50],
        'BW' => ['Botswana', -22.00, 24.00],
        'BY' => ['Belarus', 53.00, 28.00],
        'BZ' => ['Belize', 17.25, -88.75],
        'CA' => ['Canada', 56.00, -96.00],
        'CD' => ['Congo (DRC)', 0.00, 25.00],
        'CG' => ['Congo', -1.00, 15.00],
        'CH' => ['Switzerland', 47.00, 8.00],
        'CI' => ["Côte d'Ivoire", 8.00, -5.00],
        'CL' => ['Chile', -30.00, -71.00],
        'CM' => ['Cameroon', 6.00, 12.00],
        'CN' => ['China', 35.00, 105.00],
        'CO' => ['Colombia', 4.00, -72.00],
        'CR' => ['Costa Rica', 10.00, -84.00],
        'CU' => ['Cuba', 21.50, -80.00],
        'CV' => ['Cabo Verde', 16.00, -24.00],
        'CY' => ['Cyprus', 35.00, 33.00],
        'CZ' => ['Czechia', 49.75, 15.50],
        'DE' => ['Germany', 51.00, 9.00],
        'DK' => ['Denmark', 56.00, 10.00],
        'DO' => ['Dominican Republic', 19.00, -70.67],
        'DZ' => ['Algeria', 28.00, 3.00],
        'EC' => ['Ecuador', -2.00, -77.50],
        'EE' => ['Estonia', 59.00, 26.00],
        'EG' => ['Egypt', 27.00, 30.00],
        'ES' => ['Spain', 40.00, -4.00],
        'ET' => ['Ethiopia', 8.00, 38.00],
        'FI' => ['Finland', 64.00, 26.00],
        'FJ' => ['Fiji', -18.00, 175.00],
        'FR' => ['France', 46.00, 2.00],
        'GA' => ['Gabon', -1.00, 11.75],
        'GB' => ['United Kingdom', 54.00, -2.00],
        'GD' => ['Grenada', 12.12, -61.67],
        'GE' => ['Georgia', 42.00, 43.50],
        'GH' => ['Ghana', 8.00, -2.00],
        'GI' => ['Gibraltar', 36.13, -5.35],
        'GR' => ['Greece', 39.00, 22.00],
        'GT' => ['Guatemala', 15.50, -90.25],
        'GY' => ['Guyana', 5.00, -59.00],
        'HK' => ['Hong Kong', 22.32, 114.17],
        'HN' => ['Honduras', 15.00, -86.50],
        'HR' => ['Croatia', 45.17, 15.50],
        'HT' => ['Haiti', 19.00, -72.42],
        'HU' => ['Hungary', 47.00, 20.00],
        'ID' => ['Indonesia', -5.00, 120.00],
        'IE' => ['Ireland', 53.00, -8.00],
        'IL' => ['Israel', 31.50, 34.75],
        'IM' => ['Isle of Man', 54.23, -4.55],
        'IN' => ['India', 20.00, 77.00],
        'IQ' => ['Iraq', 33.00, 44.00],
        'IR' => ['Iran', 32.00, 53.00],
        'IS' => ['Iceland', 65.00, -18.00],
        'IT' => ['Italy', 42.83, 12.83],
        'JE' => ['Jersey', 49.21, -2.13],
        'JM' => ['Jamaica', 18.25, -77.50],
        'JO' => ['Jordan', 31.00, 36.00],
        'JP' => ['Japan', 36.00, 138.00],
        'KE' => ['Kenya', 1.00, 38.00],
        'KH' => ['Cambodia', 13.00, 105.00],
        'KR' => ['South Korea', 37.00, 127.50],
        'KW' => ['Kuwait', 29.34, 47.66],
        'KY' => ['Cayman Islands', 19.50, -80.50],
        'KZ' => ['Kazakhstan', 48.00, 68.00],
        'LA' => ['Laos', 18.00, 105.00],
        'LB' => ['Lebanon', 33.83, 35.83],
        'LI' => ['Liechtenstein', 47.17, 9.53],
        'LK' => ['Sri Lanka', 7.00, 81.00],
        'LT' => ['Lithuania', 56.00, 24.00],
        'LU' => ['Luxembourg', 49.75, 6.17],
        'LV' => ['Latvia', 57.00, 25.00],
        'LY' => ['Libya', 25.00, 17.00],
        'MA' => ['Morocco', 32.00, -5.00],
        'MC' => ['Monaco', 43.73, 7.42],
        'MD' => ['Moldova', 47.00, 29.00],
        'ME' => ['Montenegro', 42.50, 19.30],
        'MG' => ['Madagascar', -20.00, 47.00],
        'MK' => ['North Macedonia', 41.83, 22.00],
        'ML' => ['Mali', 17.00, -4.00],
        'MM' => ['Myanmar', 22.00, 98.00],
        'MN' => ['Mongolia', 46.00, 105.00],
        'MO' => ['Macao', 22.17, 113.55],
        'MT' => ['Malta', 35.83, 14.58],
        'MU' => ['Mauritius', -20.28, 57.55],
        'MV' => ['Maldives', 3.25, 73.00],
        'MX' => ['Mexico', 23.00, -102.00],
        'MY' => ['Malaysia', 2.50, 112.50],
        'MZ' => ['Mozambique', -18.25, 35.00],
        'NA' => ['Namibia', -22.00, 17.00],
        'NG' => ['Nigeria', 10.00, 8.00],
        'NI' => ['Nicaragua', 13.00, -85.00],
        'NL' => ['Netherlands', 52.50, 5.75],
        'NO' => ['Norway', 62.00, 10.00],
        'NP' => ['Nepal', 28.00, 84.00],
        'NZ' => ['New Zealand', -41.00, 174.00],
        'OM' => ['Oman', 21.00, 57.00],
        'PA' => ['Panama', 9.00, -80.00],
        'PE' => ['Peru', -10.00, -76.00],
        'PH' => ['Philippines', 13.00, 122.00],
        'PK' => ['Pakistan', 30.00, 70.00],
        'PL' => ['Poland', 52.00, 20.00],
        'PR' => ['Puerto Rico', 18.25, -66.50],
        'PT' => ['Portugal', 39.50, -8.00],
        'PY' => ['Paraguay', -23.00, -58.00],
        'QA' => ['Qatar', 25.50, 51.25],
        'RO' => ['Romania', 46.00, 25.00],
        'RS' => ['Serbia', 44.00, 21.00],
        'RU' => ['Russia', 60.00, 100.00],
        'RW' => ['Rwanda', -2.00, 30.00],
        'SA' => ['Saudi Arabia', 25.00, 45.00],
        'SE' => ['Sweden', 62.00, 15.00],
        'SG' => ['Singapore', 1.37, 103.80],
        'SI' => ['Slovenia', 46.00, 15.00],
        'SK' => ['Slovakia', 48.67, 19.50],
        'SN' => ['Senegal', 14.00, -14.00],
        'SV' => ['El Salvador', 13.83, -88.92],
        'TH' => ['Thailand', 15.00, 100.00],
        'TN' => ['Tunisia', 34.00, 9.00],
        'TR' => ['Türkiye', 39.00, 35.00],
        'TT' => ['Trinidad and Tobago', 11.00, -61.00],
        'TW' => ['Taiwan', 23.50, 121.00],
        'TZ' => ['Tanzania', -6.00, 35.00],
        'UA' => ['Ukraine', 49.00, 32.00],
        'UG' => ['Uganda', 1.00, 32.00],
        'US' => ['United States', 38.00, -97.00],
        'UY' => ['Uruguay', -33.00, -56.00],
        'UZ' => ['Uzbekistan', 41.00, 64.00],
        'VE' => ['Venezuela', 8.00, -66.00],
        'VN' => ['Vietnam', 16.17, 107.83],
        'ZA' => ['South Africa', -29.00, 24.00],
        'ZM' => ['Zambia', -15.00, 30.00],
        'ZW' => ['Zimbabwe', -20.00, 30.00],
    ];

    /**
     * For countries spanning several zones, the one most gyms will want listed
     * first (PHP returns them alphabetically, which puts America/Adak ahead of
     * America/New_York for the US).
     *
     * @var array<string, string>
     */
    private const PREFERRED_TIMEZONES = [
        'AR' => 'America/Argentina/Buenos_Aires',
        'AU' => 'Australia/Sydney',
        'BR' => 'America/Sao_Paulo',
        'CA' => 'America/Toronto',
        'CD' => 'Africa/Kinshasa',
        'CL' => 'America/Santiago',
        'CN' => 'Asia/Shanghai',
        'CY' => 'Asia/Nicosia',
        'DE' => 'Europe/Berlin',
        'EC' => 'America/Guayaquil',
        'ES' => 'Europe/Madrid',
        'FR' => 'Europe/Paris',
        'GB' => 'Europe/London',
        'ID' => 'Asia/Jakarta',
        'KZ' => 'Asia/Almaty',
        'MN' => 'Asia/Ulaanbaatar',
        'MX' => 'America/Mexico_City',
        'MY' => 'Asia/Kuala_Lumpur',
        'NZ' => 'Pacific/Auckland',
        'PT' => 'Europe/Lisbon',
        'RU' => 'Europe/Moscow',
        'UA' => 'Europe/Kyiv',
        'US' => 'America/New_York',
        'UZ' => 'Asia/Tashkent',
        'ZA' => 'Africa/Johannesburg',
    ];

    /**
     * @return array<int, array{code: string, name: string, lat: float, lng: float}>
     */
    public static function all(): array
    {
        $rows = [];
        foreach (self::COUNTRIES as $code => [$name, $lat, $lng]) {
            $rows[] = ['code' => $code, 'name' => $name, 'lat' => $lat, 'lng' => $lng];
        }

        usort($rows, fn (array $a, array $b): int => strcmp($a['name'], $b['name']));

        return $rows;
    }

    /**
     * @return array<int, string>
     */
    public static function codes(): array
    {
        return array_keys(self::COUNTRIES);
    }

    public static function has(?string $code): bool
    {
        return isset(self::COUNTRIES[self::normalizeCode($code)]);
    }

    public static function name(?string $code): ?string
    {
        return self::COUNTRIES[self::normalizeCode($code)][0] ?? null;
    }

    /**
     * @return array{lat: float, lng: float}|null
     */
    public static function centre(?string $code): ?array
    {
        $row = self::COUNTRIES[self::normalizeCode($code)] ?? null;

        return $row ? ['lat' => $row[1], 'lng' => $row[2]] : null;
    }

    /**
     * IANA zones observed in a country, e.g. ['Europe/London'] for GB.
     *
     * @return array<int, string>
     */
    public static function timezones(?string $code): array
    {
        $normalized = self::normalizeCode($code);
        if ($normalized === '') {
            return [];
        }

        try {
            $zones = \DateTimeZone::listIdentifiers(\DateTimeZone::PER_COUNTRY, $normalized);
        } catch (\Throwable) {
            return [];
        }

        $zones = is_array($zones) ? array_values($zones) : [];

        $preferred = self::PREFERRED_TIMEZONES[$normalized] ?? null;
        if ($preferred !== null && in_array($preferred, $zones, true)) {
            $zones = array_values(array_merge([$preferred], array_diff($zones, [$preferred])));
        }

        return $zones;
    }

    /**
     * Great-circle distance in kilometres between two points.
     */
    public static function distanceKm(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadiusKm = 6371.0;
        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) ** 2
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin($dLng / 2) ** 2;

        return $earthRadiusKm * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    public static function normalizeCode(?string $code): string
    {
        return strtoupper(trim((string) $code));
    }
}
