<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\Setting;
use App\Support\ClientIp;
use App\Support\TenantHostContext;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Schema;

class LocaleResolver
{
    /**
     * @var array<int, string>
     */
    private const LOCALE_AS_DATA_ROUTES = ['admin.settings.localization.*'];

    private ?bool $settingsTableAvailable = null;

    public function resolve(Request $request): string
    {
        return $this->resolveWithSource($request)['locale'];
    }

    /**
     * Resolve the locale and report where it came from, plus whether the
     * resolution should be written back to the session/cookie.
     *
     * Persistence is reserved for an explicit chooser action (`?locale=`),
     * because everything else is either stored already (session, cookie,
     * account preference), carried by the URL itself (locale prefix), or an
     * automatic guess (gym default, IP country, Accept-Language, fallback).
     * Persisting a guess would lock the visitor into it forever and break
     * geo/language detection on every later visit; persisting the route
     * prefix would do the same one request later, since the geo redirect
     * lands the visitor on a prefixed URL. The language switcher and the
     * profile page persist their own explicit choices directly.
     *
     * @return array{locale: string, source: string, persist: bool}
     */
    public function resolveWithSource(Request $request): array
    {
        $supportedLocales = $this->supportedLocales();
        $fallback = $this->fallbackLocale();

        $routeLocale = $this->normalizeToSupported(
            $request->route('locale')
        );
        if ($routeLocale !== null) {
            return ['locale' => $routeLocale, 'source' => 'route', 'persist' => false];
        }

        // Only the query string counts. A `locale` field in a form or JSON
        // body is data (a gym's locale on its settings form, the language
        // being edited in the translation editor); the language switcher
        // posts to LocaleController, which stores the choice itself.
        $explicitQueryKey = (string) config('localization.explicit_query_key', 'locale');
        $explicit = $this->localeParameterIsData($request)
            ? null
            : $this->normalizeToSupported($request->query($explicitQueryKey));
        if ($explicit !== null) {
            // A background fetch is not the visitor picking a language, so it
            // gets the locale for this one response but it is not remembered.
            return ['locale' => $explicit, 'source' => 'query', 'persist' => ! $request->expectsJson()];
        }

        $sessionLocale = $request->hasSession()
            ? $this->normalizeToSupported($request->session()->get($this->sessionKey()))
            : null;
        if ($sessionLocale !== null) {
            return ['locale' => $sessionLocale, 'source' => 'session', 'persist' => false];
        }

        $cookieLocale = $this->normalizeToSupported($request->cookie($this->cookieKey()));
        if ($cookieLocale !== null) {
            return ['locale' => $cookieLocale, 'source' => 'cookie', 'persist' => false];
        }

        $userLocale = $this->resolveUserLocale($request);
        if ($userLocale !== null) {
            return ['locale' => $userLocale, 'source' => 'user', 'persist' => false];
        }

        $gymLocale = $this->resolveGymLocale($request);
        if ($gymLocale !== null) {
            return ['locale' => $gymLocale, 'source' => 'gym', 'persist' => false];
        }

        $countryMapped = $this->resolveCountryMappedLocale($request);
        if ($countryMapped !== null) {
            return ['locale' => $countryMapped, 'source' => 'country', 'persist' => false];
        }

        $acceptLanguage = $this->resolveAcceptLanguageLocale($request);
        if ($acceptLanguage !== null) {
            return ['locale' => $acceptLanguage, 'source' => 'accept_language', 'persist' => false];
        }

        if (in_array($fallback, $supportedLocales, true)) {
            return ['locale' => $fallback, 'source' => 'fallback', 'persist' => false];
        }

        return ['locale' => $supportedLocales[0] ?? 'en', 'source' => 'fallback', 'persist' => false];
    }

    /**
     * Routes whose `?locale=` names the language being worked on, not the
     * language the user wants to read. The admin translation editor loads
     * and exports other languages this way; treating that as a switch put
     * the admin's own UI into that language for good.
     */
    private function localeParameterIsData(Request $request): bool
    {
        return $request->route() !== null
            && $request->routeIs(...self::LOCALE_AS_DATA_ROUTES);
    }

