<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use App\Support\Settings\GymGeneralOptions;

/**
 * Everything the General Settings page (/settings/gym) renders, and the shape
 * the stored values take.
 *
 * The gym's identity, address, timezone, currency and locale live in their own
 * columns. The rest — social links, operating-hours flags, display preferences
 * and member ID numbering — sits under `gyms.settings.general`.
 */
class GymGeneralSettingsPayload
{
    /**
     * The stored shape of `gyms.settings.general`, and what "Reset to defaults"
     * writes back.
     *
     * @return array<string, mixed>
     */
    public static function defaults(): array
    {
        $social = [];
        foreach (GymGeneralOptions::SOCIAL_NETWORKS as $network) {
            $social[$network] = '';
        }

        return [
            'open_24_hours' => false,
            'social' => $social,
            'preferences' => [
                'date_format' => 'j M Y',
                'time_format' => '24',
                'week_starts_on' => 'monday',
            ],
            'member_ids' => [
                'auto_generate' => false,
                'prefix' => '',
                'next_number' => 1,
            ],
        ];
    }

    /**
     * The default opening hours a gym starts with, and what the reset restores.
     *
     * @return array<string, array{open: string, close: string, closed: bool}>
     */
    public static function defaultOpeningHours(): array
    {
        $hours = [];

        foreach (GymGeneralOptions::DAYS as $day) {
            $hours[$day] = [
                'open' => '06:00',
                'close' => '22:00',
                'closed' => $day === 'sunday',
            ];
        }

        return $hours;
    }

    /**
     * The gym's stored general settings, with every key filled in.
     *
     * @return array<string, mixed>
     */
    public static function general(Gym $gym): array
    {
        $defaults = self::defaults();
        $stored = data_get($gym->settings, 'general');
        $stored = is_array($stored) ? $stored : [];

        $social = [];
        foreach (GymGeneralOptions::SOCIAL_NETWORKS as $network) {
            $social[$network] = trim((string) data_get($stored, "social.{$network}", ''));
        }

        $dateFormat = (string) data_get($stored, 'preferences.date_format', $defaults['preferences']['date_format']);
        $timeFormat = (string) data_get($stored, 'preferences.time_format', $defaults['preferences']['time_format']);
        $weekStart = (string) data_get($stored, 'preferences.week_starts_on', $defaults['preferences']['week_starts_on']);

        return [
            'open_24_hours' => (bool) data_get($stored, 'open_24_hours', false),
            'social' => $social,
            'preferences' => [
                'date_format' => array_key_exists($dateFormat, GymGeneralOptions::DATE_FORMATS)
                    ? $dateFormat
                    : $defaults['preferences']['date_format'],
                'time_format' => in_array($timeFormat, GymGeneralOptions::TIME_FORMATS, true)
                    ? $timeFormat
                    : $defaults['preferences']['time_format'],
                'week_starts_on' => in_array($weekStart, GymGeneralOptions::WEEK_STARTS, true)
                    ? $weekStart
                    : $defaults['preferences']['week_starts_on'],
            ],
            'member_ids' => [
                'auto_generate' => (bool) data_get($stored, 'member_ids.auto_generate', false),
                'prefix' => trim((string) data_get($stored, 'member_ids.prefix', '')),
                'next_number' => max(1, (int) data_get($stored, 'member_ids.next_number', 1)),
            ],
        ];
    }

    /**
     * The gym's opening hours, with every day present.
     *
     * @return array<string, array{open: string, close: string, closed: bool}>
     */
    public static function openingHours(Gym $gym): array
    {
        $stored = is_array($gym->opening_hours) ? $gym->opening_hours : [];
        $defaults = self::defaultOpeningHours();
        $hours = [];

        foreach (GymGeneralOptions::DAYS as $day) {
            $entry = is_array($stored[$day] ?? null) ? $stored[$day] : [];

            $hours[$day] = [
                'open' => self::time($entry['open'] ?? null, $defaults[$day]['open']),
                'close' => self::time($entry['close'] ?? null, $defaults[$day]['close']),
                'closed' => (bool) ($entry['closed'] ?? $defaults[$day]['closed']),
            ];
        }

        return $hours;
    }

