<?php

namespace App\Services;

use App\Models\Setting;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\File;

/**
 * Locale registry and translation-file operations for the Localization tab
 * of the Software Admin System Settings page.
 *
 * The seven built-in locales live in config/localization.php and ship with
 * the app; runtime-added locales live in the localization.extra_locales
 * setting and get their own lang/{code} directory. Active/inactive state
 * lives in localization.disabled_locales and is applied to the runtime
 * config by AppServiceProvider, so the language switcher, locale resolver
 * and profile selectors all react to it.
 */
class LocalizationService
{
    public const STATS_CACHE_KEY = 'localization.translation_stats.v1';

    private const RTL_LOCALES = ['ar', 'he', 'fa', 'ur'];

    /**
     * A translation file name: lowercase letters, digits, underscores and
     * hyphens (lang/en ships files like access-control-feature.php). It must
     * not start with a hyphen, and dots and slashes are never allowed, so a
     * namespace can't point outside lang/{locale}.
     */
    private const NAMESPACE_NAME_PATTERN = '[a-z0-9_][a-z0-9_-]*';

    /**
     * Locales offered by "Add Language", beyond the built-in ones (the seven
     * European locales plus ja, ko, zh_CN, zh_TW, hi, th, vi, id and ms, which
     * ship with the app — see config/localization.php).
     *
     * @var array<string, array{label: string, flag: string}>
     */
    public const ADDABLE_LOCALES = [
        'ar' => ['label' => 'العربية (Arabic)', 'flag' => '🇸🇦'],
        'bn' => ['label' => 'বাংলা (Bengali)', 'flag' => '🇧🇩'],
        'cs' => ['label' => 'Čeština', 'flag' => '🇨🇿'],
        'da' => ['label' => 'Dansk', 'flag' => '🇩🇰'],
        'el' => ['label' => 'Ελληνικά', 'flag' => '🇬🇷'],
        'fi' => ['label' => 'Suomi', 'flag' => '🇫🇮'],
        'he' => ['label' => 'עברית (Hebrew)', 'flag' => '🇮🇱'],
        'hi' => ['label' => 'हिन्दी (Hindi)', 'flag' => '🇮🇳'],
        'ja' => ['label' => '日本語 (Japanese)', 'flag' => '🇯🇵'],
        'km' => ['label' => 'ខ្មែរ (Khmer)', 'flag' => '🇰🇭'],
        'ko' => ['label' => '한국어 (Korean)', 'flag' => '🇰🇷'],
        'my' => ['label' => 'မြန်မာ (Burmese)', 'flag' => '🇲🇲'],
        'ne' => ['label' => 'नेपाली (Nepali)', 'flag' => '🇳🇵'],
        'no' => ['label' => 'Norsk', 'flag' => '🇳🇴'],
        'pl' => ['label' => 'Polski', 'flag' => '🇵🇱'],
        'pt_PT' => ['label' => 'Português (Portugal)', 'flag' => '🇵🇹'],
        'ro' => ['label' => 'Română', 'flag' => '🇷🇴'],
        'ru' => ['label' => 'Русский', 'flag' => '🇷🇺'],
        'si' => ['label' => 'සිංහල (Sinhala)', 'flag' => '🇱🇰'],
        'sv' => ['label' => 'Svenska', 'flag' => '🇸🇪'],
        'ta' => ['label' => 'தமிழ் (Tamil)', 'flag' => '🇮🇳'],
        'tl' => ['label' => 'Filipino', 'flag' => '🇵🇭'],
        'tr' => ['label' => 'Türkçe', 'flag' => '🇹🇷'],
        'ur' => ['label' => 'اردو (Urdu)', 'flag' => '🇵🇰'],
        'zh_CN' => ['label' => '中文（简体）', 'flag' => '🇨🇳'],
    ];

    // ------------------------------------------------------------------
    // Locale registry
    // ------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    public function builtinLocales(): array
    {
        $base = config('localization.builtin_locales', config('localization.supported_locales', ['en']));

        return array_values(array_map('strval', (array) $base));
    }

    /**
     * @return array<string, array{label: string, flag: string}>
     */
    public function extraLocales(): array
    {
        $extra = Setting::get('localization.extra_locales', []);
        if (! is_array($extra)) {
            return [];
        }

        $result = [];
        foreach ($extra as $code => $meta) {
            $code = (string) $code;
            if ($code === '' || ! is_array($meta)) {
                continue;
            }

            $result[$code] = [
                'label' => (string) ($meta['label'] ?? $code),
                'flag' => (string) ($meta['flag'] ?? '🏳️'),
            ];
        }

        return $result;
    }

