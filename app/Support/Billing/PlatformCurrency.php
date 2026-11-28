<?php

namespace App\Support\Billing;

/**
 * The currencies the platform bills gyms in for packages and add-ons.
 *
 * The platform publishes an explicit price list in each supported currency
 * (GBP, EUR, USD, CAD, AED, AUD, NZD, SGD, HKD, INR); a visitor's currency is
 * resolved from their country and every other country defaults to USD. This
 * is the platform's own price list — a gym's member-facing currency
 * (gyms.currency) is a separate concept and may be anything Stripe/GoCardless
 * support.
 */
final class PlatformCurrency
{
    public const GBP = 'GBP';

    public const USD = 'USD';

    public const EUR = 'EUR';

    public const CAD = 'CAD';

    public const AED = 'AED';

    public const AUD = 'AUD';

    public const NZD = 'NZD';

    public const SGD = 'SGD';

    public const HKD = 'HKD';

    public const INR = 'INR';

    /**
     * What a package or add-on is priced in when nothing else says otherwise:
     * a new catalogue row, a record with no currency set, or a visitor whose
     * country cannot be detected. USD, because that is the platform's own
     * price list — UK visitors still get GBP and European ones EUR.
     */
    public const DEFAULT = self::USD;

    /**
     * @var array<int, string>
     */
    public const SUPPORTED = [
        self::GBP,
        self::EUR,
        self::USD,
        self::CAD,
        self::AED,
        self::AUD,
        self::NZD,
        self::SGD,
        self::HKD,
        self::INR,
    ];

    /**
     * @var array<string, array{symbol: string, name: string, locale: string}>
     */
    private const META = [
        self::GBP => ['symbol' => '£', 'name' => 'British Pound', 'locale' => 'en-GB'],
        self::USD => ['symbol' => '$', 'name' => 'US Dollar', 'locale' => 'en-US'],
        self::EUR => ['symbol' => '€', 'name' => 'Euro', 'locale' => 'en-IE'],
        self::CAD => ['symbol' => 'CA$', 'name' => 'Canadian Dollar', 'locale' => 'en-CA'],
        self::AED => ['symbol' => 'AED ', 'name' => 'UAE Dirham', 'locale' => 'en-AE'],
        self::AUD => ['symbol' => 'A$', 'name' => 'Australian Dollar', 'locale' => 'en-AU'],
        self::NZD => ['symbol' => 'NZ$', 'name' => 'New Zealand Dollar', 'locale' => 'en-NZ'],
        self::SGD => ['symbol' => 'S$', 'name' => 'Singapore Dollar', 'locale' => 'en-SG'],
        self::HKD => ['symbol' => 'HK$', 'name' => 'Hong Kong Dollar', 'locale' => 'en-HK'],
        self::INR => ['symbol' => '₹', 'name' => 'Indian Rupee', 'locale' => 'en-IN'],
    ];

    /**
     * The United Kingdom plus the Crown Dependencies and Gibraltar, which use
     * sterling.
     *
     * @var array<int, string>
     */
    private const GBP_COUNTRIES = ['GB', 'UK', 'IM', 'JE', 'GG', 'GI'];

    /**
     * The United States and its territories.
     *
     * @var array<int, string>
     */
    private const USD_COUNTRIES = ['US', 'PR', 'GU', 'VI', 'AS', 'MP', 'UM'];

    /**
     * Europe (EU, EEA, EFTA, the Balkans and the microstates). Non-eurozone
     * countries are still billed in EUR — the platform does not carry a price
     * list in every European currency.
     *
     * @var array<int, string>
     */
    private const EUR_COUNTRIES = [
        'AD', 'AL', 'AT', 'AX', 'BA', 'BE', 'BG', 'CH', 'CY', 'CZ', 'DE', 'DK', 'EE', 'ES', 'FI', 'FO',
        'FR', 'GR', 'HR', 'HU', 'IE', 'IS', 'IT', 'LI', 'LT', 'LU', 'LV', 'MC', 'MD', 'ME', 'MK', 'MT',
        'NL', 'NO', 'PL', 'PT', 'RO', 'RS', 'SE', 'SI', 'SJ', 'SK', 'SM', 'UA', 'VA', 'XK',
    ];

    /** Canada. */
    private const CAD_COUNTRIES = ['CA'];

    /** The United Arab Emirates. */
    private const AED_COUNTRIES = ['AE'];

    /** Australia and the territories that use the Australian dollar. */
    private const AUD_COUNTRIES = ['AU', 'CX', 'CC', 'HM', 'NF', 'KI', 'NR', 'TV'];

    /** New Zealand and the territories that use the New Zealand dollar. */
    private const NZD_COUNTRIES = ['NZ', 'CK', 'NU', 'PN', 'TK'];

