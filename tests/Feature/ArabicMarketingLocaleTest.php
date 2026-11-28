<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use App\Support\Marketing\LocaleNavigation;
use Illuminate\Http\Request;
use Tests\TestCase;

class ArabicMarketingLocaleTest extends TestCase
{
    public function test_arabic_is_a_builtin_locale_and_regional_tags_resolve_to_it(): void
    {
        $config = require config_path('localization.php');
        $this->assertContains('ar', $config['supported_locales']);
        $this->assertSame('العربية', $config['locale_labels']['ar']);
        $this->assertSame('ar', app(LocaleResolver::class)->normalizeToSupported('ar-SA'));
    }

    public function test_arabic_language_links_preserve_the_current_resource_page(): void
    {
        $request = Request::create('/fr/resources/blog/uk-fitness-market-2026?currency=EUR');
        $routes = app('router')->getRoutes();
        $matched = $routes->match($request);
        $request->setRouteResolver(fn () => $matched);
        $links = LocaleNavigation::urls($request, app(LocaleResolver::class));
        $this->assertArrayHasKey('ar', $links);
        $this->assertSame('/ar/resources/blog/uk-fitness-market-2026?currency=EUR', $links['ar']);
        $this->assertSame($matched->getName(), $routes->match(Request::create($links['ar']))->getName());
    }

    public function test_homepage_receives_its_translated_react_dictionary(): void
    {
        $request = Request::create('/fr');
        $request->setRouteResolver(fn () => app('router')->getRoutes()->match(Request::create('/fr')));
        app()->instance('request', $request);
        app()->setLocale('fr');
        app('translator')->addLines(['home-page.text' => ['Everything in one system' => 'Tout dans un seul système']], 'fr');
        $html = view('marketing.partials.ui-translations')->render();
        preg_match('/<script[^>]+>(.*?)<\/script>/s', $html, $match);
        $catalog = json_decode($match[1], true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame('Tout dans un seul système', $catalog['Everything in one system'] ?? null);
        $this->assertArrayHasKey('All rights reserved.', $catalog);
    }
}
