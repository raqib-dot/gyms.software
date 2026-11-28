<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use App\Support\Settings\GymGeneralOptions;

/**
 * Everything the Localization Settings page (/settings/localization) renders,
 * and the shape the stored values take.
 *
 * The default language, timezone and currency live in their own gym columns
 * and are shared with the General page. Date, time and week-start preferences
 * live under `gyms.settings.general.preferences`, also shared with the General
 * page so the two never disagree. The parts only this page edits — the member
 * language list and the number separators — sit under `gyms.settings.localization`.
 */
class GymLocalizationSettingsPayload
{
    /** Stored separator keys => the character they stand for. Keys are words
     *  because request middleware trims literal spaces out of input. */
    public const DECIMAL_SEPARATORS = ['dot' => '.', 'comma' => ','];

    public const THOUSANDS_SEPARATORS = ['comma' => ',', 'dot' => '.', 'space' => ' ', 'none' => ''];

    /**
     * The stored shape of `gyms.settings.localization`.
     *
     * An empty languages list means the gym has never edited it; every
     * platform language is offered in that case.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        return [
            'languages' => [],
            'numbers' => [
                'decimal_separator' => 'dot',
                'thousands_separator' => 'comma',
            ],
        ];
    }

    /**
     * The gym's stored localization settings, with every key filled in and
     * unknown values dropped.
     *
     * @return array{languages: array<string, bool>, numbers: array{decimal_separator: string, thousands_separator: string}}
     */
    public static function localization(Gym $gym): array
    {
        $defaults = self::defaults();
        $stored = data_get($gym->settings, 'localization');
        $stored = is_array($stored) ? $stored : [];

        $languages = [];
        $supported = self::supportedLocales();
        $storedLanguages = data_get($stored, 'languages');

        if (is_array($storedLanguages)) {
            foreach ($storedLanguages as $code => $enabled) {
                if (is_string($code) && in_array($code, $supported, true)) {
                    $languages[$code] = (bool) $enabled;
                }
            }
        }

        $decimal = (string) data_get($stored, 'numbers.decimal_separator', $defaults['numbers']['decimal_separator']);
        $thousands = (string) data_get($stored, 'numbers.thousands_separator', $defaults['numbers']['thousands_separator']);

        return [
            'languages' => $languages,
            'numbers' => [
                'decimal_separator' => array_key_exists($decimal, self::DECIMAL_SEPARATORS)
                    ? $decimal
                    : $defaults['numbers']['decimal_separator'],
                'thousands_separator' => array_key_exists($thousands, self::THOUSANDS_SEPARATORS)
                    ? $thousands
                    : $defaults['numbers']['thousands_separator'],
            ],
        ];
    }

    /**
     * The gym's default language, folded onto a locale this platform actually
     * ships. Older gyms hold codes like `en_GB` in `gyms.locale`; those map to
     * their base language rather than rendering a picker with no match.
     */
    public static function defaultLocale(Gym $gym): string
    {
        $supported = self::supportedLocales();
        $stored = trim((string) $gym->locale);

        if (in_array($stored, $supported, true)) {
            return $stored;
        }

        $base = strtolower(substr($stored, 0, 2));

        foreach ($supported as $locale) {
            if (strtolower(substr($locale, 0, 2)) === $base) {
                return $locale;
            }
        }

        $fallback = (string) config('localization.fallback_locale', 'en');

        return in_array($fallback, $supported, true) ? $fallback : ($supported[0] ?? 'en');
    }

