<?php

namespace Tests\Feature;

use App\Services\LocaleResolver;
use App\Support\Marketing\LocaleNavigation;
use Illuminate\Http\Request;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingLocaleNavigationTest extends TestCase
{
    #[Test]
    public function every_public_page_links_directly_to_all_supported_locales(): void
    {
        $resolver = app(LocaleResolver::class);
        $routes = app('router')->getRoutes();
        foreach ($routes as $route) {
            $name = (string) $route->getName();
            if (! str_ends_with($name, '.localized') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (! preg_match('/^(home|pricing|plans|privacy|terms|acceptable-use|contact|customers|resources|features|solutions)(\.|$)/', $name)) {
                continue;
            }
            $request = Request::create(route($name, ['locale' => 'en'], false).'?currency=EUR&utm_source=share&locale=de');
            $matched = $routes->match($request);
            $request->setRouteResolver(fn () => $matched);
            $links = LocaleNavigation::urls($request, $resolver);
            $this->assertSame($resolver->supportedLocales(), array_keys($links));
            foreach ($links as $locale => $href) {
                $target = $routes->match(Request::create($href));
                $this->assertSame($name, $target->getName(), $href);
                $this->assertSame($resolver->toUrlSegment($locale), $target->parameter('locale'), $href);
                parse_str((string) parse_url($href, PHP_URL_QUERY), $query);
                $this->assertSame(['currency' => 'EUR', 'utm_source' => 'share'], $query);
                $this->assertStringStartsWith('/', $href);
                $this->assertFalse(str_starts_with($href, '//'));
            }
        }
    }

    #[Test]
    public function unprefixed_feature_and_solution_routes_gain_the_selected_locale(): void
    {
        $resolver = app(LocaleResolver::class);
        foreach (['/features/multi-location', '/solutions', '/pricing', '/resources', '/'] as $path) {
            $request = Request::create($path);
            $route = app('router')->getRoutes()->match($request);
            $request->setRouteResolver(fn () => $route);
            $links = LocaleNavigation::urls($request, $resolver);
            $this->assertSame('/pt-br'.($path === '/' ? '' : $path), $links['pt_BR']);
            $this->assertSame('/zh-tw'.($path === '/' ? '' : $path), $links['zh_TW']);
        }
    }

    #[Test]
    public function the_marketing_selector_is_navigation_and_offers_no_script_links(): void
    {
        $request = Request::create('/en/features/multi-location');
        $route = app('router')->getRoutes()->match($request);
        $request->setRouteResolver(fn () => $route);
        app()->instance('request', $request);
        app()->setLocale('en');
        $html = view('marketing.partials.language-switcher', ['switcherId' => 'test-language'])->render();
        $this->assertStringNotContainsString('<form', $html);
        $this->assertStringNotContainsString('_token', $html);
        $this->assertStringContainsString('data-language-navigation', $html);
        $this->assertStringContainsString('data-locale-url="/ja/features/multi-location"', $html);
        $this->assertStringContainsString('<noscript>', $html);
        $this->assertStringContainsString('href="/zh-cn/features/multi-location"', $html);
    }
}
