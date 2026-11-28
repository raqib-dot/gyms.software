<?php

namespace App\Support;

use App\Models\Gym;
use App\Models\Setting;
use Illuminate\Http\Request;
use Illuminate\Routing\Route;

/**
 * Decides whether a page gets a Google Analytics tag, and which measurement ID
 * that tag reports to.
 *
 * There are two tags. The platform tag (Software Admin → Integrations) loads
 * on every public marketing page of the master host, plus home, contact and
 * sign-up. A gym's own tag (Settings → Integrations) loads on that gym's
 * public website, membership checkout included. Dashboards, sign-in pages,
 * the member portal, kiosks and the website editor preview get neither tag.
 *
 * Scoped per request: the tag component records that it rendered, and
 * SetSecurityHeaders then allows Google's hosts in that response's CSP only.
 */
final class GoogleAnalyticsTag
{
    public const PLATFORM_ENABLED_SETTING = 'services.google_analytics.enabled';

    public const PLATFORM_MEASUREMENT_ID_SETTING = 'services.google_analytics.measurement_id';

    public const GYM_MEASUREMENT_ID_SETTING = 'integrations.google_analytics.measurement_id';

    /**
     * Validation rule for a GA4 measurement ID. Saved IDs are upper-cased, so
     * the rule accepts either case.
     */
    public const MEASUREMENT_ID_RULE = '/^G-[A-Z0-9]{4,20}$/i';

    /**
     * Hosts from Google's CSP guide for Google Analytics 4.
     */
    public const SCRIPT_SOURCES = [
        'https://www.googletagmanager.com',
    ];

    public const CONNECT_SOURCES = [
        'https://*.google-analytics.com',
        'https://*.analytics.google.com',
        'https://www.googletagmanager.com',
        'https://*.g.doubleclick.net',
        'https://*.google.com',
        'https://pagead2.googlesyndication.com',
    ];

    public const FRAME_SOURCES = [
        'https://www.googletagmanager.com',
    ];

    /**
     * Every public marketing page is registered with this middleware, so a new
     * page gets the platform tag without being listed here.
     */
    private const MARKETING_SURFACE_MIDDLEWARE = 'route.surface:master';

    /**
     * Master-host pages without that middleware that still carry the platform
     * tag: home and contact are shared with gym websites, and sign-up sits in
     * the guest auth routes.
     */
    private const PLATFORM_EXTRA_ROUTES = [
        'home.localized',
        'contact.localized',
        'register',
    ];

    /**
     * Sign-in pages that also use the master-surface middleware. They stay
     * untagged like the rest of the app's auth pages.
     */
    private const PLATFORM_EXCLUDED_ROUTES = [
        'admin.login',
        'gym.login.host',
    ];

    /**
     * Tenant-host pages that carry the gym's tag.
     */
    private const GYM_WEBSITE_ROUTES = [
        'home',
        'home.localized',
        'contact',
        'contact.localized',
        'tenant.website.*',
    ];

    private bool $rendered = false;

    public static function normalizeMeasurementId(mixed $value): string
    {
        return is_string($value) ? strtoupper(trim($value)) : '';
    }

    public static function isValidMeasurementId(string $value): bool
    {
        return preg_match(self::MEASUREMENT_ID_RULE, $value) === 1;
    }

    /**
     * The platform tag's saved state, for settings forms.
     *
     * @return array{enabled: bool, measurement_id: string}
     */
    public static function platformSettings(): array
    {
        try {
            $enabled = Setting::get(self::PLATFORM_ENABLED_SETTING, config('services.google_analytics.enabled', false));
            $measurementId = Setting::get(self::PLATFORM_MEASUREMENT_ID_SETTING, config('services.google_analytics.measurement_id', ''));
        } catch (\Throwable) {
            // No settings table yet (fresh install): the tag stays off.
            return ['enabled' => false, 'measurement_id' => ''];
        }

        return [
            'enabled' => filter_var($enabled, FILTER_VALIDATE_BOOLEAN),
            'measurement_id' => self::normalizeMeasurementId($measurementId),
        ];
    }

    /**
     * The platform measurement ID when the tag is switched on and the saved
     * ID is valid.
     */
    public static function platformMeasurementId(): ?string
    {
        $settings = self::platformSettings();

        if (! $settings['enabled'] || ! self::isValidMeasurementId($settings['measurement_id'])) {
            return null;
        }

        return $settings['measurement_id'];
    }

    /**
     * The gym's saved measurement ID, or '' when it has none.
     */
    public static function gymSavedMeasurementId(Gym $gym): string
    {
        return self::normalizeMeasurementId($gym->getSetting(self::GYM_MEASUREMENT_ID_SETTING, ''));
    }

    public static function gymMeasurementId(Gym $gym): ?string
    {
        $measurementId = self::gymSavedMeasurementId($gym);

        return self::isValidMeasurementId($measurementId) ? $measurementId : null;
    }

    /**
     * The measurement ID for this request's page, or null when the page gets
     * no tag.
     */
    public function measurementIdForRequest(Request $request): ?string
    {
        if (! app()->bound(TenantHostContext::class)) {
            return null;
        }

        $hostContext = app(TenantHostContext::class);
        if (! $hostContext instanceof TenantHostContext) {
            return null;
        }

        if ($hostContext->isMasterHost()) {
            return $this->isPublicMarketingPage($request) ? self::platformMeasurementId() : null;
        }

        if ($hostContext->isTenantHost()) {
            return $request->routeIs(...self::GYM_WEBSITE_ROUTES) ? self::gymMeasurementId($hostContext->gym) : null;
        }

        return null;
    }

    private function isPublicMarketingPage(Request $request): bool
    {
        $route = $request->route();
        if (! $route instanceof Route) {
            return false;
        }

        if ($request->routeIs(...self::PLATFORM_EXTRA_ROUTES)) {
            return true;
        }

        return ! $request->routeIs(...self::PLATFORM_EXCLUDED_ROUTES)
            && in_array(self::MARKETING_SURFACE_MIDDLEWARE, $route->gatherMiddleware(), true);
    }

    public function markRendered(): void
    {
        $this->rendered = true;
    }

    public function wasRendered(): bool
    {
        return $this->rendered;
    }

    public function forgetRendered(): void
    {
        $this->rendered = false;
    }
}
