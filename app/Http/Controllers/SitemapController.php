<?php

namespace App\Http\Controllers;

use App\Models\Gym;
use App\Services\ClusterContext;
use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use App\Support\Website\WebsiteTemplateRegistry;
use App\Support\Website\WebsiteViewModelBuilder;
use Illuminate\Http\Response;

class SitemapController extends Controller
{
    /** Gym website pages and the localized routes that serve them. */
    private const TENANT_PAGE_ROUTES = [
        'home' => 'home.localized',
        'facilities' => 'tenant.website.facilities.localized',
        'classes' => 'tenant.website.classes.localized',
        'memberships' => 'tenant.website.memberships.localized',
        'contact' => 'contact.localized',
    ];

    public function index(LocaleResolver $resolver): Response
    {
        $hostContext = app(TenantHostContext::class);

        // A gym's own host lists that gym's website pages, on any node.
        if ($hostContext->isTenantHost()) {
            return $this->tenantWebsite($hostContext->gym, $resolver);
        }

        // The platform sitemap belongs to the marketing site on the admin node.
        abort_unless($hostContext->isMasterHost() && app(ClusterContext::class)->isAdmin(), 404);

        $sitemaps = array_map(
            static fn (string $section): string => route('sitemap.section', ['section' => $section]),
            array_keys(config('sitemap.sections')),
        );

        return response()->view('sitemap.index', compact('sitemaps'))
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function section(string $section, LocaleResolver $resolver): Response
    {
        $routes = config('sitemap.sections')[$section] ?? null;
        abort_unless(is_array($routes), 404);

        return $this->urlSet($routes, $resolver);
    }

    /**
     * Lists the pages TenantWebsiteController serves for this gym: nothing
     * until the website is published, then home plus each visible page.
     */
    private function tenantWebsite(Gym $gym, LocaleResolver $resolver): Response
    {
        abort_unless(
            $gym->hasFeature('website')
                && strtolower((string) data_get($gym->settings, 'website.status', 'draft')) === 'published',
            404,
        );

        $template = app(WebsiteTemplateRegistry::class)
            ->resolve((string) data_get($gym->settings, 'website.template_key'));
        $website = app(WebsiteViewModelBuilder::class)->build($gym, $template);

        $routes = [];
        foreach (self::TENANT_PAGE_ROUTES as $page => $routeName) {
            if ($page === 'home' || (bool) data_get($website, "pages.{$page}.visible", false)) {
                $routes[] = $routeName;
            }
        }

        return $this->urlSet($routes, $resolver);
    }

    /**
     * @param  array<int, string>  $routes
     */
    private function urlSet(array $routes, LocaleResolver $resolver): Response
    {
        $locales = $resolver->supportedLocales();
        $fallback = $resolver->normalizeToSupported(config('localization.fallback_locale', 'en'))
            ?? ($locales[0] ?? 'en');
        $entries = [];

        foreach ($routes as $routeName) {
            $alternates = [];
            foreach ($locales as $locale) {
                $alternates[$resolver->toHreflang($locale)] = route($routeName, [
                    'locale' => $resolver->toUrlSegment($locale),
                ]);
            }

            $xDefault = route($routeName, ['locale' => $resolver->toUrlSegment($fallback)]);
            foreach ($alternates as $url) {
                $entries[$url] = [
                    'loc' => $url,
                    'alternates' => $alternates,
                    'x_default' => $xDefault,
                ];
            }
        }

        // There is no authoritative content timestamp for these static pages.
        // Omit lastmod instead of reporting the request or deployment date.
        return response()->view('sitemap.urls', compact('entries'))
            ->header('Content-Type', 'application/xml; charset=UTF-8');
    }
}