    /**
     * @return array<int, string>
     */
    public function installedLocales(): array
    {
        return array_values(array_unique(array_merge($this->builtinLocales(), array_keys($this->extraLocales()))));
    }

    /**
     * @return array<int, string>
     */
    public function disabledLocales(): array
    {
        $disabled = Setting::get('localization.disabled_locales', []);
        if (! is_array($disabled)) {
            return [];
        }

        // The canonical locale and the current default can never be disabled.
        return array_values(array_filter(
            array_map('strval', $disabled),
            fn (string $code): bool => $code !== 'en' && $code !== $this->defaultLocale()
        ));
    }

    public function defaultLocale(): string
    {
        $stored = trim((string) (Setting::get('localization.default_locale', '') ?? ''));

        return $stored !== '' && in_array($stored, $this->installedLocales(), true) ? $stored : 'en';
    }

    public function isRtl(string $code): bool
    {
        return in_array(strtolower(substr($code, 0, 2)), self::RTL_LOCALES, true);
    }

    public function localeLabel(string $code): string
    {
        $labels = (array) config('localization.locale_labels', []);
        if (isset($labels[$code])) {
            return (string) $labels[$code];
        }

        return $this->extraLocales()[$code]['label']
            ?? self::ADDABLE_LOCALES[$code]['label']
            ?? $code;
    }

    public function localeFlag(string $code): string
    {
        $flags = (array) config('localization.locale_flags', []);

        return (string) ($flags[$code]
            ?? ($this->extraLocales()[$code]['flag'] ?? (self::ADDABLE_LOCALES[$code]['flag'] ?? '🏳️')));
    }

    /**
     * Register a new runtime locale and scaffold its lang directory.
     */
    public function addLocale(string $code): void
    {
        $meta = self::ADDABLE_LOCALES[$code] ?? null;
        if ($meta === null || in_array($code, $this->installedLocales(), true)) {
            throw new \InvalidArgumentException('This language cannot be added.');
        }

        File::ensureDirectoryExists($this->localePath($code));

        $extra = $this->extraLocales();
        $extra[$code] = $meta;
        Setting::set('localization.extra_locales', $extra, 'json');
        $this->clearStatsCache();
    }

    /**
     * Remove a runtime-added locale and delete its translation files.
     * Built-in locales ship with the app and can only be deactivated.
     */
    public function removeLocale(string $code): void
    {
        $extra = $this->extraLocales();
        if (! isset($extra[$code])) {
            throw new \InvalidArgumentException('Built-in languages cannot be deleted — deactivate them instead.');
        }

        unset($extra[$code]);
        Setting::set('localization.extra_locales', $extra, 'json');

        $disabled = array_values(array_diff($this->rawDisabled(), [$code]));
        Setting::set('localization.disabled_locales', $disabled, 'json');

        if (trim((string) Setting::get('localization.default_locale', '')) === $code) {
            Setting::forget('localization.default_locale');
        }

        File::deleteDirectory($this->localePath($code));
        $this->clearStatsCache();
    }

    public function setLocaleActive(string $code, bool $active): void
    {
        if (! in_array($code, $this->installedLocales(), true)) {
            throw new \InvalidArgumentException('Unknown language.');
        }

        if (! $active && ($code === 'en' || $code === $this->defaultLocale())) {
            throw new \InvalidArgumentException('The default language cannot be deactivated.');
        }

        $disabled = $this->rawDisabled();
        $disabled = $active
            ? array_values(array_diff($disabled, [$code]))
            : array_values(array_unique(array_merge($disabled, [$code])));

        Setting::set('localization.disabled_locales', $disabled, 'json');
    }

    // ------------------------------------------------------------------
    // Translation files
    // ------------------------------------------------------------------

    public function localePath(string $code): string
    {
        if (! preg_match('/^[a-z]{2}(_[A-Z]{2})?$/', $code)) {
            throw new \InvalidArgumentException('Invalid locale code.');
        }

        return lang_path($code);
    }

