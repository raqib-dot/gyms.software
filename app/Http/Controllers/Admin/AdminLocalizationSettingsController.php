<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditLog;
use App\Models\Setting;
use App\Services\LocalizationService;
use App\Support\Geo\CountryLocales;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * JSON endpoints and page payload for the Localization tab of the React
 * System Settings page (Software Admin → Settings → System Settings).
 *
 * Follows the Security/Maintenance tab convention: every editable control
 * maps to a real runtime capability; environment-managed or unsupported
 * states are reported honestly in `managed`.
 */
class AdminLocalizationSettingsController extends AdminSettingsController
{
    use ReadsScalarQueryInput;

    public const SECTIONS = ['defaults', 'timezone', 'formats', 'numbers'];

    public const DATE_FORMATS = [
        'M j, Y' => 'Jul 17, 2026',
        'j M Y' => '17 Jul 2026',
        'd/m/Y' => '17/07/2026',
        'm/d/Y' => '07/17/2026',
        'Y-m-d' => '2026-07-17',
    ];

    /**
     * Platform-wide display currencies. The pinned majors first, then every
     * local currency CountryLocales knows (all of Asia included).
     *
     * @return array<string, string>
     */
    public static function currencies(): array
    {
        $pinned = ['GBP', 'USD', 'EUR', 'AUD', 'CAD', 'NZD', 'CHF', 'SEK', 'NOK', 'DKK', 'PLN', 'AED', 'INR', 'JPY', 'ZAR', 'BRL'];
        $all = CountryLocales::currencySymbols();
        $ordered = [];

        foreach ($pinned as $code) {
            if (isset($all[$code])) {
                $ordered[$code] = $all[$code];
            }
        }

        $rest = array_diff_key($all, $ordered);
        ksort($rest);

        return $ordered + $rest;
    }

    public const LOCALIZATION_EVENT_KEYS = [
        'system.localization_settings_updated',
        'system.language_added',
        'system.language_updated',
        'system.language_removed',
        'system.translations_updated',
        'system.translations_imported',
        'system.translations_exported',
        'system.translations_synced',
        'system.translation_cache_cleared',
        'system.translation_keys_purged',
    ];

    public function __construct(private readonly LocalizationService $localization)
    {
    }

    /**
     * Full payload for the Localization tab.
     *
     * @return array<string, mixed>
     */
    public function payload(Request $request): array
    {
        return [
            'languages' => $this->languages(),
            'settings' => $this->localizationSettings(),
            'managed' => $this->managedStates(),
            'health' => $this->localization->translationStats(),
            'previews' => $this->formatPreviews(),
            'events' => $this->recentLocalizationEvents(5),
            'namespaces' => $this->localization->namespaces('en'),
            'addable' => $this->addableLanguages(),
            'dateFormats' => self::DATE_FORMATS,
            'currencies' => self::currencies(),
            'timezones' => $this->timezoneOptions(),
            'routes' => [
                'update' => route('admin.settings.localization.update'),
                'addLanguage' => route('admin.settings.localization.languages.add'),
                'updateLanguage' => route('admin.settings.localization.languages.update'),
                'deleteLanguage' => route('admin.settings.localization.languages.delete'),
                'translations' => route('admin.settings.localization.translations'),
                'saveTranslations' => route('admin.settings.localization.translations.save'),
                'import' => route('admin.settings.localization.import'),
                'export' => route('admin.settings.localization.export'),
                'sync' => route('admin.settings.localization.sync'),
                'clearCache' => route('admin.settings.localization.cache.clear'),
                'purgeUnused' => route('admin.settings.localization.purge-unused'),
                'eventsIndex' => url('/super-admin/activity'),
            ],
        ];
    }