    /** Singapore. */
    private const SGD_COUNTRIES = ['SG'];

    /** Hong Kong. */
    private const HKD_COUNTRIES = ['HK'];

    /** India. */
    private const INR_COUNTRIES = ['IN'];

    /**
     * @return array<int, string>
     */
    public static function supported(): array
    {
        return self::SUPPORTED;
    }

    public static function isSupported(?string $code): bool
    {
        return in_array(strtoupper(trim((string) $code)), self::SUPPORTED, true);
    }

    /**
     * Upper-cased, trimmed currency code when supported; the fallback otherwise.
     */
    public static function normalize(?string $code, ?string $fallback = self::DEFAULT): ?string
    {
        $normalized = strtoupper(trim((string) $code));

        return in_array($normalized, self::SUPPORTED, true) ? $normalized : $fallback;
    }

    public static function symbol(?string $code): string
    {
        $normalized = strtoupper(trim((string) $code));

        return self::META[$normalized]['symbol'] ?? ($normalized !== '' ? $normalized.' ' : '');
    }

    public static function name(?string $code): string
    {
        $normalized = strtoupper(trim((string) $code));

        return self::META[$normalized]['name'] ?? $normalized;
    }

    /**
     * BCP-47 locale used for number formatting in the browser (Intl.NumberFormat).
     */
    public static function locale(?string $code): string
    {
        $normalized = strtoupper(trim((string) $code));

        return self::META[$normalized]['locale'] ?? 'en-GB';
    }

    /**
     * "£149.00", "$149", "€1,099.00". Whole amounts drop the decimals when
     * $trimZeroDecimals is set, matching how the pricing pages read.
     */
    public static function format(float|int|string $amount, ?string $code, bool $trimZeroDecimals = false): string
    {
        $value = (float) $amount;
        $decimals = $trimZeroDecimals && fmod($value, 1.0) === 0.0 ? 0 : 2;
        $formatted = number_format($value, $decimals);
        $normalized = strtoupper(trim((string) $code));

        if (isset(self::META[$normalized])) {
            return self::META[$normalized]['symbol'].$formatted;
        }

        return trim($normalized.' '.$formatted);
    }

    /**
     * Same as format() but from a minor-unit integer (pence / cents).
     */
    public static function formatMinor(int $minor, ?string $code, bool $trimZeroDecimals = false): string
    {
        return self::format($minor / 100, $code, $trimZeroDecimals);
    }

    /**
     * Which platform currency a gym in the given country is billed in.
     */
    public static function forCountry(?string $countryCode): string
    {
        $country = strtoupper(trim((string) $countryCode));
        if ($country === '') {
            return self::DEFAULT;
        }

        if (in_array($country, self::GBP_COUNTRIES, true)) {
            return self::GBP;
        }

        if (in_array($country, self::USD_COUNTRIES, true)) {
            return self::USD;
        }

        if (in_array($country, self::EUR_COUNTRIES, true)) {
            return self::EUR;
        }

        foreach ([
            self::CAD => self::CAD_COUNTRIES,
            self::AED => self::AED_COUNTRIES,
            self::AUD => self::AUD_COUNTRIES,
            self::NZD => self::NZD_COUNTRIES,
            self::SGD => self::SGD_COUNTRIES,
            self::HKD => self::HKD_COUNTRIES,
            self::INR => self::INR_COUNTRIES,
        ] as $currency => $countries) {
            if (in_array($country, $countries, true)) {
                return $currency;
            }
        }

        return self::USD;
    }

    /**
     * Human-readable region label for a currency, used in switchers.
     */
    public static function regionLabel(?string $code): string
    {
        return match (strtoupper(trim((string) $code))) {
            self::GBP => 'United Kingdom',
            self::USD => 'United States & rest of world',
            self::EUR => 'Europe',
            self::CAD => 'Canada',
            self::AED => 'United Arab Emirates',
            self::AUD => 'Australia',
            self::NZD => 'New Zealand',
            self::SGD => 'Singapore',
            self::HKD => 'Hong Kong',
            self::INR => 'India',
            default => strtoupper(trim((string) $code)),
        };
    }

    /**
     * @return array<string, array{code: string, symbol: string, name: string, locale: string, region: string}>
     */
    /**
     * The currencies a price can be entered or chosen in — every supported
     * currency, because the catalogue publishes an explicit price list in each
     * one rather than relying on Stripe adaptive pricing.
     */
    public static function options(): array
    {
        $options = [];
        foreach (self::SUPPORTED as $code) {
            $options[$code] = [
                'code' => $code,
                'symbol' => self::META[$code]['symbol'],
                'name' => self::META[$code]['name'],
                'locale' => self::META[$code]['locale'],
                'region' => self::regionLabel($code),
            ];
        }

        return $options;
    }
}