    public function normalizeToSupported(mixed $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $candidate = $this->normalizeLocaleFormat($value);
        if ($candidate === null) {
            return null;
        }

        $supported = $this->supportedLocales();
        if (in_array($candidate, $supported, true)) {
            return $candidate;
        }

        if (str_contains($candidate, '_')) {
            $base = explode('_', $candidate, 2)[0];
            if (in_array($base, $supported, true)) {
                return $base;
            }
        }

        $languageMap = config('localization.language_locale_map', []);
        $language = explode('_', $candidate, 2)[0];
        $mapped = is_array($languageMap) && isset($languageMap[$language]) ? $languageMap[$language] : null;
        if (is_string($mapped)) {
            $mappedLocale = $this->normalizeLocaleFormat($mapped);
            if ($mappedLocale !== null && in_array($mappedLocale, $supported, true)) {
                return $mappedLocale;
            }
        }

        return null;
    }

    public function sessionKey(): string
    {
        return (string) config('localization.session_key', 'app_locale');
    }

    public function cookieKey(): string
    {
        return (string) config('localization.cookie_key', 'app_locale');
    }

    public function toUrlSegment(string $locale): string
    {
        $normalized = $this->normalizeToSupported($locale) ?? $this->fallbackLocale();

        return strtolower(str_replace('_', '-', $normalized));
    }

    public function toHreflang(string $locale): string
    {
        $normalized = $this->normalizeToSupported($locale) ?? $this->fallbackLocale();

        return str_replace('_', '-', $normalized);
    }

    /**
     * @return array<int, string>
     */
    public function supportedLocaleSegments(): array
    {
        return array_values(array_unique(array_map(
            fn (string $locale): string => $this->toUrlSegment($locale),
            $this->supportedLocales()
        )));
    }

    private function fallbackLocale(): string
    {
        return (string) config('localization.fallback_locale', 'en');
    }

    /**
     * @return array<int, string>
     */
    public function supportedLocales(): array
    {
        $configured = config('localization.supported_locales', ['en']);
        if (!is_array($configured)) {
            return ['en'];
        }

        $supported = [];

        foreach ($configured as $locale) {
            if (!is_string($locale)) {
                continue;
            }

            $normalized = $this->normalizeLocaleFormat($locale);
            if ($normalized === null) {
                continue;
            }

            $supported[] = $normalized;
        }

        return array_values(array_unique($supported));
    }

    private function resolveUserLocale(Request $request): ?string
    {
        $user = $request->user();
        if (!($user instanceof Authenticatable)) {
            return null;
        }

        $preferredLanguage = data_get($user, 'preferred_language');

        return $this->normalizeToSupported($preferredLanguage);
    }

    private function resolveGymLocale(Request $request): ?string
    {
        $tenantHostContext = app()->bound(TenantHostContext::class)
            ? app(TenantHostContext::class)
            : null;

        if ($tenantHostContext instanceof TenantHostContext && $tenantHostContext->gym instanceof Gym) {
            $locale = $this->normalizeToSupported($tenantHostContext->gym->locale);
            if ($locale !== null) {
                return $locale;
            }
        }

        $user = $request->user();
        if ($user instanceof Authenticatable && isset($user->gym) && $user->gym instanceof Gym) {
            $locale = $this->normalizeToSupported($user->gym->locale);
            if ($locale !== null) {
                return $locale;
            }
        }

        if (app()->bound('current_gym_model')) {
            $gym = app('current_gym_model');
            if ($gym instanceof Gym) {
                return $this->normalizeToSupported($gym->locale);
            }
        }

        return null;
    }

    /**
     * The visitor's ISO-3166 country from the edge (Cloudflare CF-IPCountry),
     * only when the header can be trusted. Null when unknown or untrusted.
     */
    public function requestCountryCode(Request $request): ?string
    {
        $countryCode = strtoupper(trim((string) $request->header('CF-IPCountry', '')));
        if (!preg_match('/^[A-Z]{2}$/', $countryCode) || in_array($countryCode, ['XX', 'T1'], true)) {
            return null;
        }

        if (!$this->cloudflareHeadersAreTrusted($request)) {
            return null;
        }

        return $countryCode;
    }

