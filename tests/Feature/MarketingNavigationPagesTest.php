<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use App\Support\Billing\OnboardingCommitmentFee;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingNavigationPagesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // Several tests render the public layout with view()->render() rather
        // than through a request, so the web middleware never shares $errors.
        $this->app['view']->share('errors', new ViewErrorBag);
    }

    #[Test]
    public function public_marketing_pages_render_gym_software_infrastructure_content(): void
    {
        $this->seedAdminNode();

        foreach ([
            '/en/solutions' => 'Software solutions for every fitness business.',
            '/en/features' => 'Cloud access control, billing, classes, marketing and the member app.',
            '/en/customers' => 'What changes when a gym moves onto gyms.software.',
            '/en/resources' => 'Help and insights for running your gym.',
        ] as $uri => $headline) {
            $response = $this->get($uri);

            $response->assertOk();
            $response->assertSeeText($headline);
            $response->assertSeeText('gym');
        }
    }

    #[Test]
    public function localized_resources_pages_render_their_headlines(): void
    {
        $this->seedAdminNode();

        foreach ([
            '/en/resources/help-center' => 'Answers to your questions',
            '/en/resources/blog' => "The Gym Owner's Briefing",
            '/en/resources/blog/uk-fitness-market-2026' => 'UK fitness market 2026',
            '/en/resources/blog/member-retention-benchmark-2026' => 'Gym member retention',
            '/en/resources/blog/uk-gym-membership-prices-2026' => 'UK gym membership prices',
            '/en/resources/about' => 'Gym software built for',
        ] as $uri => $headline) {
            $response = $this->get($uri);

            $response->assertOk();
            $response->assertSeeText($headline);
        }
    }

    #[Test]
    public function features_page_prices_the_trial_in_the_same_currency_as_the_pricing_page(): void
    {
        $this->seedAdminNode();

        $pricing = $this->get('/en/pricing');
        $features = $this->get('/en/features');

        $pricing->assertOk();
        $features->assertOk();

        // Decode first: a hardcoded pound sign is usually written as &pound;
        // in these pages, and that has to fail the test the same as a raw £.
        $pricingHtml = html_entity_decode($pricing->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $featuresHtml = html_entity_decode($features->getContent(), ENT_QUOTES | ENT_HTML5, 'UTF-8');

        // The commitment fee is priced per currency (£9.99, $13.99, ...), so
        // accept any supported currency's label and then insist both pages
        // picked the same one.
        $labels = array_map(
            static fn (string $currency): string => preg_quote(OnboardingCommitmentFee::label($currency), '/'),
            ['GBP', 'USD', 'EUR'],
        );
        $pattern = '/('.implode('|', $labels).')/u';

        $this->assertSame(
            1,
            preg_match($pattern, $pricingHtml, $expected),
            'Expected the pricing page to show the 14-day trial commitment payment.'
        );

        $this->assertNotSame(
            0,
            preg_match_all($pattern, $featuresHtml, $found),
            'Expected the features page to show the 14-day trial commitment payment.'
        );

        $this->assertSame(
            [$expected[1]],
            array_values(array_unique($found[1])),
            'The features page priced the 14-day trial in a different currency to the pricing page.'
        );
    }

    #[Test]
    public function marketing_navigation_uses_requested_links_and_missing_page_placeholders(): void
    {
        $this->seedAdminNode();

        foreach (['welcome', 'plans', 'marketing.solutions'] as $view) {
            $html = view($view)->render();

            preg_match_all('/<(?:a|summary)[^>]*class="mk-nav-link(?: [^"]*)?"[^>]*>(HOME|SOLUTIONS|PLATFORM|PRICING|RESOURCES)/', $html, $links);
            $this->assertSame(['HOME', 'SOLUTIONS', 'PLATFORM', 'PRICING', 'RESOURCES'], $links[1]);
            $this->assertStringContainsString('<a href="http://127.0.0.1:8000/en" class="mk-nav-link">HOME</a>', $html);
            // The link to the page being viewed also carries is-active.
            $this->assertMatchesRegularExpression('#<a href="http://127\.0\.0\.1:8000/en/pricing" class="mk-nav-link( is-active)?">PRICING</a>#', $html);
            foreach (['solutions', 'platform', 'resources'] as $menu) {
                $this->assertStringContainsString('data-mk-desktop-menu="'.$menu.'"', $html);
                $this->assertStringContainsString('data-mk-mobile-menu="'.$menu.'"', $html);
            }

            $this->assertStringNotContainsString('href="#features" class="mk-nav-link"', $html);
            $this->assertStringNotContainsString('href="#platform" class="mk-nav-link"', $html);
            $this->assertStringNotContainsString('href="#proof" class="mk-nav-link"', $html);
            $this->assertStringNotContainsString('href="http://127.0.0.1:8000/en#about" class="mk-nav-link"', $html);
        }
    }

    #[Test]
    public function public_marketing_pages_use_the_homepage_navigation_actions(): void
    {
        $this->seedAdminNode();

        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();
            $nav = $this->navigationFragment($html, $view);

            $this->assertStringContainsString('class="gs-theme-toggle" aria-label="Theme switcher"', $nav);
            $this->assertStringContainsString('data-theme-choice="dark"', $nav);
            $this->assertStringContainsString('data-theme-choice="light"', $nav);
            $this->assertStringContainsString('id="marketing-language-switcher"', $nav);
            $this->assertStringContainsString('href="'.route('gym.login').'"', $nav);
            $this->assertStringContainsString('>Log in</a>', $nav);
            $this->assertStringContainsString('href="'.route('register').'"', $nav);
            $this->assertStringContainsString('<span class="hidden sm:inline">Start 14-Day Trial</span>', $nav);
            $this->assertStringNotContainsString('>Book a Growth Demo</a>', $nav);

            $themePosition = strpos($nav, 'class="gs-theme-toggle" aria-label="Theme switcher"');
            $languagePosition = strpos($nav, 'id="marketing-language-switcher"');
            $loginPosition = strpos($nav, 'href="'.route('gym.login').'"');
            $signupPosition = strpos($nav, 'href="'.route('register').'"');

            $this->assertLessThan($languagePosition, $themePosition, "Theme toggle should appear before language selector in [{$view}].");
            $this->assertLessThan($loginPosition, $languagePosition, "Language selector should appear before login in [{$view}].");
            $this->assertLessThan($signupPosition, $loginPosition, "Login should appear before signup CTA in [{$view}].");
        }
    }

    #[Test]
    public function marketing_navigation_does_not_depend_on_alpine_expressions(): void
    {
        $this->seedAdminNode();

        // The CSP has no 'unsafe-eval', so any Alpine expression here throws and
        // the links never become visible. The nav has to work on markup alone.
        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();
            $nav = $this->navigationFragment($html, $view);

            foreach (['x-data', 'x-show', 'x-cloak', 'x-transition', '@click', ':class', ':aria-expanded'] as $directive) {
                $this->assertStringNotContainsString($directive, $nav, "Navigation in [{$view}] still uses [{$directive}].");
            }

            // Nothing may ship the links pre-hidden waiting on JavaScript to reveal them.
            $this->assertStringNotContainsString('<div class="mk-nav-links" style="display:none"', $nav);
            $this->assertStringContainsString('<div class="mk-nav-links">', $nav);

            $this->assertStringContainsString('data-mk-nav-toggle', $nav);
            $this->assertStringContainsString('data-mk-nav-drawer', $nav);
            $this->assertStringContainsString('data-mk-nav-close', $nav);
        }
    }

    #[Test]
    public function marketing_navigation_drawer_is_a_sibling_of_the_bar(): void
    {
        $this->seedAdminNode();

        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();

            $barEnd = strpos($html, '</nav>');
            $drawerStart = strpos($html, '<div class="mk-nav-drawer"');

            $this->assertNotFalse($barEnd, "Expected a nav bar in [{$view}].");
            $this->assertNotFalse($drawerStart, "Expected a nav drawer in [{$view}].");

            // Once the page scrolls the bar takes a backdrop-filter, and a filtered
            // element becomes the containing block for its fixed children. Nested
            // inside, the drawer is sized to the bar rather than the screen, so the
            // menu paints as a strip and its links spill down over the page.
            $this->assertGreaterThan(
                $barEnd,
                $drawerStart,
                "The mobile menu drawer in [{$view}] sits inside the nav bar; it has to be a sibling of it."
            );
        }
    }

    #[Test]
    public function marketing_navigation_drawer_carries_the_controls_hidden_from_the_narrow_bar(): void
    {
        $this->seedAdminNode();

        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();
            $nav = $this->navigationFragment($html, $view);

            // Below 720px the bar drops the theme toggle, language select and Log
            // in so the burger fits, so the drawer has to carry all three.
            $drawerStart = strpos($nav, 'data-mk-nav-drawer');
            $this->assertNotFalse($drawerStart, "Expected a nav drawer in [{$view}].");

            $drawer = substr($nav, $drawerStart);

            $this->assertStringContainsString('id="marketing-drawer-language-switcher"', $drawer);
            $this->assertStringContainsString('data-theme-choice="dark"', $drawer);
            $this->assertStringContainsString('href="'.route('gym.login').'"', $drawer);

            // Two switchers, two ids — a duplicate id would break both labels.
            $this->assertSame(1, substr_count($nav, 'id="marketing-language-switcher"'));
            $this->assertSame(1, substr_count($nav, 'id="marketing-drawer-language-switcher"'));
        }
    }

    #[Test]
    public function marketing_home_primary_ctas_start_registration(): void
    {
        $this->seedAdminNode();

        $html = view('welcome', [
            'publicMarketingPackages' => collect(),
        ])->render();

        // The hero is a React island now; the no-JS fallback and the props it
        // hydrates from must both start registration while signups are open.
        $this->assertStringContainsString('href="'.route('register').'" class="hp-button hp-button-secondary"', $html);
        $this->assertStringContainsString('"signup":'.json_encode(route('register'), JSON_UNESCAPED_SLASHES), $html);
    }

    #[Test]
    public function public_marketing_navigation_shows_only_a_blue_dashboard_button_for_logged_in_gym_owners(): void
    {
        $this->seedAdminNode();

        $owner = User::factory()->gymOwner()->create([
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($owner);

        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();
            $nav = $this->navigationFragment($html, $view);

            $this->assertStringContainsString('data-owner-dashboard-link', $nav);
            $this->assertStringContainsString('href="'.route('dashboard').'"', $nav);
            $this->assertStringContainsString('bg-blue-600', $nav);
            $this->assertStringContainsString('>Dashboard</a>', $nav);
            $this->assertStringNotContainsString('href="'.route('gym.login').'"', $nav);
            $this->assertStringNotContainsString('>Log in</a>', $nav);
            $this->assertStringNotContainsString('href="'.route('register').'"', $nav);
            $this->assertStringNotContainsString('>Start 14-Day Trial</a>', $nav);
            $this->assertStringNotContainsString('>Book a Growth Demo</a>', $nav);
        }
    }

    #[Test]
    public function public_marketing_pages_synchronize_the_theme_toggle_with_theme_attributes(): void
    {
        $this->seedAdminNode();

        foreach (['welcome', 'plans', 'marketing.solutions', 'marketing.features', 'marketing.customers', 'marketing.resources'] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();

            $this->assertStringContainsString("const savedTheme = window.localStorage.getItem('gym-software-home-theme');", $html);
            $this->assertStringContainsString("body.classList.toggle('gs-light', theme === 'light');", $html);
            $this->assertStringContainsString("body.setAttribute('data-theme', theme);", $html);
            $this->assertStringContainsString("body.classList.add('gs-light');", $html);
            $this->assertStringContainsString("window.localStorage.setItem('gym-software-home-theme', theme);", $html);
            $this->assertStringNotContainsString('__gymSoftwareMarketingNavThemeBound', $html);
        }
    }

    #[Test]
    public function pricing_navigation_still_uses_existing_pricing_view(): void
    {
        $this->seedAdminNode();

        $response = $this->get('/en/pricing');

        $response->assertOk();
        $response->assertSeeText('Pick the plan that fits the gym you run today.');
        $response->assertSeeText('Pay Monthly');
    }

    #[Test]
    public function sitemap_includes_new_localized_marketing_pages(): void
    {
        $this->seedAdminNode();

        foreach ([
            'solutions' => route('solutions.localized', ['locale' => 'en']),
            'features' => route('features.localized', ['locale' => 'en']),
            'pages' => route('customers.localized', ['locale' => 'en']),
            'resources' => route('resources.localized', ['locale' => 'en']),
        ] as $section => $url) {
            $response = $this->get(route('sitemap.section', ['section' => $section]))->assertOk();
            $xml = (string) $response->getContent();
            $this->assertStringContainsString('<loc>'.$url.'</loc>', $xml);
        }
    }

    private function seedAdminNode(): void
    {
        config([
            'app.url' => 'http://127.0.0.1:8000',
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'marketing-navigation-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'marketing-navigation-test-admin',
            'name' => 'Marketing Navigation Test Admin',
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

    private function navigationFragment(string $html, string $view): string
    {
        // The drawer is a sibling of the bar rather than a child of it, so the
        // navigation is the two pieces read together.
        return $this->navigationBarFragment($html, $view)."\n".$this->navigationDrawerFragment($html, $view);
    }

    private function navigationBarFragment(string $html, string $view): string
    {
        $navStart = strpos($html, '<nav ');
        $this->assertNotFalse($navStart, "Expected a top navigation element in [{$view}].");

        $navEnd = strpos($html, '</nav>', $navStart);
        $this->assertNotFalse($navEnd, "Expected top navigation to close in [{$view}].");

        return substr($html, $navStart, $navEnd + strlen('</nav>') - $navStart);
    }

    private function navigationDrawerFragment(string $html, string $view): string
    {
        $start = strpos($html, '<div class="mk-nav-drawer"');
        $this->assertNotFalse($start, "Expected a nav drawer in [{$view}].");

        // Walk the div tags to find the one that closes the drawer.
        $depth = 0;
        $offset = $start;

        while (preg_match('/<div\b|<\/div>/', $html, $match, PREG_OFFSET_CAPTURE, $offset)) {
            $offset = $match[0][1] + strlen($match[0][0]);
            $depth += $match[0][0] === '</div>' ? -1 : 1;

            if ($depth === 0) {
                return substr($html, $start, $offset - $start);
            }
        }

        $this->fail("Expected the nav drawer to close in [{$view}].");
    }
}