    /**
     * Namespaces (translation files) of the canonical locale, including the
     * pages/ subdirectory as "pages/{file}".
     *
     * @return array<int, string>
     */
    public function namespaces(string $locale = 'en'): array
    {
        $path = $this->localePath($locale);
        if (! File::isDirectory($path)) {
            return [];
        }

        $namespaces = [];
        foreach (File::files($path) as $file) {
            if ($file->getExtension() === 'php') {
                $namespaces[] = $file->getFilenameWithoutExtension();
            }
        }

        $pagesPath = $path.DIRECTORY_SEPARATOR.'pages';
        if (File::isDirectory($pagesPath)) {
            foreach (File::files($pagesPath) as $file) {
                if ($file->getExtension() === 'php') {
                    $namespaces[] = 'pages/'.$file->getFilenameWithoutExtension();
                }
            }
        }

        // Callers load every listed namespace, and one that fails the name
        // check throws. Leave out a stray file with an unusable name (a
        // capital letter, a space, a dot) rather than breaking the stats,
        // sync, export and the whole Localization tab over it.
        $namespaces = array_values(array_filter($namespaces, fn (string $namespace): bool => $this->isValidNamespace($namespace)));

        sort($namespaces);

        return $namespaces;
    }

    /**
     * Flattened key => string value map for one namespace of one locale.
     *
     * @return array<string, string>
     */
    public function namespaceKeys(string $locale, string $namespace): array
    {
        $file = $this->namespaceFile($locale, $namespace);
        if (! File::exists($file)) {
            return [];
        }

        try {
            $data = include $file;
        } catch (\Throwable) {
            return [];
        }

        return is_array($data) ? $this->flatten($data) : [];
    }

    /**
     * Write a namespace file from a flattened key => string value map.
     *
     * @param  array<string, string>  $flatValues
     */
    public function writeNamespace(string $locale, string $namespace, array $flatValues): void
    {
        $this->assertValidNamespace($namespace);

        $file = $this->namespaceFile($locale, $namespace);
        File::ensureDirectoryExists(dirname($file));

        $nested = $this->unflatten($flatValues);
        $export = var_export($nested, true);

        File::put($file, "<?php\n\nreturn ".$export.";\n");
        $this->clearStatsCache();
    }

    /**
     * Merge imported translations (flat "namespace.key" => value) into the
     * locale's files. Returns the number of keys written.
     *
     * @param  array<string, mixed>  $flat
     */
    public function importTranslations(string $locale, array $flat): int
    {
        if (! in_array($locale, $this->installedLocales(), true)) {
            throw new \InvalidArgumentException('Unknown language.');
        }

        $byNamespace = [];
        foreach ($flat as $key => $value) {
            $key = (string) $key;
            if (! is_string($value) || ! str_contains($key, '.')) {
                continue;
            }

            [$namespace, $rest] = explode('.', $key, 2);
            // Same file-name rule as everywhere else, so an export of a
            // hyphenated file (access-control-feature.title) or a pages/
            // file (pages/settings_integrations.title) imports back.
            if ($rest === '' || ! $this->isValidNamespace($namespace)) {
                continue;
            }

            $byNamespace[$namespace][$rest] = $value;
        }

        $written = 0;
        foreach ($byNamespace as $namespace => $values) {
            $existing = $this->namespaceKeys($locale, $namespace);
            $merged = array_merge($existing, $values);
            $this->writeNamespace($locale, $namespace, $merged);
            $written += count($values);
        }

        return $written;
    }

    /**
     * Full flattened export for one locale: "namespace.key" => value.
     *
     * @return array<string, string>
     */
    public function exportTranslations(string $locale): array
    {
        if (! in_array($locale, $this->installedLocales(), true)) {
            throw new \InvalidArgumentException('Unknown language.');
        }

        $result = [];
        foreach ($this->namespaces($locale) as $namespace) {
            foreach ($this->namespaceKeys($locale, $namespace) as $key => $value) {
                $result[$namespace.'.'.$key] = $value;
            }
        }

        return $result;
    }

    /**
     * Remove keys that no longer exist in the canonical (en) locale from
     * every other installed locale. Returns keys removed per locale.
     *
     * @return array<string, int>
     */
    public function purgeUnusedKeys(): array
    {
        $removedPerLocale = [];

        foreach ($this->installedLocales() as $locale) {
            if ($locale === 'en') {
                continue;
            }

            $removed = 0;
            foreach ($this->namespaces('en') as $namespace) {
                $canonical = $this->namespaceKeys('en', $namespace);
                $current = $this->namespaceKeys($locale, $namespace);
                if ($current === []) {
                    continue;
                }

                $kept = array_intersect_key($current, $canonical);
                if (count($kept) !== count($current)) {
                    $removed += count($current) - count($kept);
                    $this->writeNamespace($locale, $namespace, $kept);
                }
            }

            if ($removed > 0) {
                $removedPerLocale[$locale] = $removed;
            }
        }

        $this->clearStatsCache();

        return $removedPerLocale;
    }

