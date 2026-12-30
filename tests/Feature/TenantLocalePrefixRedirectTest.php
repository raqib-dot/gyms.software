<?php

namespace Tests\Feature;

use App\Models\Gym;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * A bare tenant address answers with a redirect to a locale-prefixed page, and
 * which locale that is depends on the visitor. These pin it as a temporary
 * redirect no cache may keep: a browser that filed it as permanent would keep
 * sending itself to one language without ever asking again.
 */
class TenantLocalePrefixRedirectTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gym.software',
            'cluster.admin_url' => 'https://gym.software',
            'cluster.cloudflare.base_domain' => 'gym.software',
            'cluster.node_role' => 'client',
        ]);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
        ]);
    }

    public function test_tenant_root_redirects_temporarily_and_forbids_caching(): void
    {
        $response = $this->get('http://flexfitness.gym.software/');

        $response->assertStatus(302);
        $response->assertRedirect('http://flexfitness.gym.software/en');

        $this->assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
        $this->assertStringContainsString('Accept-Language', (string) $response->headers->get('Vary'));
    }

    public function test_tenant_public_pages_redirect_temporarily_too(): void
    {
        $response = $this->get('http://flexfitness.gym.software/classes');

        $response->assertStatus(302);
        $response->assertRedirect('http://flexfitness.gym.software/en/classes');
    }

    public function test_the_redirect_target_follows_the_language_the_visitor_asks_for(): void
    {
        $response = $this->get('http://flexfitness.gym.software/?locale=fr');

        $response->assertStatus(302);
        $response->assertRedirect('http://flexfitness.gym.software/fr?locale=fr');
    }
}
