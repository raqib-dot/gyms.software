<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenantHost;
use App\Models\Gym;
use App\Services\LocaleResolver;
use App\Support\TenantHostContext;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Request;
use Tests\TestCase;

class SitemapIndexTest extends TestCase
{
    private const SECTIONS = ['pages', 'features', 'solutions', 'resources', 'blog'];

    protected function setUp(): void
    {
        parent::setUp();
        config(['cluster.node_role' => 'admin', 'cluster.admin_url' => config('app.url')]);
        $this->withoutMiddleware(ResolveTenantHost::class);
        $this->app->instance(TenantHostContext::class, TenantHostContext::master('localhost'));
    }

    public function test_index_links_to_all_section_sitemaps(): void
    {
        $xml = $this->sitemap('/sitemap.xml');
        $this->assertSame(
            array_map(fn ($section) => url('/sitemap-'.$section.'.xml'), self::SECTIONS),
            $this->values($xml, '/s:sitemapindex/s:sitemap/s:loc'),
        );
        $this->assertSame(0, $xml->query('//s:url')->length);
    }

    public function test_sections_cover_every_public_canonical_page_once_in_every_language(): void
    {
        $resolver = app(LocaleResolver::class);
        $locations = [];
        foreach (self::SECTIONS as $section) {
            $sectionLocations = $this->values($this->sitemap('/sitemap-'.$section.'.xml'), '/s:urlset/s:url/s:loc');
            $this->assertNotEmpty($sectionLocations);
            $locations = array_merge($locations, $sectionLocations);
        }
        $this->assertCount(count(array_unique($locations)), $locations);

        // Derive expected coverage independently from the registered public routes.
        $expected = [];
        foreach (app('router')->getRoutes() as $route) {
            $name = $route->getName();
            if (! is_string($name) || ! str_ends_with($name, '.localized') || ! in_array('GET', $route->methods(), true)) {
                continue;
            }
            if (in_array($name, ['plans.localized', 'resources.downloads.localized'], true)) {
                continue;
            }
            if (! in_array($name, ['home.localized', 'contact.localized'], true)
                && ! in_array('route.surface:master', $route->gatherMiddleware(), true)) {
                continue;
            }
            foreach ($resolver->supportedLocales() as $locale) {
                $expected[] = route($name, ['locale' => $resolver->toUrlSegment($locale)]);
            }
        }
        $this->assertEqualsCanonicalizing($expected, $locations);
        foreach (['/login', '/register', '/admin', '/dashboard', '/kiosk', '/downloads', '/checkout', '/plans'] as $excluded) {
            $this->assertStringNotContainsString($excluded, implode("\n", $locations));
        }
    }

    public function test_every_page_has_reciprocal_hreflang_and_a_supported_default(): void
    {
        $resolver = app(LocaleResolver::class);
        foreach (self::SECTIONS as $section) {
            $xml = $this->sitemap('/sitemap-'.$section.'.xml');
            $alternatesByLocation = [];
            foreach ($xml->query('/s:urlset/s:url') as $entry) {
                $location = $xml->evaluate('string(s:loc)', $entry);
                $route = app('router')->getRoutes()->match(Request::create($location));
                $expected = [];
                foreach ($resolver->supportedLocales() as $locale) {
                    $expected[$resolver->toHreflang($locale)] = route($route->getName(), ['locale' => $resolver->toUrlSegment($locale)]);
                }
                $expected['x-default'] = route($route->getName(), ['locale' => 'en']);
                $alternates = [];
                foreach ($xml->query('x:link', $entry) as $link) {
                    $this->assertSame('alternate', $link->getAttribute('rel'));
                    $language = $link->getAttribute('hreflang');
                    $this->assertArrayNotHasKey($language, $alternates);
                    $alternates[$language] = $link->getAttribute('href');
                }
                $this->assertSame($expected, $alternates);
                $this->assertContains($location, $alternates);
                $alternatesByLocation[$location] = $alternates;
            }
            foreach ($alternatesByLocation as $alternates) {
                foreach ($alternates as $alternate) {
                    $this->assertArrayHasKey($alternate, $alternatesByLocation);
                    $this->assertSame($alternates, $alternatesByLocation[$alternate]);
                }
            }
        }
    }

    public function test_content_is_stable_across_dates_and_visitor_languages(): void
    {
        $before = $this->get('/sitemap-pages.xml')->assertOk()->getContent();
        $this->travel(2)->days();
        try {
            $after = $this->withHeaders(['Accept-Language' => 'fr'])->get('/sitemap-pages.xml?locale=fr')->assertOk()->getContent();
            $this->assertSame($before, $after);
            $this->assertStringNotContainsString('<lastmod>', $after);
        } finally {
            $this->travelBack();
        }
    }

    public function test_x_default_uses_the_configured_supported_fallback(): void
    {
        foreach (['fr' => 'fr', 'invalid-locale' => 'en'] as $configured => $expected) {
            config(['localization.fallback_locale' => $configured]);
            $xml = $this->sitemap('/sitemap-pages.xml');
            $this->assertSame(
                route('home.localized', ['locale' => $expected]),
                $xml->evaluate('string(/s:urlset/s:url[1]/x:link[@hreflang="x-default"]/@href)'),
            );
        }
    }

    public function test_unknown_sections_and_client_node_sitemaps_return_404(): void
    {
        $this->get('/sitemap-admin.xml')->assertNotFound();
        config(['cluster.node_role' => 'client']);
        foreach ($this->paths() as $path) {
            $this->get($path)->assertNotFound();
        }
    }

    public function test_tenant_and_unknown_hosts_cannot_publish_platform_sitemaps(): void
    {
        foreach ([TenantHostContext::tenant('tenant.test', new Gym, 'tenant.test'), TenantHostContext::unknown('unknown.test')] as $context) {
            $this->app->instance(TenantHostContext::class, $context);
            foreach ($this->paths() as $path) {
                $this->get($path)->assertNotFound();
            }
        }
    }

    private function paths(): array
    {
        return array_merge(['/sitemap.xml'], array_map(fn ($section) => '/sitemap-'.$section.'.xml', self::SECTIONS));
    }

    private function sitemap(string $path): DOMXPath
    {
        $response = $this->get($path)->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $this->assertStringStartsWith('<?xml version="1.0" encoding="UTF-8"?>', $response->getContent());
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($response->getContent()));
        $xml = new DOMXPath($document);
        $xml->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->registerNamespace('x', 'http://www.w3.org/1999/xhtml');

        return $xml;
    }

    private function values(DOMXPath $xml, string $query): array
    {
        return array_map(fn ($node) => $node->textContent, iterator_to_array($xml->query($query)));
    }
}