    private static function time(mixed $value, string $fallback): string
    {
        $value = trim((string) $value);

        return preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) === 1 ? $value : $fallback;
    }

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, Gym $gym): array
    {
        $general = self::general($gym);
        $timezone = trim((string) $gym->timezone) ?: (string) config('app.timezone', 'UTC');
        $country = strtoupper(trim((string) $gym->country));

        return [
            'gym' => [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
                'logoUrl' => $gym->logo_url,
                // Only a light logo the gym uploaded; the page shows an empty slot otherwise.
                'lightLogoUrl' => $gym->logo_light_path ? route('gyms.logo.light', $gym) : null,
                'initials' => self::initials((string) $gym->name),
            ],
            'canEdit' => $viewer->canManageGym(),
            'form' => [
                'name' => (string) $gym->name,
                'email' => (string) ($gym->email ?? ''),
                'phone' => (string) ($gym->phone ?? ''),
                'website' => (string) ($gym->website ?? ''),
                'address_line_1' => (string) ($gym->address_line_1 ?? ''),
                'address_line_2' => (string) ($gym->address_line_2 ?? ''),
                'city' => (string) ($gym->city ?? ''),
                'postcode' => (string) ($gym->postcode ?? ''),
                'country' => $country,
                'timezone' => $timezone,
                'currency' => strtoupper((string) ($gym->currency ?: 'GBP')),
                // Folded onto a shipped locale: a stored en_GB matches no option,
                // so the picker showed English while the save posted en_GB.
                'locale' => GymLocalizationSettingsPayload::defaultLocale($gym),
                'opening_hours' => self::openingHours($gym),
                'open_24_hours' => $general['open_24_hours'],
                'social' => $general['social'],
                'preferences' => $general['preferences'],
                'member_ids' => $general['member_ids'],
            ],
            'options' => [
                'timezones' => GymGeneralOptions::timezones($timezone),
                'currencies' => GymGeneralOptions::currencies(),
                'countries' => GymGeneralOptions::countries($country),
                'dialCodes' => GymGeneralOptions::dialCodes(),
                'locales' => $this->localeOptions(),
                'dateFormats' => GymGeneralOptions::dateFormats($timezone),
                'timeFormats' => GymGeneralOptions::timeFormats(),
                'weekStarts' => GymGeneralOptions::weekStarts(),
                'times' => GymGeneralOptions::timesOfDay(),
                'days' => array_map(
                    static fn (string $day): array => ['value' => $day, 'label' => ucfirst($day)],
                    GymGeneralOptions::DAYS
                ),
            ],
            'tabs' => $this->tabs($viewer, $gym),
            'routes' => [
                'update' => route('settings.gym.update'),
                'reset' => route('settings.gym.reset'),
                'overview' => route('settings.index'),
            ],
        ];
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
            ['key' => 'general', 'label' => 'General', 'href' => route('settings.gym'), 'current' => true],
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

        $tabs[] = ['key' => 'localization', 'label' => 'Localization', 'href' => route('settings.localization')];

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

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function localeOptions(): array
    {
        $supported = config('localization.supported_locales', ['en']);
        $supported = is_array($supported) ? $supported : ['en'];
        $labels = config('localization.locale_labels', []);
        $labels = is_array($labels) ? $labels : [];

        $options = [];

        foreach ($supported as $locale) {
            if (! is_string($locale) || trim($locale) === '') {
                continue;
            }

            $label = $labels[$locale] ?? null;

            $options[] = [
                'value' => $locale,
                'label' => is_string($label) && trim($label) !== '' ? $label : $locale,
            ];
        }

        return $options;
    }

    private static function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        if ($parts === []) {
            return '?';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
