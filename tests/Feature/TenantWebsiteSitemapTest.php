<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\Setting;
use App\Services\LocaleResolver;
use DOMDocument;
use DOMXPath;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantWebsiteSitemapTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_a_gym_host_lists_its_own_visible_website_pages_in_every_language(): void
    {
        // Gym websites live on client nodes, where the platform sitemap is a 404.
        Setting::set('cluster.runtime_role', 'client');

        $gym = $this->createWebsiteGym('published', [
            'contact' => ['enabled' => false],
        ]);
        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->get('http://ironshift.gyms.software/sitemap.xml')->assertOk();
        $this->assertStringStartsWith('application/xml', (string) $response->headers->get('Content-Type'));

        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($response->getContent()));
        $xml = new DOMXPath($document);
        $xml->registerNamespace('s', 'http://www.sitemaps.org/schemas/sitemap/0.9');
        $xml->registerNamespace('x', 'http://www.w3.org/1999/xhtml');

        $locations = array_map(
            fn ($node) => $node->textContent,
            iterator_to_array($xml->query('/s:urlset/s:url/s:loc')),
        );

        // Home, facilities and memberships are on show. This gym has no
        // classes and its owner switched the contact page off, so both 404.
        $expected = [];
        foreach (app(LocaleResolver::class)->supportedLocaleSegments() as $segment) {
            $expected[] = 'http://ironshift.gyms.software/'.$segment;
            $expected[] = 'http://ironshift.gyms.software/'.$segment.'/facilities';
            $expected[] = 'http://ironshift.gyms.software/'.$segment.'/memberships';
        }
        $this->assertEqualsCanonicalizing($expected, $locations);

        $this->assertSame(
            'http://ironshift.gyms.software/en/memberships',
            $xml->evaluate('string(/s:urlset/s:url[s:loc="http://ironshift.gyms.software/fr/memberships"]/x:link[@hreflang="x-default"]/@href)'),
        );

        foreach (['/en', '/en/facilities', '/en/memberships'] as $listed) {
            $this->get('http://ironshift.gyms.software'.$listed)->assertOk();
        }
        foreach (['/en/classes', '/en/contact'] as $leftOut) {
            $this->get('http://ironshift.gyms.software'.$leftOut)->assertNotFound();
        }
    }

    public function test_a_gym_host_without_a_published_website_has_no_sitemap(): void
    {
        $this->createWebsiteGym('draft');

        $this->get('http://ironshift.gyms.software/sitemap.xml')->assertNotFound();
    }

    public function test_a_gym_host_never_serves_the_platform_sitemaps(): void
    {
        $this->createWebsiteGym('published');

        $this->get('http://ironshift.gyms.software/sitemap.xml')
            ->assertOk()
            ->assertDontSee('sitemapindex', false)
            ->assertDontSee('/pricing', false);
        $this->get('http://ironshift.gyms.software/sitemap-pages.xml')->assertNotFound();
    }

    /**
     * @param  array<string, array<string, bool>>  $pages
     */
    private function createWebsiteGym(string $status, array $pages = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'website-sitemap-'.str()->lower((string) str()->uuid()),
            'name' => 'Website Sitemap',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => 'ironshift',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Iron Shift Athletics',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => $status,
                    'template_key' => 'strength',
                    'pages' => $pages,
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }
}
