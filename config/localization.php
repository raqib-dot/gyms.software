<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Supported Locales
    |--------------------------------------------------------------------------
    |
    | Canonical locales supported by the application. These are used by the
    | locale resolver, locale switch endpoint, and settings/profile selectors.
    |
    */
    'supported_locales' => [
        'en',
        'es',
        'pt_BR',
        'fr',
        'de',
        'it',
        'nl',
        'ar',
        // Asian languages
        'ja',
        'ko',
        'zh_CN',
        'zh_TW',
        'hi',
        'th',
        'vi',
        'id',
        'ms',
    ],

    /*
    |--------------------------------------------------------------------------
    | Locale Labels
    |--------------------------------------------------------------------------
    */
    'locale_labels' => [
        'en' => 'English',
        'es' => 'Español',
        'pt_BR' => 'Português (Brasil)',
        'fr' => 'Français',
        'de' => 'Deutsch',
        'it' => 'Italiano',
        'nl' => 'Nederlands',
        'ar' => 'العربية',
        'ja' => '日本語',
        'ko' => '한국어',
        'zh_CN' => '中文（简体）',
        'zh_TW' => '中文（繁體）',
        'hi' => 'हिन्दी',
        'th' => 'ไทย',
        'vi' => 'Tiếng Việt',
        'id' => 'Bahasa Indonesia',
        'ms' => 'Bahasa Melayu',
    ],

    /*
    |--------------------------------------------------------------------------
    | Locale Flags
    |--------------------------------------------------------------------------
    */
    'locale_flags' => [
        'en' => '🇺🇸',
        'es' => '🇪🇸',
        'pt_BR' => '🇧🇷',
        'fr' => '🇫🇷',
        'de' => '🇩🇪',
        'it' => '🇮🇹',
        'nl' => '🇳🇱',
        'ar' => '🇸🇦',
        'ja' => '🇯🇵',
        'ko' => '🇰🇷',
        'zh_CN' => '🇨🇳',
        'zh_TW' => '🇹🇼',
        'hi' => '🇮🇳',
        'th' => '🇹🇭',
        'vi' => '🇻🇳',
        'id' => '🇮🇩',
        'ms' => '🇲🇾',
    ],

    /*
    |--------------------------------------------------------------------------
    | Fallback Locale
    |--------------------------------------------------------------------------
    */
    'fallback_locale' => 'en',

    /*
    |--------------------------------------------------------------------------
    | Persistence
    |--------------------------------------------------------------------------
    */
    'session_key' => 'app_locale',
    'cookie_key' => 'app_locale',
    'persist_user_preference' => true,
    'explicit_query_key' => 'locale',

    /*
    |--------------------------------------------------------------------------
    | Country -> Locale Mapping
    |--------------------------------------------------------------------------
    |
    | Used when IP country is available (for example, Cloudflare CF-IPCountry).
    |
    */
    'country_locale_map' => [
        // English-default territories
        'US' => 'en',
        'GB' => 'en',
        'UK' => 'en',
        'AU' => 'en',
        'NZ' => 'en',
        'IE' => 'en',

        // Spanish reach
        'ES' => 'es',
        'MX' => 'es',
        'AR' => 'es',
        'CO' => 'es',
        'CL' => 'es',
        'PE' => 'es',
        'UY' => 'es',
        'PY' => 'es',
        'BO' => 'es',
        'EC' => 'es',
        'VE' => 'es',
        'GT' => 'es',
        'SV' => 'es',
        'HN' => 'es',
        'NI' => 'es',
        'CR' => 'es',
        'PA' => 'es',
        'DO' => 'es',
        'PR' => 'es',
        'CU' => 'es',
        'GQ' => 'es',
        // Andorra — Catalan is not one of the seventeen; Spanish is the nearest
        'AD' => 'es',

        // Portuguese — one catalogue (pt_BR) serves every Portuguese-speaking
        // country, so Portugal and lusophone Africa read it too.
        'BR' => 'pt_BR',
        'PT' => 'pt_BR',
        'AO' => 'pt_BR',
        'MZ' => 'pt_BR',
        'CV' => 'pt_BR',
        'GW' => 'pt_BR',
        'ST' => 'pt_BR',

        // French
        'FR' => 'fr',
        'MC' => 'fr',
        'LU' => 'fr',
        'HT' => 'fr',
        // Overseas France
        'GP' => 'fr',
        'MQ' => 'fr',
        'GF' => 'fr',
        'RE' => 'fr',
        'YT' => 'fr',
        'NC' => 'fr',
        'PF' => 'fr',
        // Francophone Africa
        'SN' => 'fr',
        'CI' => 'fr',
        'CM' => 'fr',
        'CD' => 'fr',
        'CG' => 'fr',
        'GA' => 'fr',
        'ML' => 'fr',
        'BF' => 'fr',
        'NE' => 'fr',
        'TG' => 'fr',
        'BJ' => 'fr',
        'GN' => 'fr',
        'MG' => 'fr',
        'BI' => 'fr',

        // Canada — majority English. A country that maps to a locale settles
        // the question on its own, so a French-language browser in Québec still
        // lands on English and reaches French through the switcher. The same
        // goes for French in Belgium and for French and Italian in Switzerland.
        'CA' => 'en',

        // German
        'DE' => 'de',
        'AT' => 'de',
        'CH' => 'de',
        'LI' => 'de',

        // Italian
        'IT' => 'it',
        'SM' => 'it',
        'VA' => 'it',

        // Dutch
        'NL' => 'nl',
        'BE' => 'nl',
        'SR' => 'nl',
        'AW' => 'nl',
        'CW' => 'nl',
        'SX' => 'nl',

        // Asia — East
        'JP' => 'ja',
        'KR' => 'ko',
        'CN' => 'zh_CN',
        'TW' => 'zh_TW',
        'HK' => 'zh_TW',
        'MO' => 'zh_TW',
        'MN' => 'en',

        // Asia — South-East
        'TH' => 'th',
        'VN' => 'vi',
        'ID' => 'id',
        'MY' => 'ms',
        'BN' => 'ms',
        'SG' => 'en',
        'PH' => 'en',
        'KH' => 'en',
        'LA' => 'en',
        'MM' => 'en',
        'TL' => 'id',

        // Asia — South (India defaults to Hindi per owner decision;
        // neighbours stay English — no ur/bn/si/ne locales ship yet)
        'IN' => 'hi',
        'PK' => 'en',
        'BD' => 'en',
        'LK' => 'en',
        'NP' => 'en',
        'BT' => 'en',
        'MV' => 'en',

        // Asia — Central & West (Arabic where a locale ships; IL/TR stay
        // English until he/tr locales exist)
        'KZ' => 'en',
        'UZ' => 'en',
        'KG' => 'en',
        'TJ' => 'en',
        'TM' => 'en',
        'AE' => 'ar',
        'SA' => 'ar',
        'QA' => 'ar',
        'KW' => 'ar',
        'BH' => 'ar',
        'OM' => 'ar',
        'JO' => 'ar',
        'LB' => 'ar',
        'EG' => 'ar',
        'IQ' => 'ar',
        'YE' => 'ar',
        'SY' => 'ar',

        'PS' => 'ar',

        // Africa — Arabic North
        'MA' => 'ar',
        'DZ' => 'ar',
        'TN' => 'ar',
        'LY' => 'ar',
        'SD' => 'ar',
        'MR' => 'ar',
        'IL' => 'en',
        'TR' => 'en',
    ],

    /*
    |--------------------------------------------------------------------------
    | Language -> Locale Mapping
    |--------------------------------------------------------------------------
    |
    | Used when resolving from Accept-Language.
    |
    */
    'language_locale_map' => [
        'en' => 'en',
        'es' => 'es',
        'pt' => 'pt_BR',
        'fr' => 'fr',
        'de' => 'de',
        'it' => 'it',
        'nl' => 'nl',
        'ar' => 'ar',
        'ja' => 'ja',
        'ko' => 'ko',
        'zh' => 'zh_CN',
        'hi' => 'hi',
        'th' => 'th',
        'vi' => 'vi',
        'id' => 'id',
        'ms' => 'ms',
    ],

    'ip_country' => [
        'enabled' => true,
    ],

    'accept_language' => [
        'enabled' => true,
    ],
];
