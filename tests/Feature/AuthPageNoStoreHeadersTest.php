<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthPageNoStoreHeadersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    public function test_login_page_sets_no_store_cache_headers(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'headersgym',
        ]);

        $response = $this->get('https://' . $gym->subdomain . '.gyms.software/gym/login');

        $response->assertOk();
        $cacheControl = (string) $response->headers->get('Cache-Control', '');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $response->assertHeader('Pragma', 'no-cache');
    }

    public function test_cluster_login_page_sets_no_store_cache_headers(): void
    {
        $response = $this->get('https://gyms.software/auth/cluster/login?redirect_url=https://europe-1.gyms.software');

        $response->assertOk();
        $cacheControl = (string) $response->headers->get('Cache-Control', '');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $response->assertHeader('Pragma', 'no-cache');
    }

    public function test_admin_login_page_sets_no_store_cache_headers(): void
    {
        $response = $this->get('https://gyms.software/admin/login');

        $response->assertOk();
        $cacheControl = (string) $response->headers->get('Cache-Control', '');
        $this->assertStringContainsString('no-store', $cacheControl);
        $this->assertStringContainsString('no-cache', $cacheControl);
        $this->assertStringContainsString('must-revalidate', $cacheControl);
        $this->assertStringContainsString('max-age=0', $cacheControl);
        $response->assertHeader('Pragma', 'no-cache');
    }

    public function test_login_page_csp_allows_self_registered_origins_and_base_domain_wildcard(): void
    {
        ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token-1'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        ServerNode::create([
            'name' => 'US-1',
            'url' => 'https://us-1.gyms.software',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('test-token-2'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $response = $this->get('https://gyms.software/auth/cluster/login?redirect_url=https://europe-1.gyms.software');

        $response->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy', '');
        $this->assertStringContainsString("form-action 'self'", $csp);
        $this->assertStringContainsString('https://checkout.stripe.com', $csp);
        $this->assertStringContainsString('https://billing.stripe.com', $csp);
        $this->assertStringContainsString('https://pay-sandbox.gocardless.com', $csp);
        $this->assertStringContainsString('https://pay.gocardless.com', $csp);
        $this->assertStringContainsString('https://gyms.software', $csp);
        $this->assertStringContainsString('https://europe-1.gyms.software', $csp);
        $this->assertStringContainsString('https://us-1.gyms.software', $csp);
        $this->assertStringContainsString('https://*.gyms.software', $csp);
    }

    public function test_login_page_csp_allows_mailcast_script_and_frame_origins(): void
    {
        Setting::set('services.mailcast.base_url', 'https://mailcast.co/dashboard', 'string');

        $response = $this->get('https://gyms.software/admin/login');

        $response->assertOk();
        $csp = (string) $response->headers->get('Content-Security-Policy', '');
        $this->assertStringContainsString("script-src", $csp);
        $this->assertStringContainsString("frame-src", $csp);
        $this->assertStringContainsString('https://mailcast.co', $csp);
        $this->assertStringNotContainsString('https://mailcast.co/dashboard', $csp);
    }

    public function test_www_login_host_redirects_to_non_www_canonical_host(): void
    {
        $response = $this->get('https://www.gyms.software/admin/login');

        $response->assertStatus(301);
        $response->assertRedirect('https://gyms.software/admin/login');
    }

    public function test_platform_subdomain_requests_share_session_cookie_across_base_domain(): void
    {
        config()->set('session.domain', null);

        $gym = Gym::factory()->create([
            'subdomain' => 'headersgym',
        ]);

        $response = $this->get('https://' . $gym->subdomain . '.gyms.software/gym/login');

        $response->assertOk();

        $sessionCookieName = (string) config('session.cookie');
        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => $cookie->getName() === $sessionCookieName);

        $this->assertNotNull($sessionCookie);
        $this->assertSame('.gyms.software', $sessionCookie->getDomain());
    }

    public function test_platform_subdomain_requests_do_not_share_session_cookie_when_admin_node_does_not_host_tenants(): void
    {
        config()->set('session.domain', null);
        config()->set('cluster.admin_hosts_tenants', false);

        $gym = Gym::factory()->create([
            'subdomain' => 'headersgym',
        ]);

        $response = $this->get('https://' . $gym->subdomain . '.gyms.software/gym/login');

        $response->assertOk();

        $sessionCookieName = (string) config('session.cookie');
        $sessionCookie = collect($response->headers->getCookies())
            ->first(fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => $cookie->getName() === $sessionCookieName);

        $this->assertNotNull($sessionCookie);
        $this->assertNull($sessionCookie->getDomain());
        $this->assertStringEndsWith('-tenant', $sessionCookie->getName());
    }

    public function test_non_shared_platform_surfaces_use_distinct_session_cookie_names(): void
    {
        config()->set('session.domain', null);
        config()->set('cluster.admin_hosts_tenants', false);

        $baseCookieName = (string) config('session.cookie');

        $masterResponse = $this->get('https://gyms.software/admin/login');
        $masterResponse->assertOk();

        $masterSessionCookie = collect($masterResponse->headers->getCookies())
            ->first(fn (\Symfony\Component\HttpFoundation\Cookie $cookie): bool => str_starts_with($cookie->getName(), $baseCookieName));

        $this->assertNotNull($masterSessionCookie);
        $this->assertSame($baseCookieName . '-master', $masterSessionCookie->getName());
    }
}