    private function resolveCountryMappedLocale(Request $request): ?string
    {
        if (!$this->ipCountryDetectionEnabled()) {
            return null;
        }

        $countryCode = $this->requestCountryCode($request);
        if ($countryCode === null) {
            return null;
        }

        $map = $this->countryLocaleMap();
        if (!is_array($map) || !isset($map[$countryCode]) || !is_string($map[$countryCode])) {
            return null;
        }

        return $this->normalizeToSupported($map[$countryCode]);
    }

    private function resolveAcceptLanguageLocale(Request $request): ?string
    {
        if (!$this->acceptLanguageDetectionEnabled()) {
            return null;
        }

        foreach ($request->getLanguages() as $languageTag) {
            $resolved = $this->normalizeToSupported($languageTag);
            if ($resolved !== null) {
                return $resolved;
            }
        }

        return null;
    }

    private function normalizeLocaleFormat(string $locale): ?string
    {
        $value = trim($locale);
        if ($value === '') {
            return null;
        }

        $value = str_replace('-', '_', $value);
        $parts = explode('_', $value);
        if (count($parts) > 2) {
            $parts = [$parts[0], $parts[1]];
        }

        $language = strtolower(trim((string) ($parts[0] ?? '')));
        if ($language === '' || preg_match('/^[a-z]{2}$/', $language) !== 1) {
            return null;
        }

        $region = trim((string) ($parts[1] ?? ''));
        if ($region === '') {
            return $language;
        }

        $region = strtoupper($region);
        if (preg_match('/^[A-Z]{2}$/', $region) !== 1) {
            return null;
        }

        return $language . '_' . $region;
    }

    /**
     * CF-IPCountry is set by Cloudflare, so it counts only on a request that
     * Cloudflare relayed. A CF-Ray header proves nothing: anyone can send one.
     */
    private function cloudflareHeadersAreTrusted(Request $request): bool
    {
        return ClientIp::forRequest($request)->viaCloudflare();
    }

    private function ipCountryDetectionEnabled(): bool
    {
        return (bool) $this->runtimeSetting(
            'localization.ip_country.enabled',
            (bool) config('localization.ip_country.enabled', true)
        );
    }

    private function acceptLanguageDetectionEnabled(): bool
    {
        return (bool) $this->runtimeSetting(
            'localization.accept_language.enabled',
            (bool) config('localization.accept_language.enabled', true)
        );
    }

    /**
     * @return array<string, string>
     */
    private function countryLocaleMap(): array
    {
        $configured = $this->runtimeSetting(
            'localization.country_locale_map',
            config('localization.country_locale_map', [])
        );

        if (!is_array($configured)) {
            return [];
        }

        $map = [];

        foreach ($configured as $countryCode => $locale) {
            if (!is_string($countryCode) || !is_string($locale)) {
                continue;
            }

            $normalizedCountryCode = strtoupper(trim($countryCode));
            if (preg_match('/^[A-Z]{2}$/', $normalizedCountryCode) !== 1) {
                continue;
            }

            $normalizedLocale = $this->normalizeToSupported($locale);
            if ($normalizedLocale === null) {
                continue;
            }

            $map[$normalizedCountryCode] = $normalizedLocale;
        }

        return $map;
    }

    private function runtimeSetting(string $key, mixed $default = null): mixed
    {
        if (!$this->hasSettingsTable()) {
            return $default;
        }

        try {
            return Setting::get($key, $default);
        } catch (\Throwable) {
            return $default;
        }
    }

    private function hasSettingsTable(): bool
    {
        if ($this->settingsTableAvailable !== null) {
            return $this->settingsTableAvailable;
        }

        try {
            $this->settingsTableAvailable = Schema::hasTable('settings');
        } catch (\Throwable) {
            $this->settingsTableAvailable = false;
        }

        return $this->settingsTableAvailable;
    }
}