    /**
     * @return array<int, string>
     */
    public static function supportedLocales(): array
    {
        $supported = config('localization.supported_locales', ['en']);

        if (! is_array($supported)) {
            return ['en'];
        }

        return array_values(array_filter(
            $supported,
            static fn (mixed $locale): bool => is_string($locale) && trim($locale) !== ''
        ));
    }

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym): array
    {
        $localization = self::localization($gym);
        $general = GymGeneralSettingsPayload::general($gym);
        $timezone = trim((string) $gym->timezone) ?: (string) config('app.timezone', 'UTC');
        $defaultLocale = self::defaultLocale($gym);
        $currency = strtoupper((string) ($gym->currency ?: 'GBP'));

        return [
            'canEdit' => $viewer->canManageGym(),
            'form' => [
                'locale' => $defaultLocale,
                'timezone' => $timezone,
                'currency' => $currency,
                'preferences' => $general['preferences'],
                'numbers' => $localization['numbers'],
                'languages' => $this->languageRows($localization['languages'], $defaultLocale),
            ],
            'options' => [
                'locales' => $this->localeOptions(),
                'timezones' => GymGeneralOptions::timezones($timezone),
                'currencies' => $this->currencyOptions($currency),
                'currencySymbols' => GymGeneralOptions::currencySymbols(),
                'dateFormats' => GymGeneralOptions::dateFormats($timezone),
                'timeFormats' => GymGeneralOptions::timeFormats(),
                'weekStarts' => GymGeneralOptions::weekStarts(),
                'decimalSeparators' => [
                    ['value' => 'dot', 'label' => '.    Dot', 'char' => '.'],
                    ['value' => 'comma', 'label' => ',    Comma', 'char' => ','],
                ],
                'thousandsSeparators' => [
                    ['value' => 'comma', 'label' => ',    Comma', 'char' => ','],
                    ['value' => 'dot', 'label' => '.    Dot', 'char' => '.'],
                    ['value' => 'space', 'label' => 'Space', 'char' => ' '],
                    ['value' => 'none', 'label' => 'None', 'char' => ''],
                ],
            ],
            'tabs' => $this->tabs($viewer, $gym),
            'routes' => [
                'update' => route('settings.localization.update'),
                'overview' => route('settings.index'),
            ],
        ];
    }

    /**
     * The rows of the Supported Languages table, in platform order with the
     * default language first. A gym that has never edited the list gets every
     * platform language, enabled — which is what members are offered today.
     *
     * @param  array<string, bool>  $stored
     * @return array<int, array{code: string, enabled: bool}>
     */
    private function languageRows(array $stored, string $defaultLocale): array
    {
        $codes = $stored === []
            ? array_fill_keys(self::supportedLocales(), true)
            : $stored;

        // The default language is always offered.
        $codes[$defaultLocale] = true;

        $rows = [];

        foreach (self::supportedLocales() as $locale) {
            if (! array_key_exists($locale, $codes)) {
                continue;
            }

            $row = ['code' => $locale, 'enabled' => (bool) $codes[$locale]];

            if ($locale === $defaultLocale) {
                array_unshift($rows, $row);
            } else {
                $rows[] = $row;
            }
        }

        return $rows;
    }

    /**
     * Every language this platform ships, whether or not the gym lists it.
     *
     * @return array<int, array{value: string, label: string, flag: string, tag: string}>
     */
    private function localeOptions(): array
    {
        $labels = config('localization.locale_labels', []);
        $labels = is_array($labels) ? $labels : [];
        $flags = config('localization.locale_flags', []);
        $flags = is_array($flags) ? $flags : [];

        $options = [];

        foreach (self::supportedLocales() as $locale) {
            $label = $labels[$locale] ?? null;

            $options[] = [
                'value' => $locale,
                'label' => is_string($label) && trim($label) !== '' ? $label : $locale,
                'flag' => is_string($flags[$locale] ?? null) ? $flags[$locale] : '',
                // The IETF-style tag shown in the table's Code column.
                'tag' => str_replace('_', '-', $locale),
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function currencyOptions(string $current): array
    {
        $options = GymGeneralOptions::currencies();

        // A gym set up with a currency that is not on the list keeps it
        // selectable, so opening this page cannot silently change it.
        $known = array_column($options, 'value');

        if ($current !== '' && ! in_array($current, $known, true)) {
            array_unshift($options, ['value' => $current, 'label' => $current]);
        }

        return $options;
    }

    /**
     * The settings tab strip. Same set as the sidebar's settings section, so a
     * gym owner sees one map of the area wherever they are standing.
     *
     * @return array<int, array<string, mixed>>
     */
    private function tabs(User $viewer, Gym $gym): array
    {
        $hasPlan = $gym->hasCurrentPlan();
        $planNote = 'Pick a plan in billing to open this.';

        $tabs = [
            ['key' => 'overview', 'label' => 'Overview', 'href' => route('settings.index')],
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym')],
            ['key' => 'billing', 'label' => 'Member Payments', 'href' => route('settings.payments')],
            [
                'key' => 'notifications',
                'label' => 'Notifications',
                'href' => route('settings.notifications'),
                'locked' => ! $hasPlan,
                'lockedNote' => $planNote,
            ],
        ];

        if ($viewer->isGymOwner()) {
            $tabs[] = ['key' => 'access', 'label' => 'Access & Security', 'href' => route('settings.access')];
        }

        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization'), 'current' => true];

        $tabs[] = [
            'key' => 'system',
            'label' => 'Integrations',
            'href' => route('settings.integrations'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        $tabs[] = [
            'key' => 'data',
            'label' => 'Data & Maintenance',
            'href' => route('settings.database-cleanup'),
            'locked' => ! $hasPlan,
            'lockedNote' => $planNote,
        ];

        return $tabs;
    }
}