    /**
     * Save one section of the localization settings (JSON).
     */
    public function updateSettings(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $section = $this->scalarInput($request, 'section');
        if (! in_array($section, self::SECTIONS, true)) {
            return response()->json(['message' => 'Unknown settings section.'], 422);
        }

        $error = match ($section) {
            'defaults' => $this->saveDefaults($request),
            'timezone' => $this->saveTimezone($request),
            'formats' => $this->saveFormats($request),
            'numbers' => $this->saveNumbers($request),
        };

        if ($error !== null) {
            return $error;
        }

        $this->recordLocalizationEvent('system.localization_settings_updated', $request, ['section' => $section]);

        return response()->json([
            'message' => match ($section) {
                'defaults' => 'Language defaults saved. Changes take effect immediately.',
                'timezone' => 'Timezone settings saved.',
                'formats' => 'Regional formats saved.',
                'numbers' => 'Number and measurement preferences saved.',
            },
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Register a new language and scaffold its translation directory (JSON).
     */
    public function addLanguage(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'code' => 'required|string|in:'.implode(',', array_keys(LocalizationService::ADDABLE_LOCALES)),
        ]);

        try {
            $this->localization->addLocale($validated['code']);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->recordLocalizationEvent('system.language_added', $request, ['locale' => $validated['code']]);

        return response()->json([
            'message' => $this->localization->localeLabel($validated['code']).' added. Import translations to fill it — until then it falls back to English.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Activate/deactivate a language or make it the default (JSON).
     */
    public function updateLanguage(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'code' => 'required|string|max:10',
            'active' => 'nullable|boolean',
            'make_default' => 'nullable|boolean',
        ]);

        $code = (string) $validated['code'];
        if (! in_array($code, $this->localization->installedLocales(), true)) {
            return response()->json(['message' => 'Unknown language.'], 422);
        }

        try {
            if ((bool) ($validated['make_default'] ?? false)) {
                $this->localization->setLocaleActive($code, true);
                Setting::set('localization.default_locale', $code);
            } elseif (array_key_exists('active', $validated) && $validated['active'] !== null) {
                $this->localization->setLocaleActive($code, (bool) $validated['active']);
            }
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->recordLocalizationEvent('system.language_updated', $request, [
            'locale' => $code,
            'active' => $validated['active'] ?? null,
            'made_default' => (bool) ($validated['make_default'] ?? false),
        ]);

        return response()->json([
            'message' => $this->localization->localeLabel($code).' updated.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Delete a runtime-added language and its translation files (JSON).
     */
    public function deleteLanguage(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'code' => 'required|string|max:10',
            'confirm_text' => 'required|string|max:20',
        ]);

        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'DELETE') {
            return response()->json([
                'message' => 'Type DELETE to confirm removing this language.',
                'errors' => ['confirm_text' => ['Type DELETE exactly to confirm.']],
            ], 422);
        }

        $code = (string) $validated['code'];
        $label = $this->localization->localeLabel($code);

        try {
            $this->localization->removeLocale($code);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->recordLocalizationEvent('system.language_removed', $request, ['locale' => $code]);

        return response()->json([
            'message' => $label.' deleted, including its translation files.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Keys of one namespace for the translation editor (JSON).
     */
    public function translations(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'locale' => 'required|string|max:10',
            'namespace' => 'required|string|max:60',
        ]);

        $locale = (string) $validated['locale'];
        $namespace = (string) $validated['namespace'];

        if (! in_array($locale, $this->localization->installedLocales(), true)
            || ! in_array($namespace, $this->localization->namespaces('en'), true)) {
            return response()->json(['message' => 'Unknown language or namespace.'], 422);
        }

        $source = $this->localization->namespaceKeys('en', $namespace);
        $target = $this->localization->namespaceKeys($locale, $namespace);

        $keys = [];
        foreach ($source as $key => $enValue) {
            $keys[] = [
                'key' => $key,
                'source' => $enValue,
                'value' => $target[$key] ?? '',
            ];
        }

        return response()->json(['keys' => $keys]);
    }

    /**
     * Save edited translation values for one namespace (JSON). An empty
     * value removes the key so coverage reflects reality.
     */
    public function saveTranslations(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'locale' => 'required|string|max:10',
            'namespace' => 'required|string|max:60',
            'values' => 'required|array|max:2000',
        ]);

        $locale = (string) $validated['locale'];
        $namespace = (string) $validated['namespace'];

        if ($locale === 'en') {
            return response()->json(['message' => 'English is the canonical source and is edited in the codebase.'], 422);
        }

        if (! in_array($locale, $this->localization->installedLocales(), true)
            || ! in_array($namespace, $this->localization->namespaces('en'), true)) {
            return response()->json(['message' => 'Unknown language or namespace.'], 422);
        }

        $source = $this->localization->namespaceKeys('en', $namespace);
        $current = $this->localization->namespaceKeys($locale, $namespace);
        $changed = 0;

        foreach ($validated['values'] as $key => $value) {
            $key = (string) $key;
            // The framework converts empty strings to null; both mean "remove".
            if (! array_key_exists($key, $source) || ($value !== null && ! is_string($value))) {
                continue;
            }

            $value = trim((string) ($value ?? ''));
            if ($value === '') {
                if (array_key_exists($key, $current)) {
                    unset($current[$key]);
                    $changed++;
                }
            } elseif (($current[$key] ?? null) !== $value) {
                $current[$key] = $value;
                $changed++;
            }
        }

        if ($changed > 0) {
            $this->localization->writeNamespace($locale, $namespace, $current);
            $this->recordLocalizationEvent('system.translations_updated', $request, [
                'locale' => $locale,
                'namespace' => $namespace,
                'keys_changed' => $changed,
            ]);
        }

        return response()->json([
            'message' => $changed > 0 ? "Saved {$changed} translation(s)." : 'Nothing changed.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Import translations from pasted JSON (JSON).
     */
    public function import(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'locale' => 'required|string|max:10',
            'json' => 'required|string|max:2000000',
        ]);

        $locale = (string) $validated['locale'];
        if ($locale === 'en') {
            return response()->json(['message' => 'English is the canonical source and cannot be imported over.'], 422);
        }

        $decoded = json_decode((string) $validated['json'], true);
        if (! is_array($decoded)) {
            return response()->json([
                'message' => 'The import must be a JSON object of "namespace.key": "value" pairs.',
                'errors' => ['json' => ['Not valid JSON.']],
            ], 422);
        }

        try {
            $written = $this->localization->importTranslations($locale, $decoded);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        if ($written === 0) {
            return response()->json([
                'message' => 'No keys were imported — use "namespace.key" keys with string values.',
                'errors' => ['json' => ['No importable keys found.']],
            ], 422);
        }

        $this->recordLocalizationEvent('system.translations_imported', $request, [
            'locale' => $locale,
            'keys_written' => $written,
        ]);

        return response()->json([
            'message' => "Imported {$written} translation(s) into ".$this->localization->localeLabel($locale).'.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Download every translation of a locale as flat JSON.
     */
    public function export(Request $request): mixed
    {
        $this->authorizeAdmin($request);

        $locale = $this->scalarInput($request, 'locale', 'en');

        try {
            $translations = $this->localization->exportTranslations($locale);
        } catch (\InvalidArgumentException $e) {
            return response()->json(['message' => $e->getMessage()], 422);
        }

        $this->recordLocalizationEvent('system.translations_exported', $request, [
            'locale' => $locale,
            'keys' => count($translations),
        ]);

        return response()->streamDownload(function () use ($translations): void {
            echo json_encode($translations, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        }, 'translations-'.$locale.'-'.now()->format('Y-m-d').'.json', ['Content-Type' => 'application/json']);
    }

    /**
     * Rescan translation files and refresh the coverage statistics (JSON).
     */
    public function sync(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $stats = $this->localization->translationStats(fresh: true);
        $this->recordLocalizationEvent('system.translations_synced', $request, [
            'score' => $stats['totals']['score'],
        ]);

        return response()->json([
            'message' => 'Translations rescanned — coverage is '.$stats['totals']['score'].'%.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Clear the cached translation coverage statistics (JSON).
     */
    public function clearCache(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $this->localization->clearStatsCache();
        $this->recordLocalizationEvent('system.translation_cache_cleared', $request);

        return response()->json([
            'message' => 'Cached translation statistics cleared. They are recomputed on the next scan.',
            'localization' => $this->freshState(),
        ]);
    }

    /**
     * Remove keys that no longer exist in English from all other locales (JSON).
     */
    public function purgeUnused(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate(['confirm_text' => 'required|string|max:20']);
        if (strtoupper(trim((string) $validated['confirm_text'])) !== 'PURGE') {
            return response()->json([
                'message' => 'Type PURGE to confirm removing stale translation keys.',
                'errors' => ['confirm_text' => ['Type PURGE exactly to confirm.']],
            ], 422);
        }

        $removed = $this->localization->purgeUnusedKeys();
        $total = array_sum($removed);

        $this->recordLocalizationEvent('system.translation_keys_purged', $request, [
            'removed' => $removed,
            'total' => $total,
        ]);

        return response()->json([
            'message' => $total > 0
                ? "Removed {$total} stale key(s) that no longer exist in English."
                : 'No stale keys found — every locale matches the English key set.',
            'localization' => $this->freshState(),
        ]);
    }

    // ------------------------------------------------------------------
    // Section savers
    // ------------------------------------------------------------------

    private function saveDefaults(Request $request): ?JsonResponse
    {
        $installed = $this->localization->installedLocales();

        $validated = $request->validate([
            'default_locale' => 'required|string|in:'.implode(',', $installed),
            'fallback_locale' => 'required|string|in:'.implode(',', $installed),
            'detect_ip_country' => 'required|boolean',
            'detect_browser_language' => 'required|boolean',
        ]);

        Setting::set('localization.default_locale', (string) $validated['default_locale']);
        Setting::set('localization.ip_country.enabled', (bool) $validated['detect_ip_country'], 'boolean');
        Setting::set('localization.accept_language.enabled', (bool) $validated['detect_browser_language'], 'boolean');

        // The translator's missing-key fallback is env-driven, like APP_DEBUG.
        $this->updateEnvFile('APP_FALLBACK_LOCALE', (string) $validated['fallback_locale']);
        config(['app.fallback_locale' => (string) $validated['fallback_locale']]);
        $this->finalizeSettingsWrite();

        return null;
    }

    private function saveTimezone(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'default_gym_timezone' => 'required|string|timezone:all',
        ]);

        Setting::set('localization.timezone.default_gym', (string) $validated['default_gym_timezone']);

        return null;
    }

    private function saveFormats(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'date_format' => ['required', 'string', \Illuminate\Validation\Rule::in(array_keys(self::DATE_FORMATS))],
            'time_format' => 'required|string|in:12,24',
            'first_day_of_week' => 'required|string|in:monday,sunday',
            'week_numbering' => 'required|string|in:iso8601,us',
            'currency' => 'required|string|in:'.implode(',', array_keys(self::currencies())),
        ]);

        Setting::set('localization.formats.date', (string) $validated['date_format']);
        Setting::set('localization.formats.time', (string) $validated['time_format']);
        Setting::set('localization.formats.first_day_of_week', (string) $validated['first_day_of_week']);
        Setting::set('localization.formats.week_numbering', (string) $validated['week_numbering']);
        Setting::set('localization.formats.currency', (string) $validated['currency']);

        return null;
    }

    private function saveNumbers(Request $request): ?JsonResponse
    {
        $validated = $request->validate([
            'decimal_separator' => ['required', 'string', \Illuminate\Validation\Rule::in(['.', ','])],
            'thousands_separator' => ['required', 'string', \Illuminate\Validation\Rule::in(['.', ',', ' ', 'none'])],
            'measurement_system' => 'required|string|in:metric,imperial',
            'temperature_unit' => 'required|string|in:celsius,fahrenheit',
        ]);

        $thousands = (string) $validated['thousands_separator'];
        if ($thousands === (string) $validated['decimal_separator']) {
            return response()->json([
                'message' => 'The decimal and thousands separators must be different.',
                'errors' => ['thousands_separator' => ['Must differ from the decimal separator.']],
            ], 422);
        }

        Setting::set('localization.numbers.decimal_separator', (string) $validated['decimal_separator']);
        Setting::set('localization.numbers.thousands_separator', $thousands);
        Setting::set('localization.measurement.system', (string) $validated['measurement_system']);
        Setting::set('localization.measurement.temperature', (string) $validated['temperature_unit']);

        return null;
    }

    // ------------------------------------------------------------------
    // Payload builders
    // ------------------------------------------------------------------

    /**
     * @return array<string, mixed>
     */
    private function freshState(): array
    {
        return [
            'languages' => $this->languages(),
            'settings' => $this->localizationSettings(),
            'health' => $this->localization->translationStats(),
            'previews' => $this->formatPreviews(),
            'events' => $this->recentLocalizationEvents(5),
            'addable' => $this->addableLanguages(),
        ];
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function languages(): array
    {
        $stats = $this->localization->translationStats();
        $disabled = $this->localization->disabledLocales();
        $default = $this->localization->defaultLocale();
        $extra = $this->localization->extraLocales();

        $languages = [];
        foreach ($this->localization->installedLocales() as $code) {
            $perLocale = $stats['perLocale'][$code] ?? null;

            $languages[] = [
                'code' => $code,
                'label' => $this->localization->localeLabel($code),
                'flag' => $this->localization->localeFlag($code),
                'direction' => $this->localization->isRtl($code) ? 'RTL' : 'LTR',
                'default' => $code === $default,
                'active' => ! in_array($code, $disabled, true),
                'builtin' => ! isset($extra[$code]),
                'completion' => $code === 'en' ? 100 : (int) ($perLocale['completion'] ?? 0),
                'translated' => $code === 'en' ? null : ($perLocale['translated'] ?? 0),
                'missing' => $code === 'en' ? null : ($perLocale['missing'] ?? 0),
            ];
        }

        return $languages;
    }

    /**
     * @return array<string, mixed>
     */
    private function localizationSettings(): array
    {
        return [
            'default_locale' => $this->localization->defaultLocale(),
            'fallback_locale' => (string) config('app.fallback_locale', 'en'),
            'detect_ip_country' => filter_var(
                Setting::get('localization.ip_country.enabled', config('localization.ip_country.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'detect_browser_language' => filter_var(
                Setting::get('localization.accept_language.enabled', config('localization.accept_language.enabled', true)),
                FILTER_VALIDATE_BOOLEAN
            ),
            'default_gym_timezone' => (string) Setting::get('localization.timezone.default_gym', 'Europe/London'),
            'date_format' => (string) Setting::get('localization.formats.date', 'j M Y'),
            'time_format' => (string) Setting::get('localization.formats.time', '24'),
            'first_day_of_week' => (string) Setting::get('localization.formats.first_day_of_week', 'monday'),
            'week_numbering' => (string) Setting::get('localization.formats.week_numbering', 'iso8601'),
            'currency' => (string) Setting::get('localization.formats.currency', 'GBP'),
            'decimal_separator' => (string) Setting::get('localization.numbers.decimal_separator', '.'),
            'thousands_separator' => (string) Setting::get('localization.numbers.thousands_separator', ','),
            'measurement_system' => (string) Setting::get('localization.measurement.system', 'metric'),
            'temperature_unit' => (string) Setting::get('localization.measurement.temperature', 'celsius'),
        ];
    }

    /**
     * Controls from the reference design that are locked or unsupported.
     *
     * @return array<string, mixed>
     */
    private function managedStates(): array
    {
        return [
            'app_timezone' => [
                'value' => (string) config('app.timezone', 'UTC'),
                'reason' => 'All timestamps are stored in UTC. Changing the storage timezone at runtime would corrupt existing records, so it is fixed in the application config.',
            ],
            'gym_timezone' => [
                'state' => true,
                'reason' => 'Always on. Each gym sets its own timezone in its gym settings, and times are shown in gym-local time.',
            ],
            'user_timezone' => [
                'reason' => 'There is no per-user timezone: members and staff see times in their gym\'s timezone.',
            ],
            'reset_translations' => [
                'reason' => 'Translation files ship with the application. To reset them, redeploy or restore lang/ from version control.',
            ],
        ];
    }

    /**
     * Live previews for the Regional Formats rail, rendered from the saved
     * settings and the current date — nothing hard-coded.
     *
     * @return array<string, string>
     */
    private function formatPreviews(): array
    {
        $settings = $this->localizationSettings();
        $now = now();

        $dateFormat = $settings['date_format'];
        $timeFormat = $settings['time_format'] === '12' ? 'g:i A' : 'H:i';
        $decimal = $settings['decimal_separator'];
        $thousands = $settings['thousands_separator'] === 'none' ? '' : $settings['thousands_separator'];
        $currency = $settings['currency'];
        $symbol = self::currencies()[$currency] ?? '';

        return [
            'date' => $now->format($dateFormat),
            'time' => $now->format($timeFormat),
            'dateTime' => $now->format($dateFormat).' '.$now->format($timeFormat),
            'number' => number_format(1234.56, 2, $decimal, $thousands),
            'currency' => $currency.' ('.$symbol.')',
            'firstDayOfWeek' => ucfirst($settings['first_day_of_week']),
            'weekNumbering' => $settings['week_numbering'] === 'iso8601' ? 'ISO 8601' : 'US (weeks start Sunday)',
        ];
    }

    /**
     * @return array<int, array<string, string>>
     */
    private function addableLanguages(): array
    {
        $installed = $this->localization->installedLocales();

        $options = [];
        foreach (LocalizationService::ADDABLE_LOCALES as $code => $meta) {
            if (in_array($code, $installed, true)) {
                continue;
            }

            $options[] = [
                'code' => $code,
                'label' => $meta['label'],
                'flag' => $meta['flag'],
                'direction' => $this->localization->isRtl($code) ? 'RTL' : 'LTR',
            ];
        }

        return $options;
    }

    /**
     * @return array<int, array<string, mixed>>
     */
    private function recentLocalizationEvents(int $limit): array
    {
        try {
            if (! Schema::hasTable('audit_logs')) {
                return [];
            }

            return AuditLog::withoutGymScope()
                ->whereIn('event', self::LOCALIZATION_EVENT_KEYS)
                ->latest('created_at')
                ->limit($limit)
                ->get()
                ->map(function (AuditLog $log): array {
                    $meta = AdminSystemSettingsController::SYSTEM_EVENTS[$log->event]
                        ?? ['title' => Str::headline(str_replace('system.', '', (string) $log->event)), 'tone' => 'blue'];

                    return [
                        'id' => (int) $log->id,
                        'title' => $meta['title'],
                        'detail' => (string) ($log->user?->email ?? ''),
                        'severity' => match ($meta['tone']) {
                            'red' => 'danger',
                            'amber' => 'warning',
                            default => 'ok',
                        },
                        'createdAt' => $log->created_at?->toIso8601String(),
                    ];
                })
                ->values()
                ->all();
        } catch (\Throwable) {
            return [];
        }
    }

    /**
     * @return array<int, string>
     */
    private function timezoneOptions(): array
    {
        $options = [
            'UTC',
            'Europe/London',
            'Europe/Paris',
            'Europe/Berlin',
            'Europe/Madrid',
            'Europe/Amsterdam',
            'Europe/Lisbon',
            'Europe/Rome',
            'America/New_York',
            'America/Chicago',
            'America/Denver',
            'America/Los_Angeles',
            'America/Sao_Paulo',
            'Asia/Dubai',
            'Asia/Karachi',
            'Asia/Kolkata',
            'Asia/Singapore',
            'Asia/Tokyo',
            'Australia/Sydney',
            'Pacific/Auckland',
        ];

        $stored = (string) Setting::get('localization.timezone.default_gym', 'Europe/London');
        if ($stored !== '' && ! in_array($stored, $options, true) && in_array($stored, timezone_identifiers_list(), true)) {
            array_unshift($options, $stored);
        }

        return $options;
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function recordLocalizationEvent(string $event, Request $request, array $context = []): void
    {
        try {
            AuditLog::logCustomEvent($event, null, null, array_merge($context, [
                'actor' => (string) ($request->user()?->email ?? ''),
            ]));
        } catch (\Throwable) {
            // Event recording must never block the underlying admin action.
        }
    }
}