    // ------------------------------------------------------------------
    // Translation statistics
    // ------------------------------------------------------------------

    /**
     * Coverage per locale + aggregate health, computed against the canonical
     * en key set. "Partial" means the key exists but its value is identical
     * to the English one (usually an untranslated copy).
     *
     * @return array{perLocale: array<string, array{total: int, present: int, translated: int, identical: int, missing: int, completion: int}>, totals: array{complete: int, partial: int, missing: int, total: int, score: int}, computedAt: string}
     */
    public function translationStats(bool $fresh = false): array
    {
        if ($fresh) {
            $this->clearStatsCache();
        }

        return Cache::remember(self::STATS_CACHE_KEY, 3600, function (): array {
            $canonical = [];
            foreach ($this->namespaces('en') as $namespace) {
                foreach ($this->namespaceKeys('en', $namespace) as $key => $value) {
                    $canonical[$namespace.'.'.$key] = $value;
                }
            }

            $total = count($canonical);
            $perLocale = [];
            $sumComplete = 0;
            $sumPartial = 0;
            $sumMissing = 0;

            foreach ($this->installedLocales() as $locale) {
                if ($locale === 'en') {
                    continue;
                }

                $values = $this->exportTranslations($locale);
                $present = 0;
                $identical = 0;

                foreach ($canonical as $key => $enValue) {
                    if (! array_key_exists($key, $values)) {
                        continue;
                    }

                    $present++;
                    if ($values[$key] === $enValue) {
                        $identical++;
                    }
                }

                $missing = $total - $present;
                $perLocale[$locale] = [
                    'total' => $total,
                    'present' => $present,
                    'translated' => $present - $identical,
                    'identical' => $identical,
                    'missing' => $missing,
                    'completion' => $total > 0 ? (int) round(($present / $total) * 100) : 0,
                ];

                $sumComplete += $present - $identical;
                $sumPartial += $identical;
                $sumMissing += $missing;
            }

            $grandTotal = $sumComplete + $sumPartial + $sumMissing;

            return [
                'perLocale' => $perLocale,
                'totals' => [
                    'complete' => $sumComplete,
                    'partial' => $sumPartial,
                    'missing' => $sumMissing,
                    'total' => $grandTotal,
                    'score' => $grandTotal > 0 ? (int) round(($sumComplete / $grandTotal) * 100) : 100,
                ],
                'computedAt' => now()->toIso8601String(),
            ];
        });
    }

    public function clearStatsCache(): void
    {
        try {
            Cache::forget(self::STATS_CACHE_KEY);
        } catch (\Throwable) {
            // A broken cache store must not block translation operations.
        }
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /**
     * @return array<int, string>
     */
    private function rawDisabled(): array
    {
        $disabled = Setting::get('localization.disabled_locales', []);

        return is_array($disabled) ? array_values(array_map('strval', $disabled)) : [];
    }

    private function namespaceFile(string $locale, string $namespace): string
    {
        $this->assertValidNamespace($namespace);

        return $this->localePath($locale).DIRECTORY_SEPARATOR.str_replace('/', DIRECTORY_SEPARATOR, $namespace).'.php';
    }

    private function assertValidNamespace(string $namespace): void
    {
        if (! $this->isValidNamespace($namespace)) {
            throw new \InvalidArgumentException('Invalid translation namespace.');
        }
    }

    private function isValidNamespace(string $namespace): bool
    {
        return preg_match('#^(pages/)?'.self::NAMESPACE_NAME_PATTERN.'$#', $namespace) === 1;
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, string>
     */
    private function flatten(array $data, string $prefix = ''): array
    {
        $result = [];
        foreach ($data as $key => $value) {
            $fullKey = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $result += $this->flatten($value, $fullKey);
            } elseif (is_scalar($value) || $value === null) {
                $result[$fullKey] = (string) $value;
            }
        }

        return $result;
    }

    /**
     * @param  array<string, string>  $flat
     * @return array<string, mixed>
     */
    private function unflatten(array $flat): array
    {
        $result = [];
        foreach ($flat as $key => $value) {
            $segments = explode('.', (string) $key);
            $cursor = &$result;
            foreach ($segments as $index => $segment) {
                if ($index === count($segments) - 1) {
                    $cursor[$segment] = $value;
                    break;
                }

                if (! isset($cursor[$segment]) || ! is_array($cursor[$segment])) {
                    $cursor[$segment] = [];
                }
                $cursor = &$cursor[$segment];
            }
            unset($cursor);
        }

        return $result;
    }
}
