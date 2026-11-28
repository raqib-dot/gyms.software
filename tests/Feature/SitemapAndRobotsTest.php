<?php

namespace Tests\Feature;

use App\Http\Middleware\ResolveTenantHost;
use App\Support\TenantHostContext;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SitemapAndRobotsTest extends TestCase
{
    #[Test]
    public function sitemap_xml_lists_public_indexable_pages_on_admin_node(): void
    {
        config(['cluster.node_role' => 'admin', 'cluster.admin_url' => config('app.url')]);
        $this->withoutMiddleware(ResolveTenantHost::class);
        $this->app->instance(TenantHostContext::class, TenantHostContext::master('localhost'));

        $baseUrl = rtrim((string) config('app.url', 'http://localhost'), '/');

        $response = $this->get('/sitemap-pages.xml');

        $response->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));
        $response->assertSee('<?xml version="1.0" encoding="UTF-8"?>', false);
        $response->assertSee('<urlset xmlns="http://www.sitemaps.org/schemas/sitemap/0.9"', false);
        $response->assertSee('<loc>' . $baseUrl . '/en</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/privacy</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/terms</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/acceptable-use</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/contact</loc>', false);
        $response = $this->get('/sitemap-resources.xml')->assertOk();
        $response->assertSee('<loc>' . $baseUrl . '/en/resources</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/help-center</loc>', false);
        $response->assertDontSee('/resources/downloads</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/about</loc>', false);
        $response = $this->get('/sitemap-blog.xml')->assertOk();
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/blog</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/blog/uk-fitness-market-2026</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/blog/member-retention-benchmark-2026</loc>', false);
        $response->assertSee('<loc>' . $baseUrl . '/en/resources/blog/uk-gym-membership-prices-2026</loc>', false);
    }

    #[Test]
    public function sitemap_xml_is_not_exposed_from_client_nodes(): void
    {
        config(['cluster.node_role' => 'client']);

        $this->get('/sitemap.xml')->assertNotFound();
    }

    #[Test]
    public function robots_file_contains_disallow_rules_and_sitemap_reference(): void
    {
        $robots = file_get_contents(public_path('robots.txt'));

        $this->assertNotFalse($robots);
        $this->assertStringContainsString('User-agent: *', $robots);
        $this->assertStringContainsString('Disallow: /admin/', $robots);
        $this->assertStringContainsString('Disallow: /dashboard', $robots);
        $this->assertStringContainsString('Disallow: /settings/', $robots);
        $this->assertStringContainsString('Disallow: /kiosk/', $robots);
        $this->assertStringContainsString('Sitemap: https://gyms.software/sitemap.xml', $robots);
    }
}
