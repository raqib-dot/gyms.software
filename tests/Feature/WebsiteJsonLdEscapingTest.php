<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

/**
 * The gym website puts the owner's gym name, address, phone and email into a
 * JSON-LD script tag. A name holding </script> used to close that tag and add
 * a script that ran for every visitor, signed-in members and staff included.
 */
class WebsiteJsonLdEscapingTest extends TestCase
{
    use RefreshDatabase;

    private const BREAKOUT = 'Iron Paradise</script><script src="https://cdn.jsdelivr.net/npm/evil-package/x.js"></script>';

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    public function test_gym_name_and_address_cannot_close_the_json_ld_script_tag(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'website-jsonld-'.str()->lower((string) str()->uuid()),
            'name' => 'Website',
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

        Gym::factory()->create([
            'subdomain' => 'jsonldgym',
            'custom_domain' => null,
            'is_active' => true,
            'name' => self::BREAKOUT,
            'address_line_1' => '1 High Street</script><script>alert(1)</script>',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $response = $this->followingRedirects()
            ->get('http://jsonldgym.gyms.software/')
            ->assertOk();

        $html = (string) $response->getContent();

        $this->assertStringNotContainsString('</script><script src="https://cdn.jsdelivr.net/npm/evil-package', $html);
        $this->assertStringNotContainsString('<script>alert(1)</script>', $html);

        $schemas = $this->jsonLdSchemas($html);
        $this->assertCount(1, $schemas);
        $this->assertSame(self::BREAKOUT, $schemas[0]['name'] ?? null);
        $this->assertSame('HealthClub', $schemas[0]['@type'] ?? null);

        foreach ($this->scriptSources($html) as $src) {
            $this->assertStringNotContainsString('evil-package', $src);
        }

        // Even if some other HTML injection turns up later, the policy must
        // not let it load an arbitrary package from a public CDN.
        $scriptSrc = $this->scriptSrcDirective((string) $response->headers->get('Content-Security-Policy'));
        $this->assertNotContains('https://cdn.jsdelivr.net', $scriptSrc);
        $this->assertNotContains('https://unpkg.com', $scriptSrc);
        foreach ($scriptSrc as $source) {
            if (str_starts_with($source, 'https://cdn.jsdelivr.net')) {
                $this->assertMatchesRegularExpression('#^https://cdn\.jsdelivr\.net/npm/[^\s]+[^/]$#', $source);
            }
        }
    }

    public function test_seo_meta_escapes_markup_in_every_json_ld_entry(): void
    {
        $html = Blade::render('<x-seo-meta title="Test" :json-ld="$schemas" />', [
            'schemas' => [
                ['@type' => 'Thing', 'name' => '</script><!--<script>'],
                ['@type' => 'Thing', 'url' => 'https://example.com/a/b', 'name' => 'Café & Co'],
            ],
        ]);

        $this->assertStringNotContainsString('</script><!--', $html);

        $schemas = $this->jsonLdSchemas($html);
        $this->assertCount(2, $schemas);
        $this->assertSame('</script><!--<script>', $schemas[0]['name']);
        // Slashes and accented letters stay readable for search engines.
        $this->assertStringContainsString('"https://example.com/a/b"', $html);
        $this->assertStringContainsString('Café', $html);
        $this->assertSame('Café & Co', $schemas[1]['name']);
    }

    /**
     * @return list<array<string, mixed>>
     */
    private function jsonLdSchemas(string $html): array
    {
        preg_match_all('#<script\b[^>]*type="application/ld\+json"[^>]*>(.*?)</script>#is', $html, $matches);

        return array_map(function (string $json): array {
            $decoded = json_decode($json, true);
            $this->assertIsArray($decoded, 'JSON-LD must stay valid JSON.');

            return $decoded;
        }, $matches[1]);
    }

    /**
     * @return list<string>
     */
    private function scriptSources(string $html): array
    {
        $document = new \DOMDocument;
        @$document->loadHTML($html);

        $sources = [];
        foreach ($document->getElementsByTagName('script') as $script) {
            $sources[] = $script->getAttribute('src');
        }

        return $sources;
    }

    /**
     * @return list<string>
     */
    private function scriptSrcDirective(string $policy): array
    {
        foreach (explode(';', $policy) as $directive) {
            $parts = preg_split('/\s+/', trim($directive)) ?: [];
            if (($parts[0] ?? '') === 'script-src') {
                return array_slice($parts, 1);
            }
        }

        $this->fail('Missing script-src directive.');
    }
}
