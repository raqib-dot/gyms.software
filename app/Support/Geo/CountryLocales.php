<?php

namespace App\Support\Geo;

/**
 * Per-country locale defaults for the regions the platform sells into: the
 * local currency a gym prices its memberships in, the UI locale to suggest,
 * the languages spoken there, the dial code and the main timezone.
 *
 * Asian countries are covered in full; Europe, the Americas and Oceania carry
 * the entries the onboarding wizard and settings pages already relied on.
 * `Countries` (names + coordinates) stays the master list of country codes —
 * this registry only adds the locale-facing detail on top.
 */
final class CountryLocales
{
    /**
     * @var array<string, array{name: string, currency: string, locale: string, languages: array<int, string>, dial: string, timezone: string, region: string}>
     */
    private const COUNTRIES = [
        // ------------------------------------------------------------------
        // Asia — East
        // ------------------------------------------------------------------
        'JP' => ['name' => 'Japan', 'currency' => 'JPY', 'locale' => 'ja', 'languages' => ['ja', 'en'], 'dial' => '+81', 'timezone' => 'Asia/Tokyo', 'region' => 'asia'],
        'KR' => ['name' => 'South Korea', 'currency' => 'KRW', 'locale' => 'ko', 'languages' => ['ko', 'en'], 'dial' => '+82', 'timezone' => 'Asia/Seoul', 'region' => 'asia'],
        'CN' => ['name' => 'China', 'currency' => 'CNY', 'locale' => 'zh_CN', 'languages' => ['zh_CN', 'en'], 'dial' => '+86', 'timezone' => 'Asia/Shanghai', 'region' => 'asia'],
        'TW' => ['name' => 'Taiwan', 'currency' => 'TWD', 'locale' => 'zh_TW', 'languages' => ['zh_TW', 'en'], 'dial' => '+886', 'timezone' => 'Asia/Taipei', 'region' => 'asia'],
        'HK' => ['name' => 'Hong Kong', 'currency' => 'HKD', 'locale' => 'zh_TW', 'languages' => ['zh_TW', 'en', 'zh_CN'], 'dial' => '+852', 'timezone' => 'Asia/Hong_Kong', 'region' => 'asia'],
        'MO' => ['name' => 'Macao', 'currency' => 'MOP', 'locale' => 'zh_TW', 'languages' => ['zh_TW', 'pt_BR', 'en'], 'dial' => '+853', 'timezone' => 'Asia/Macau', 'region' => 'asia'],
        'MN' => ['name' => 'Mongolia', 'currency' => 'MNT', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+976', 'timezone' => 'Asia/Ulaanbaatar', 'region' => 'asia'],

        // ------------------------------------------------------------------
        // Asia — South-East
        // ------------------------------------------------------------------
        'SG' => ['name' => 'Singapore', 'currency' => 'SGD', 'locale' => 'en', 'languages' => ['en', 'zh_CN', 'ms'], 'dial' => '+65', 'timezone' => 'Asia/Singapore', 'region' => 'asia'],
        'MY' => ['name' => 'Malaysia', 'currency' => 'MYR', 'locale' => 'ms', 'languages' => ['ms', 'en', 'zh_CN'], 'dial' => '+60', 'timezone' => 'Asia/Kuala_Lumpur', 'region' => 'asia'],
        'ID' => ['name' => 'Indonesia', 'currency' => 'IDR', 'locale' => 'id', 'languages' => ['id', 'en'], 'dial' => '+62', 'timezone' => 'Asia/Jakarta', 'region' => 'asia'],
        'TH' => ['name' => 'Thailand', 'currency' => 'THB', 'locale' => 'th', 'languages' => ['th', 'en'], 'dial' => '+66', 'timezone' => 'Asia/Bangkok', 'region' => 'asia'],
        'VN' => ['name' => 'Vietnam', 'currency' => 'VND', 'locale' => 'vi', 'languages' => ['vi', 'en'], 'dial' => '+84', 'timezone' => 'Asia/Ho_Chi_Minh', 'region' => 'asia'],
        'PH' => ['name' => 'Philippines', 'currency' => 'PHP', 'locale' => 'en', 'languages' => ['en', 'tl'], 'dial' => '+63', 'timezone' => 'Asia/Manila', 'region' => 'asia'],
        'KH' => ['name' => 'Cambodia', 'currency' => 'KHR', 'locale' => 'en', 'languages' => ['km', 'en'], 'dial' => '+855', 'timezone' => 'Asia/Phnom_Penh', 'region' => 'asia'],
        'LA' => ['name' => 'Laos', 'currency' => 'LAK', 'locale' => 'en', 'languages' => ['lo', 'en'], 'dial' => '+856', 'timezone' => 'Asia/Vientiane', 'region' => 'asia'],
        'MM' => ['name' => 'Myanmar', 'currency' => 'MMK', 'locale' => 'en', 'languages' => ['my', 'en'], 'dial' => '+95', 'timezone' => 'Asia/Yangon', 'region' => 'asia'],
        'BN' => ['name' => 'Brunei', 'currency' => 'BND', 'locale' => 'ms', 'languages' => ['ms', 'en'], 'dial' => '+673', 'timezone' => 'Asia/Brunei', 'region' => 'asia'],
        'TL' => ['name' => 'Timor-Leste', 'currency' => 'USD', 'locale' => 'id', 'languages' => ['pt_BR', 'id', 'en'], 'dial' => '+670', 'timezone' => 'Asia/Dili', 'region' => 'asia'],

        // ------------------------------------------------------------------
        // Asia — South
        // ------------------------------------------------------------------
        'IN' => ['name' => 'India', 'currency' => 'INR', 'locale' => 'en', 'languages' => ['en', 'hi', 'ta'], 'dial' => '+91', 'timezone' => 'Asia/Kolkata', 'region' => 'asia'],
        'PK' => ['name' => 'Pakistan', 'currency' => 'PKR', 'locale' => 'en', 'languages' => ['en', 'ur'], 'dial' => '+92', 'timezone' => 'Asia/Karachi', 'region' => 'asia'],
        'BD' => ['name' => 'Bangladesh', 'currency' => 'BDT', 'locale' => 'en', 'languages' => ['bn', 'en'], 'dial' => '+880', 'timezone' => 'Asia/Dhaka', 'region' => 'asia'],
        'LK' => ['name' => 'Sri Lanka', 'currency' => 'LKR', 'locale' => 'en', 'languages' => ['si', 'ta', 'en'], 'dial' => '+94', 'timezone' => 'Asia/Colombo', 'region' => 'asia'],
        'NP' => ['name' => 'Nepal', 'currency' => 'NPR', 'locale' => 'en', 'languages' => ['ne', 'en'], 'dial' => '+977', 'timezone' => 'Asia/Kathmandu', 'region' => 'asia'],
        'BT' => ['name' => 'Bhutan', 'currency' => 'BTN', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+975', 'timezone' => 'Asia/Thimphu', 'region' => 'asia'],
        'MV' => ['name' => 'Maldives', 'currency' => 'MVR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+960', 'timezone' => 'Indian/Maldives', 'region' => 'asia'],

        // ------------------------------------------------------------------
        // Asia — Central
        // ------------------------------------------------------------------
        'KZ' => ['name' => 'Kazakhstan', 'currency' => 'KZT', 'locale' => 'en', 'languages' => ['ru', 'en'], 'dial' => '+7', 'timezone' => 'Asia/Almaty', 'region' => 'asia'],
        'UZ' => ['name' => 'Uzbekistan', 'currency' => 'UZS', 'locale' => 'en', 'languages' => ['ru', 'en'], 'dial' => '+998', 'timezone' => 'Asia/Tashkent', 'region' => 'asia'],
        'KG' => ['name' => 'Kyrgyzstan', 'currency' => 'KGS', 'locale' => 'en', 'languages' => ['ru', 'en'], 'dial' => '+996', 'timezone' => 'Asia/Bishkek', 'region' => 'asia'],
        'TJ' => ['name' => 'Tajikistan', 'currency' => 'TJS', 'locale' => 'en', 'languages' => ['ru', 'en'], 'dial' => '+992', 'timezone' => 'Asia/Dushanbe', 'region' => 'asia'],
        'TM' => ['name' => 'Turkmenistan', 'currency' => 'TMT', 'locale' => 'en', 'languages' => ['ru', 'en'], 'dial' => '+993', 'timezone' => 'Asia/Ashgabat', 'region' => 'asia'],

        // ------------------------------------------------------------------
        // Asia — West / Middle East
        // ------------------------------------------------------------------
        'AE' => ['name' => 'United Arab Emirates', 'currency' => 'AED', 'locale' => 'en', 'languages' => ['en', 'ar'], 'dial' => '+971', 'timezone' => 'Asia/Dubai', 'region' => 'asia'],
        'SA' => ['name' => 'Saudi Arabia', 'currency' => 'SAR', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+966', 'timezone' => 'Asia/Riyadh', 'region' => 'asia'],
        'QA' => ['name' => 'Qatar', 'currency' => 'QAR', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+974', 'timezone' => 'Asia/Qatar', 'region' => 'asia'],
        'KW' => ['name' => 'Kuwait', 'currency' => 'KWD', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+965', 'timezone' => 'Asia/Kuwait', 'region' => 'asia'],
        'BH' => ['name' => 'Bahrain', 'currency' => 'BHD', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+973', 'timezone' => 'Asia/Bahrain', 'region' => 'asia'],
        'OM' => ['name' => 'Oman', 'currency' => 'OMR', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+968', 'timezone' => 'Asia/Muscat', 'region' => 'asia'],
        'JO' => ['name' => 'Jordan', 'currency' => 'JOD', 'locale' => 'en', 'languages' => ['ar', 'en'], 'dial' => '+962', 'timezone' => 'Asia/Amman', 'region' => 'asia'],
        'LB' => ['name' => 'Lebanon', 'currency' => 'LBP', 'locale' => 'en', 'languages' => ['ar', 'fr', 'en'], 'dial' => '+961', 'timezone' => 'Asia/Beirut', 'region' => 'asia'],
        'IL' => ['name' => 'Israel', 'currency' => 'ILS', 'locale' => 'en', 'languages' => ['he', 'en'], 'dial' => '+972', 'timezone' => 'Asia/Jerusalem', 'region' => 'asia'],
        'TR' => ['name' => 'Türkiye', 'currency' => 'TRY', 'locale' => 'en', 'languages' => ['tr', 'en'], 'dial' => '+90', 'timezone' => 'Europe/Istanbul', 'region' => 'asia'],

        // ------------------------------------------------------------------
        // British Isles & North America
        // ------------------------------------------------------------------
        'GB' => ['name' => 'United Kingdom', 'currency' => 'GBP', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+44', 'timezone' => 'Europe/London', 'region' => 'europe'],
        'IM' => ['name' => 'Isle of Man', 'currency' => 'GBP', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+44', 'timezone' => 'Europe/Isle_of_Man', 'region' => 'europe'],
        'JE' => ['name' => 'Jersey', 'currency' => 'GBP', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+44', 'timezone' => 'Europe/Jersey', 'region' => 'europe'],
        'GG' => ['name' => 'Guernsey', 'currency' => 'GBP', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+44', 'timezone' => 'Europe/Guernsey', 'region' => 'europe'],
        'GI' => ['name' => 'Gibraltar', 'currency' => 'GBP', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+350', 'timezone' => 'Europe/Gibraltar', 'region' => 'europe'],
        'IE' => ['name' => 'Ireland', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+353', 'timezone' => 'Europe/Dublin', 'region' => 'europe'],
        'US' => ['name' => 'United States', 'currency' => 'USD', 'locale' => 'en', 'languages' => ['en', 'es'], 'dial' => '+1', 'timezone' => 'America/New_York', 'region' => 'americas'],
        'PR' => ['name' => 'Puerto Rico', 'currency' => 'USD', 'locale' => 'es', 'languages' => ['es', 'en'], 'dial' => '+1', 'timezone' => 'America/Puerto_Rico', 'region' => 'americas'],
        'CA' => ['name' => 'Canada', 'currency' => 'CAD', 'locale' => 'en', 'languages' => ['en', 'fr'], 'dial' => '+1', 'timezone' => 'America/Toronto', 'region' => 'americas'],
        'MX' => ['name' => 'Mexico', 'currency' => 'MXN', 'locale' => 'es', 'languages' => ['es'], 'dial' => '+52', 'timezone' => 'America/Mexico_City', 'region' => 'americas'],
        'BR' => ['name' => 'Brazil', 'currency' => 'BRL', 'locale' => 'pt_BR', 'languages' => ['pt_BR'], 'dial' => '+55', 'timezone' => 'America/Sao_Paulo', 'region' => 'americas'],
        'EC' => ['name' => 'Ecuador', 'currency' => 'USD', 'locale' => 'es', 'languages' => ['es'], 'dial' => '+593', 'timezone' => 'America/Guayaquil', 'region' => 'americas'],
        'SV' => ['name' => 'El Salvador', 'currency' => 'USD', 'locale' => 'es', 'languages' => ['es'], 'dial' => '+503', 'timezone' => 'America/El_Salvador', 'region' => 'americas'],
        'PA' => ['name' => 'Panama', 'currency' => 'USD', 'locale' => 'es', 'languages' => ['es'], 'dial' => '+507', 'timezone' => 'America/Panama', 'region' => 'americas'],

        // ------------------------------------------------------------------
        // Europe
        // ------------------------------------------------------------------
        'AT' => ['name' => 'Austria', 'currency' => 'EUR', 'locale' => 'de', 'languages' => ['de'], 'dial' => '+43', 'timezone' => 'Europe/Vienna', 'region' => 'europe'],
        'BE' => ['name' => 'Belgium', 'currency' => 'EUR', 'locale' => 'nl', 'languages' => ['nl', 'fr', 'de'], 'dial' => '+32', 'timezone' => 'Europe/Brussels', 'region' => 'europe'],
        'BG' => ['name' => 'Bulgaria', 'currency' => 'BGN', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+359', 'timezone' => 'Europe/Sofia', 'region' => 'europe'],
        'CH' => ['name' => 'Switzerland', 'currency' => 'CHF', 'locale' => 'de', 'languages' => ['de', 'fr', 'it'], 'dial' => '+41', 'timezone' => 'Europe/Zurich', 'region' => 'europe'],
        'CY' => ['name' => 'Cyprus', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+357', 'timezone' => 'Asia/Nicosia', 'region' => 'europe'],
        'CZ' => ['name' => 'Czechia', 'currency' => 'CZK', 'locale' => 'en', 'languages' => ['cs', 'en'], 'dial' => '+420', 'timezone' => 'Europe/Prague', 'region' => 'europe'],
        'DE' => ['name' => 'Germany', 'currency' => 'EUR', 'locale' => 'de', 'languages' => ['de'], 'dial' => '+49', 'timezone' => 'Europe/Berlin', 'region' => 'europe'],
        'DK' => ['name' => 'Denmark', 'currency' => 'DKK', 'locale' => 'en', 'languages' => ['da', 'en'], 'dial' => '+45', 'timezone' => 'Europe/Copenhagen', 'region' => 'europe'],
        'EE' => ['name' => 'Estonia', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+372', 'timezone' => 'Europe/Tallinn', 'region' => 'europe'],
        'ES' => ['name' => 'Spain', 'currency' => 'EUR', 'locale' => 'es', 'languages' => ['es'], 'dial' => '+34', 'timezone' => 'Europe/Madrid', 'region' => 'europe'],
        'FI' => ['name' => 'Finland', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['fi', 'sv', 'en'], 'dial' => '+358', 'timezone' => 'Europe/Helsinki', 'region' => 'europe'],
        'FR' => ['name' => 'France', 'currency' => 'EUR', 'locale' => 'fr', 'languages' => ['fr'], 'dial' => '+33', 'timezone' => 'Europe/Paris', 'region' => 'europe'],
        'GR' => ['name' => 'Greece', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['el', 'en'], 'dial' => '+30', 'timezone' => 'Europe/Athens', 'region' => 'europe'],
        'HR' => ['name' => 'Croatia', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+385', 'timezone' => 'Europe/Zagreb', 'region' => 'europe'],
        'HU' => ['name' => 'Hungary', 'currency' => 'HUF', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+36', 'timezone' => 'Europe/Budapest', 'region' => 'europe'],
        'IT' => ['name' => 'Italy', 'currency' => 'EUR', 'locale' => 'it', 'languages' => ['it'], 'dial' => '+39', 'timezone' => 'Europe/Rome', 'region' => 'europe'],
        'LT' => ['name' => 'Lithuania', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+370', 'timezone' => 'Europe/Vilnius', 'region' => 'europe'],
        'LU' => ['name' => 'Luxembourg', 'currency' => 'EUR', 'locale' => 'fr', 'languages' => ['fr', 'de'], 'dial' => '+352', 'timezone' => 'Europe/Luxembourg', 'region' => 'europe'],
        'LV' => ['name' => 'Latvia', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+371', 'timezone' => 'Europe/Riga', 'region' => 'europe'],
        'MT' => ['name' => 'Malta', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+356', 'timezone' => 'Europe/Malta', 'region' => 'europe'],
        'NL' => ['name' => 'Netherlands', 'currency' => 'EUR', 'locale' => 'nl', 'languages' => ['nl'], 'dial' => '+31', 'timezone' => 'Europe/Amsterdam', 'region' => 'europe'],
        'NO' => ['name' => 'Norway', 'currency' => 'NOK', 'locale' => 'en', 'languages' => ['no', 'en'], 'dial' => '+47', 'timezone' => 'Europe/Oslo', 'region' => 'europe'],
        'PL' => ['name' => 'Poland', 'currency' => 'PLN', 'locale' => 'en', 'languages' => ['pl', 'en'], 'dial' => '+48', 'timezone' => 'Europe/Warsaw', 'region' => 'europe'],
        'PT' => ['name' => 'Portugal', 'currency' => 'EUR', 'locale' => 'pt_BR', 'languages' => ['pt_BR'], 'dial' => '+351', 'timezone' => 'Europe/Lisbon', 'region' => 'europe'],
        'RO' => ['name' => 'Romania', 'currency' => 'RON', 'locale' => 'en', 'languages' => ['ro', 'en'], 'dial' => '+40', 'timezone' => 'Europe/Bucharest', 'region' => 'europe'],
        'SE' => ['name' => 'Sweden', 'currency' => 'SEK', 'locale' => 'en', 'languages' => ['sv', 'en'], 'dial' => '+46', 'timezone' => 'Europe/Stockholm', 'region' => 'europe'],
        'SI' => ['name' => 'Slovenia', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+386', 'timezone' => 'Europe/Ljubljana', 'region' => 'europe'],
        'SK' => ['name' => 'Slovakia', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+421', 'timezone' => 'Europe/Bratislava', 'region' => 'europe'],
        'AD' => ['name' => 'Andorra', 'currency' => 'EUR', 'locale' => 'es', 'languages' => ['es', 'fr'], 'dial' => '+376', 'timezone' => 'Europe/Andorra', 'region' => 'europe'],
        'MC' => ['name' => 'Monaco', 'currency' => 'EUR', 'locale' => 'fr', 'languages' => ['fr'], 'dial' => '+377', 'timezone' => 'Europe/Monaco', 'region' => 'europe'],
        'ME' => ['name' => 'Montenegro', 'currency' => 'EUR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+382', 'timezone' => 'Europe/Podgorica', 'region' => 'europe'],

        // ------------------------------------------------------------------
        // Oceania & Africa
        // ------------------------------------------------------------------
        'AU' => ['name' => 'Australia', 'currency' => 'AUD', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+61', 'timezone' => 'Australia/Sydney', 'region' => 'oceania'],
        'NZ' => ['name' => 'New Zealand', 'currency' => 'NZD', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+64', 'timezone' => 'Pacific/Auckland', 'region' => 'oceania'],
        'ZA' => ['name' => 'South Africa', 'currency' => 'ZAR', 'locale' => 'en', 'languages' => ['en'], 'dial' => '+27', 'timezone' => 'Africa/Johannesburg', 'region' => 'africa'],
    ];

    /**
     * Local currencies with the symbol shown in amount previews. Everything
     * a gym in one of the countries above might price its memberships in.
     *
     * @var array<string, array{symbol: string, name: string}>
     */
    private const CURRENCIES = [
        'GBP' => ['symbol' => '£', 'name' => 'British Pound'],
        'EUR' => ['symbol' => '€', 'name' => 'Euro'],
        'USD' => ['symbol' => '$', 'name' => 'US Dollar'],
        'AUD' => ['symbol' => 'A$', 'name' => 'Australian Dollar'],
        'CAD' => ['symbol' => 'C$', 'name' => 'Canadian Dollar'],
        'NZD' => ['symbol' => 'NZ$', 'name' => 'New Zealand Dollar'],
        'CHF' => ['symbol' => 'CHF', 'name' => 'Swiss Franc'],
        'SEK' => ['symbol' => 'kr', 'name' => 'Swedish Krona'],
        'NOK' => ['symbol' => 'kr', 'name' => 'Norwegian Krone'],
        'DKK' => ['symbol' => 'kr', 'name' => 'Danish Krone'],
        'PLN' => ['symbol' => 'zł', 'name' => 'Polish Złoty'],
        'CZK' => ['symbol' => 'Kč', 'name' => 'Czech Koruna'],
        'HUF' => ['symbol' => 'Ft', 'name' => 'Hungarian Forint'],
        'RON' => ['symbol' => 'lei', 'name' => 'Romanian Leu'],
        'BGN' => ['symbol' => 'лв', 'name' => 'Bulgarian Lev'],
        'ZAR' => ['symbol' => 'R', 'name' => 'South African Rand'],
        'BRL' => ['symbol' => 'R$', 'name' => 'Brazilian Real'],
        'MXN' => ['symbol' => 'MX$', 'name' => 'Mexican Peso'],
        // Asia
        'JPY' => ['symbol' => '¥', 'name' => 'Japanese Yen'],
        'KRW' => ['symbol' => '₩', 'name' => 'South Korean Won'],
        'CNY' => ['symbol' => '¥', 'name' => 'Chinese Yuan'],
        'TWD' => ['symbol' => 'NT$', 'name' => 'New Taiwan Dollar'],
        'HKD' => ['symbol' => 'HK$', 'name' => 'Hong Kong Dollar'],
        'MOP' => ['symbol' => 'MOP$', 'name' => 'Macanese Pataca'],
        'MNT' => ['symbol' => '₮', 'name' => 'Mongolian Tögrög'],
        'SGD' => ['symbol' => 'S$', 'name' => 'Singapore Dollar'],
        'MYR' => ['symbol' => 'RM', 'name' => 'Malaysian Ringgit'],
        'IDR' => ['symbol' => 'Rp', 'name' => 'Indonesian Rupiah'],
        'THB' => ['symbol' => '฿', 'name' => 'Thai Baht'],
        'VND' => ['symbol' => '₫', 'name' => 'Vietnamese Đồng'],
        'PHP' => ['symbol' => '₱', 'name' => 'Philippine Peso'],
        'KHR' => ['symbol' => '៛', 'name' => 'Cambodian Riel'],
        'LAK' => ['symbol' => '₭', 'name' => 'Lao Kip'],
        'MMK' => ['symbol' => 'K', 'name' => 'Myanmar Kyat'],
        'BND' => ['symbol' => 'B$', 'name' => 'Brunei Dollar'],
        'INR' => ['symbol' => '₹', 'name' => 'Indian Rupee'],
        'PKR' => ['symbol' => '₨', 'name' => 'Pakistani Rupee'],
        'BDT' => ['symbol' => '৳', 'name' => 'Bangladeshi Taka'],
        'LKR' => ['symbol' => 'Rs', 'name' => 'Sri Lankan Rupee'],
        'NPR' => ['symbol' => 'Rs', 'name' => 'Nepalese Rupee'],
        'BTN' => ['symbol' => 'Nu.', 'name' => 'Bhutanese Ngultrum'],
        'MVR' => ['symbol' => 'Rf', 'name' => 'Maldivian Rufiyaa'],
        'KZT' => ['symbol' => '₸', 'name' => 'Kazakhstani Tenge'],
        'UZS' => ['symbol' => 'soʻm', 'name' => 'Uzbekistani Soʻm'],
        'KGS' => ['symbol' => 'с', 'name' => 'Kyrgyzstani Som'],
        'TJS' => ['symbol' => 'SM', 'name' => 'Tajikistani Somoni'],
        'TMT' => ['symbol' => 'm', 'name' => 'Turkmenistani Manat'],
        'AED' => ['symbol' => 'د.إ', 'name' => 'UAE Dirham'],
        'SAR' => ['symbol' => '﷼', 'name' => 'Saudi Riyal'],
        'QAR' => ['symbol' => 'ر.ق', 'name' => 'Qatari Riyal'],
        'KWD' => ['symbol' => 'د.ك', 'name' => 'Kuwaiti Dinar'],
        'BHD' => ['symbol' => '.د.ب', 'name' => 'Bahraini Dinar'],
        'OMR' => ['symbol' => 'ر.ع.', 'name' => 'Omani Rial'],
        'JOD' => ['symbol' => 'د.ا', 'name' => 'Jordanian Dinar'],
        'LBP' => ['symbol' => 'ل.ل', 'name' => 'Lebanese Pound'],
        'ILS' => ['symbol' => '₪', 'name' => 'Israeli New Shekel'],
        'TRY' => ['symbol' => '₺', 'name' => 'Turkish Lira'],
    ];

    /**
     * Currencies Stripe takes in whole units rather than hundredths, so an
     * amount goes to Stripe as it is instead of times a hundred.
     *
     * This is Stripe's own list, the same one the till and the card readers
     * use. HUF, IDR and ISK are not on it: they have no coins in use, but
     * Stripe still wants them in hundredths, and listing them here made the
     * platform fee a hundredth of what it should be.
     *
     * @var array<int, string>
     */
    private const ZERO_DECIMAL_CURRENCIES = [
        'BIF', 'CLP', 'DJF', 'GNF', 'JPY', 'KMF', 'KRW', 'MGA',
        'PYG', 'RWF', 'UGX', 'VND', 'VUV', 'XAF', 'XOF', 'XPF',
    ];

    /**
     * @return array<string, array{name: string, currency: string, locale: string, languages: array<int, string>, dial: string, timezone: string, region: string}>
     */
    public static function all(): array
    {
        return self::COUNTRIES;
    }

    /**
     * @return array<string, array{name: string, currency: string, locale: string, languages: array<int, string>, dial: string, timezone: string, region: string}>
     */
    public static function inRegion(string $region): array
    {
        $region = strtolower(trim($region));

        return array_filter(self::COUNTRIES, static fn (array $country): bool => $country['region'] === $region);
    }

    /**
     * @return array<string, array{name: string, currency: string, locale: string, languages: array<int, string>, dial: string, timezone: string, region: string}>
     */
    public static function asian(): array
    {
        return self::inRegion('asia');
    }

    public static function has(?string $countryCode): bool
    {
        return isset(self::COUNTRIES[self::normalizeCode($countryCode)]);
    }

    /**
     * @return array{name: string, currency: string, locale: string, languages: array<int, string>, dial: string, timezone: string, region: string}|null
     */
    public static function get(?string $countryCode): ?array
    {
        return self::COUNTRIES[self::normalizeCode($countryCode)] ?? null;
    }

    /**
     * The local currency a gym in this country prices memberships in.
     */
    public static function currencyFor(?string $countryCode, string $fallback = 'GBP'): string
    {
        return self::get($countryCode)['currency'] ?? $fallback;
    }

    /**
     * The UI locale to suggest for a gym in this country.
     */
    public static function localeFor(?string $countryCode, string $fallback = 'en'): string
    {
        return self::get($countryCode)['locale'] ?? $fallback;
    }

    /**
     * Languages spoken in the country, most common first (locale codes).
     *
     * @return array<int, string>
     */
    public static function languagesFor(?string $countryCode): array
    {
        return self::get($countryCode)['languages'] ?? [];
    }

    public static function timezoneFor(?string $countryCode, string $fallback = 'Europe/London'): string
    {
        return self::get($countryCode)['timezone'] ?? $fallback;
    }

    public static function dialCodeFor(?string $countryCode): string
    {
        return self::get($countryCode)['dial'] ?? '';
    }

    /**
     * Country code => local currency, for pickers that auto-suggest.
     *
     * @return array<string, string>
     */
    public static function currencyByCountry(): array
    {
        return array_map(static fn (array $country): string => $country['currency'], self::COUNTRIES);
    }

    /**
     * Country code => suggested locale.
     *
     * @return array<string, string>
     */
    public static function localeByCountry(): array
    {
        return array_map(static fn (array $country): string => $country['locale'], self::COUNTRIES);
    }

    /**
     * @return array<string, array{symbol: string, name: string}>
     */
    public static function currencies(): array
    {
        return self::CURRENCIES;
    }

    /**
     * @return array<int, string>
     */
    public static function currencyCodes(): array
    {
        return array_keys(self::CURRENCIES);
    }

    /**
     * @return array<string, string>
     */
    public static function currencySymbols(): array
    {
        return array_map(static fn (array $currency): string => $currency['symbol'], self::CURRENCIES);
    }

    public static function currencySymbol(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        return self::CURRENCIES[$code]['symbol'] ?? ($code !== '' ? $code.' ' : '');
    }

    public static function currencyName(?string $code): string
    {
        $code = strtoupper(trim((string) $code));

        return self::CURRENCIES[$code]['name'] ?? $code;
    }

    public static function isZeroDecimalCurrency(?string $code): bool
    {
        return in_array(strtoupper(trim((string) $code)), self::ZERO_DECIMAL_CURRENCIES, true);
    }

    public static function normalizeCode(?string $countryCode): string
    {
        $code = strtoupper(trim((string) $countryCode));

        return $code === 'UK' ? 'GB' : $code;
    }
}
