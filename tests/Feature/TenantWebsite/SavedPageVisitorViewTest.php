<?php

namespace Tests\Feature\TenantWebsite;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use App\Services\GymPackageCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Mockery;
use Tests\TestCase;

/**
 * A saved ("Use edited page") page is a copy of the template as it was
 * rendered on the owner's settings page: in the owner's session, at the
 * settings URL, in the owner's language. Every visitor is served that copy,
 * so those parts have to follow the visitor instead.
 */
class SavedPageVisitorViewTest extends TestCase
{
    use RefreshDatabase;

    private const HOST = 'https://savedview.gyms.software';

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.node_role' => 'client',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'app.url' => 'https://gyms.software',
            'app.soft_maintenance_mode' => false,
        ]);
    }

    public function test_saved_page_names_itself_as_canonical_and_not_the_settings_page(): void
    {
        $this->createPublishedWebsiteGym();

        $response = $this->get(self::HOST.'/en/contact')->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringNotContainsString('/settings/website', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.self::HOST.'/en/contact">', $html);
        $this->assertStringContainsString('<meta property="og:url" content="'.self::HOST.'/en/contact">', $html);
        $this->assertStringContainsString('<meta name="twitter:url" content="'.self::HOST.'/en/contact">', $html);
    }

    public function test_saved_page_shows_visitors_the_templates_own_login_links_instead_of_the_owner_dashboard(): void
    {
        $this->createPublishedWebsiteGym();

        $html = (string) $this->get(self::HOST.'/en/contact')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-tenant-owner-dashboard-link', $html);
        $this->assertStringNotContainsString('href="/dashboard"', $html);
        $this->assertStringNotContainsString('>Dashboard<', $html);

        // Each spot gets the link the live Strength template shows a visitor
        // there, with its own look, not the owner's blue button.
        $this->assertMatchesRegularExpression('#<a href="/member/login" data-strength-member-login="header" class="hidden min-h-\[44px\][^"]*">Login</a>#', $html);
        $this->assertMatchesRegularExpression('#<a href="/member/login" data-strength-member-login="mobile" class="flex min-h-14 w-full[^"]*">Login</a>#', $html);
        $this->assertMatchesRegularExpression('#<a href="/gym/login" data-strength-member-login="footer" class="text-sm font-semibold[^"]*">Login</a>#', $html);
        $this->assertStringNotContainsString('bg-blue-600', $html);
    }

    public function test_saved_boutique_page_gets_the_boutique_login_links_with_their_icons(): void
    {
        $this->createPublishedWebsiteGym($this->savedBoutiqueHomePage(), 'boutique', 'home');

        $html = (string) $this->get(self::HOST.'/en')->assertOk()->getContent();

        $this->assertStringNotContainsString('data-tenant-owner-dashboard-link', $html);
        $this->assertMatchesRegularExpression('#<a href="/member/login" data-boutique-login-link class="[^"]*"><svg aria-hidden="true"[^>]*>.*?</svg> Login</a>#s', $html);
        $this->assertMatchesRegularExpression('#<a href="/member/login" data-boutique-mobile-login-shortcut class="[^"]*xl:hidden"><svg#', $html);
        // The boutique menu script closes the menu when this link is tapped.
        $this->assertMatchesRegularExpression('#<a href="/member/login" data-boutique-mobile-login-link class="[^"]*"><svg#', $html);
        $this->assertStringContainsString('<a href="/gym/login" class="block transition hover:text-[#0064E0]">Login</a>', $html);
    }

    public function test_a_spot_no_template_has_keeps_its_saved_look_with_a_login_link(): void
    {
        $this->createPublishedWebsiteGym(null, 'unknown-template');

        $html = (string) $this->get(self::HOST.'/en/contact')->assertOk()->getContent();

        $this->assertStringContainsString('<a href="/member/login" data-tenant-member-login-link="desktop" class="nav-button">Login</a>', $html);
        $this->assertStringContainsString('<a href="/member/login" data-tenant-member-login-link="footer" class="footer-link">Login</a>', $html);
        $this->assertStringNotContainsString('>Dashboard<', $html);
    }

    public function test_the_gyms_own_owner_still_sees_the_dashboard_button_as_on_the_live_template(): void
    {
        $gym = $this->createPublishedWebsiteGym(null, 'unknown-template');
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
        ]);

        $html = (string) $this->actingAs($owner)->get(self::HOST.'/en/contact')->assertOk()->getContent();

        $this->assertStringContainsString('data-tenant-owner-dashboard-link="desktop"', $html);
        $this->assertStringContainsString('>Dashboard</a>', $html);
        $this->assertStringNotContainsString('data-tenant-member-login-link', $html);
    }

    public function test_saved_page_links_and_language_menu_follow_the_visitors_language(): void
    {
        $this->createPublishedWebsiteGym();

        $html = (string) $this->get(self::HOST.'/fr/contact')->assertOk()->getContent();

        $this->assertStringContainsString('href="/fr" data-nav="home"', $html);
        $this->assertStringContainsString('href="/fr/contact" data-nav="contact"', $html);
        $this->assertStringContainsString('href="/fr/memberships?plan=1" data-nav="plans"', $html);
        // Only a locale prefix is swapped, not a path that merely starts with it.
        $this->assertStringContainsString('href="/english-lessons" data-nav="other"', $html);
        // A link marked with its language was pointed there on purpose.
        $this->assertStringContainsString('<a href="/en" hreflang="en">English version</a>', $html);
        $this->assertDoesNotMatchRegularExpression('#href="/en/#', $html);
        $this->assertMatchesRegularExpression('#<option value="fr" selected>#', $html);
        $this->assertDoesNotMatchRegularExpression('#<option value="en" selected#', $html);
        $this->assertStringContainsString('<link rel="canonical" href="'.self::HOST.'/fr/contact">', $html);

        $english = (string) $this->get(self::HOST.'/en/contact')->assertOk()->getContent();
        $this->assertStringContainsString('href="/en/contact" data-nav="contact"', $english);
        $this->assertMatchesRegularExpression('#<option value="en" selected>#', $english);
        $this->assertDoesNotMatchRegularExpression('#<option value="fr" selected#', $english);
    }

    /**
     * A fragment is wrapped in a stand-in page that always says lang="en", so
     * its language comes from its own links.
     */
    public function test_a_fragment_saved_in_another_language_follows_the_visitor_too(): void
    {
        $fragment = '<header>'
            .'<a href="/fr" data-nav="home">Accueil</a>'
            .'<a href="/fr/contact" data-nav="contact">Contact</a>'
            .'</header><h1>Parlez-nous</h1>';
        $this->createPublishedWebsiteGym($fragment);

        $english = (string) $this->get(self::HOST.'/en/contact')->assertOk()->getContent();
        $this->assertStringContainsString('href="/en" data-nav="home"', $english);
        $this->assertStringContainsString('href="/en/contact" data-nav="contact"', $english);
        $this->assertStringNotContainsString('href="/fr', $english);

        $german = (string) $this->get(self::HOST.'/de/contact')->assertOk()->getContent();
        $this->assertStringContainsString('href="/de/contact" data-nav="contact"', $german);
    }

    public function test_a_fragment_whose_links_mix_languages_is_left_as_saved(): void
    {
        $fragment = '<a href="/fr/contact" data-nav="contact">Contact</a>'
            .'<a href="/es/contact">Contacto</a>';
        $this->createPublishedWebsiteGym($fragment);

        $html = (string) $this->get(self::HOST.'/de/contact')->assertOk()->getContent();

        $this->assertStringContainsString('href="/fr/contact" data-nav="contact"', $html);
        $this->assertStringContainsString('href="/es/contact"', $html);
    }

    /**
     * The page as the editor saves it after rendering it on /settings/website
     * for a signed-in owner reading English: the Strength template, with the
     * owner's Dashboard buttons where a visitor gets Login.
     */
    private function savedContactPage(): string
    {
        $settingsUrl = self::HOST.'/settings/website';

        return '<!DOCTYPE html><html lang="en"><head><title>Contact</title>'
            .'<link rel="canonical" href="'.$settingsUrl.'">'
            .'<meta property="og:url" content="'.$settingsUrl.'">'
            .'<meta name="twitter:url" content="'.$settingsUrl.'">'
            .'</head><body><header data-public-nav="tenant-website" data-strength-premium-nav>'
            .'<a href="/en" data-nav="home">Home</a>'
            .'<a href="/en/contact" data-nav="contact">Contact</a>'
            .'<a href="/en/memberships?plan=1" data-nav="plans">Plans</a>'
            .'<a href="/english-lessons" data-nav="other">Lessons</a>'
            .'<a href="/en" hreflang="en">English version</a>'
            .'<a href="/dashboard" data-tenant-owner-dashboard-link="desktop" class="nav-button bg-blue-600">Dashboard</a>'
            .'<a href="/dashboard" data-tenant-owner-dashboard-link="mobile-menu" class="flex bg-blue-600">Dashboard</a>'
            .'<form method="POST" action="/locale"><input type="hidden" name="_token" value="ownerSessionToken0123456789abcdefghijklmn">'
            .'<select name="locale" data-language-switcher><option value="en" selected>English</option><option value="fr">Français</option></select></form>'
            .'</header><h1>Talk to us</h1>'
            .'<footer><a href="/dashboard" data-tenant-owner-dashboard-link="footer" class="footer-link bg-blue-600">Dashboard</a></footer>'
            .'</body></html>';
    }

    private function savedPlainContactPage(): string
    {
        return '<!DOCTYPE html><html lang="en"><head><title>Contact</title></head><body><header>'
            .'<a href="/en/contact" data-nav="contact">Contact</a>'
            .'<a href="/dashboard" data-tenant-owner-dashboard-link="desktop" class="nav-button">Dashboard</a>'
            .'</header><h1>Talk to us</h1>'
            .'<footer><a href="/dashboard" data-tenant-owner-dashboard-link="footer" class="footer-link">Dashboard</a></footer>'
            .'</body></html>';
    }

    private function savedBoutiqueHomePage(): string
    {
        return '<!DOCTYPE html><html lang="en"><head><title>Home</title></head><body>'
            .'<header data-public-nav="tenant-website" data-boutique-nav>'
            .'<a href="/dashboard" data-tenant-owner-dashboard-link="desktop" class="inline-flex bg-blue-600">Dashboard</a>'
            .'<a href="/dashboard" data-tenant-owner-dashboard-link="mobile" class="ml-auto bg-blue-600">Dashboard</a>'
            .'<div><a href="/dashboard" data-tenant-owner-dashboard-link="mobile-menu" class="inline-flex bg-blue-600">Dashboard</a></div>'
            .'</header><h1>Welcome</h1>'
            .'<footer data-public-footer="tenant-website"><a href="/dashboard" data-tenant-owner-dashboard-link="footer" class="inline-flex bg-blue-600">Dashboard</a></footer>'
            .'</body></html>';
    }

    private function createPublishedWebsiteGym(?string $html = null, string $templateKey = 'strength', string $page = 'contact'): Gym
    {
        if ($html === null) {
            $html = $templateKey === 'strength' ? $this->savedContactPage() : $this->savedPlainContactPage();
        }

        $package = GymPackage::query()->create([
            'code' => 'website-saved-'.strtolower(fake()->unique()->bothify('????##')),
            'name' => 'Website Saved Page Package',
            'description' => 'Website-enabled package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['website_enabled' => true],
            'limits' => [],
        ]);

        $catalog = Mockery::mock(GymPackageCatalogService::class);
        $catalog->shouldReceive('findPackageById')->zeroOrMoreTimes()->with($package->id)->andReturn($package);
        $this->app->instance(GymPackageCatalogService::class, $catalog);

        return Gym::factory()->create([
            'name' => 'Saved View Gym',
            'subdomain' => 'savedview',
            'is_active' => true,
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => $templateKey,
                    'pages' => [
                        'home' => ['enabled' => true],
                        'contact' => ['enabled' => true],
                    ],
                    'page_overrides' => [
                        $page => ['enabled' => true, 'html' => $html],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
            'email' => 'team@saved-view-gym.test',
        ]);
    }
}
