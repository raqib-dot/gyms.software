<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\SignupAvailabilityService;
use App\Support\GoogleAnalyticsTag;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route as RouteRegistry;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class GoogleAnalyticsTagTest extends TestCase
{
    use RefreshDatabase;

    private const TAG_SCRIPT = 'https://www.googletagmanager.com/gtag/js?id=';

    #[Test]
    public function every_public_marketing_page_carries_the_platform_tag(): void
    {
        $this->useMasterHost();
        $this->enablePlatformTag('G-PLATFORM01');

        // Walks the router rather than a hand-kept list, so a marketing page
        // added later fails here if it renders without the tag.
        $checked = [];
        foreach (RouteRegistry::getRoutes() as $route) {
            if (! in_array('GET', $route->methods(), true)
                || ! in_array('route.surface:master', $route->gatherMiddleware(), true)
                || in_array($route->getName(), ['admin.login', 'gym.login.host'], true)) {
                continue;
            }

            $uri = '/'.ltrim(str_replace('{locale}', 'en', $route->uri()), '/');

            // What is left of a placeholder belongs to a file download, not a
            // page — the kiosk APK routes take a release uuid or a terminal
            // type, and neither renders a tag.
            if (str_contains($uri, '{')) {
                continue;
            }

            $response = $this->get($uri);
            if ($response->isRedirect()) {
                continue;
            }

            $response->assertOk();

            // The sitemap files are XML on the same surface; there is no page
            // for a tag to sit in.
            if (! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
                continue;
            }

            $this->assertTagRendered($response, 'G-PLATFORM01');
            $checked[] = $uri;
        }

        // Each marketing page is counted once, under its locale prefix: the
        // unprefixed address is a redirect to it and is skipped above.
        $this->assertGreaterThanOrEqual(30, count($checked), 'Expected the marketing pages to be found: '.implode(', ', $checked));
    }

    #[Test]
    public function the_home_contact_and_sign_up_pages_carry_the_platform_tag(): void
    {
        $this->useMasterHost();
        $this->enablePlatformTag('G-PLATFORM01');

        foreach (['/en', '/de', '/en/contact', '/register'] as $uri) {
            $this->assertTagRendered($this->get($uri)->assertOk(), 'G-PLATFORM01');
        }
    }

    #[Test]
    public function the_closed_sign_up_page_carries_the_platform_tag(): void
    {
        $this->useMasterHost();
        $this->enablePlatformTag('G-PLATFORM01');
        Setting::set(SignupAvailabilityService::ENABLED_KEY, false, 'boolean');

        $response = $this->get('/register?currency=USD');

        $response->assertForbidden();
        $response->assertSee('Signups closed', false);
        $this->assertTagRendered($response, 'G-PLATFORM01');
    }

    #[Test]
    public function sign_in_pages_get_no_tag(): void
    {
        $this->useMasterHost();
        $this->enablePlatformTag('G-PLATFORM01');

        foreach (['/admin/login', '/gym/login', '/forgot-password'] as $uri) {
            $this->assertNoTag($this->get($uri));
        }
    }

    #[Test]
    public function the_platform_tag_stays_off_until_it_is_enabled_with_a_valid_measurement_id(): void
    {
        $this->useMasterHost();

        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, false, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, 'G-PLATFORM01');
        $this->assertNoTag($this->get('/en/pricing')->assertOk());

        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, true, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, '');
        $this->assertNoTag($this->get('/en/pricing')->assertOk());

        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, 'UA-12345-1');
        $this->assertNoTag($this->get('/en/pricing')->assertOk());
    }

    #[Test]
    public function the_platform_tag_never_loads_on_admin_pages(): void
    {
        $this->useMasterHost();
        $this->enablePlatformTag('G-PLATFORM01');

        // Same host and settings as a tagged marketing page, so only the route decides.
        $this->assertTagRendered($this->get('/en/pricing')->assertOk(), 'G-PLATFORM01');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $this->assertNoTag($this->actingAs($admin)->get(route('admin.settings.integrations'))->assertOk());
    }

    #[Test]
    public function a_gym_website_loads_the_gym_tag_and_not_the_platform_tag(): void
    {
        $this->useTenantHosts();
        $this->enablePlatformTag('G-PLATFORM01');
        $gym = $this->createPublishedGym('gatagged', [
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-GYMSITE01']],
        ]);
        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        foreach (['/', '/memberships', '/contact'] as $path) {
            $response = $this->followingRedirects()->get('http://gatagged.gyms.software'.$path)->assertOk();

            $this->assertTagRendered($response, 'G-GYMSITE01');
            $response->assertDontSee('G-PLATFORM01', false);
        }
    }

    #[Test]
    public function a_gym_website_without_a_measurement_id_gets_no_tag(): void
    {
        $this->useTenantHosts();
        $this->enablePlatformTag('G-PLATFORM01');
        $this->createPublishedGym('gauntagged');

        $this->assertNoTag($this->followingRedirects()->get('http://gauntagged.gyms.software/')->assertOk());
    }

    #[Test]
    public function the_boutique_membership_checkout_loads_the_gym_tag(): void
    {
        $this->useTenantHosts();
        $gym = $this->createPublishedGym('gacheckout', [
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-GYMSITE01']],
            'website' => ['template_key' => 'boutique'],
        ]);
        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $this->assertTagRendered(
            $this->get('http://gacheckout.gyms.software/memberships/checkout')->assertOk(),
            'G-GYMSITE01'
        );
    }

    #[Test]
    public function owner_full_page_overrides_carry_the_gym_tag(): void
    {
        $this->useTenantHosts();
        $this->createPublishedGym('gaoverride', [
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-GYMSITE01']],
            'website' => [
                'page_overrides' => [
                    'home' => ['enabled' => true, 'html' => '<main><h1>Owner home</h1></main>'],
                    'contact' => [
                        'enabled' => true,
                        'html' => '<!doctype html><html><head><title>Owner contact</title></head><body><h1>Owner contact</h1></body></html>',
                    ],
                ],
            ],
        ]);

        $home = $this->followingRedirects()->get('http://gaoverride.gyms.software/')->assertOk();
        $home->assertSee('data-owner-full-page-override="home"', false);
        $this->assertTagRendered($home, 'G-GYMSITE01');

        $contact = $this->get('http://gaoverride.gyms.software/contact')->assertOk();
        $this->assertTagRendered($contact, 'G-GYMSITE01');
        $html = (string) $contact->getContent();
        $this->assertLessThan(strpos($html, '<h1>Owner contact</h1>'), strpos($html, self::TAG_SCRIPT));
    }

    #[Test]
    public function the_website_editor_preview_gets_no_tag(): void
    {
        $this->useTenantHosts();
        $gym = $this->createPublishedGym('gapreview', [
            'integrations' => ['google_analytics' => ['measurement_id' => 'G-GYMSITE01']],
            'website' => [
                'page_overrides' => [
                    'contact' => ['enabled' => true, 'html' => '<main><h1>Owner contact</h1></main>'],
                ],
            ],
        ]);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->assertTagRendered($this->followingRedirects()->get('http://gapreview.gyms.software/')->assertOk(), 'G-GYMSITE01');

        $this->actingAs($owner);
        $this->assertNoTag($this->get('http://gapreview.gyms.software/settings/website/preview/home')->assertOk());
        $this->assertNoTag($this->get('http://gapreview.gyms.software/settings/website/preview/contact')->assertOk());
    }

    private function assertTagRendered(TestResponse $response, string $measurementId): void
    {
        $csp = (string) $response->headers->get('Content-Security-Policy');
        $this->assertSame(1, preg_match("/'nonce-([A-Za-z0-9_-]+)'/", $csp, $nonce), 'The CSP has no nonce.');

        $response->assertSee('<script nonce="'.$nonce[1].'" async src="'.self::TAG_SCRIPT.$measurementId.'"></script>', false);
        $response->assertSee("gtag('config', \"{$measurementId}\", config);", false);
        $this->assertSame(1, substr_count((string) $response->getContent(), self::TAG_SCRIPT), 'The tag rendered more than once.');

        $directives = $this->cspDirectives($csp);
        $this->assertContains('https://www.googletagmanager.com', $directives['script-src'] ?? []);
        $this->assertContains('https://*.google-analytics.com', $directives['connect-src'] ?? []);
        $this->assertContains('https://*.analytics.google.com', $directives['connect-src'] ?? []);
        $this->assertContains('https://www.googletagmanager.com', $directives['frame-src'] ?? []);
    }

    private function assertNoTag(TestResponse $response): void
    {
        $response->assertDontSee(self::TAG_SCRIPT, false);

        $directives = $this->cspDirectives((string) $response->headers->get('Content-Security-Policy'));
        $this->assertNotContains('https://www.googletagmanager.com', $directives['script-src'] ?? []);
        $this->assertNotContains('https://*.google-analytics.com', $directives['connect-src'] ?? []);
    }

    /**
     * @return array<string, list<string>>
     */
    private function cspDirectives(string $csp): array
    {
        $directives = [];
        foreach (array_filter(array_map('trim', explode(';', $csp))) as $directive) {
            $parts = preg_split('/\s+/', $directive) ?: [];
            $directives[(string) array_shift($parts)] = $parts;
        }

        return $directives;
    }

    private function enablePlatformTag(string $measurementId): void
    {
        Setting::set(GoogleAnalyticsTag::PLATFORM_ENABLED_SETTING, true, 'boolean');
        Setting::set(GoogleAnalyticsTag::PLATFORM_MEASUREMENT_ID_SETTING, $measurementId);
    }

    private function useMasterHost(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8000',
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'google-analytics-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'google-analytics-test-admin',
            'name' => 'Google Analytics Test Admin',
            'url' => 'http://127.0.0.1',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);
    }

    private function useTenantHosts(): void
    {
        $this->withoutMiddleware(TenantLocalePrefixRedirect::class);

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
        ]);
    }

    /**
     * @param  array<string, mixed>  $settings
     */
    private function createPublishedGym(string $subdomain, array $settings = []): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'ga-website-'.$subdomain,
            'name' => 'Website Package',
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
            'subdomain' => $subdomain,
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Analytics Gym',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => array_replace_recursive([
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength',
                    'pages' => [
                        'home' => ['enabled' => true],
                        'classes' => ['enabled' => true],
                        'memberships' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ], $settings),
        ]);
    }
}
