<?php

namespace Tests\Feature;

use App\Services\SignupAvailabilityService;
use App\Support\Marketing\FooterNavigation;
use Illuminate\Http\Request;
use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingResourcesPagesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutVite();
        view()->share('errors', new ViewErrorBag());
        $this->signupState(true);
    }

    #[Test]
    public function resources_pages_have_master_routes_behind_the_master_surface_middleware(): void
    {
        foreach ([
            '/resources/help-center' => 'resources.help-center',
            '/resources/downloads' => 'resources.downloads',
            '/resources/blog' => 'resources.blog',
            '/resources/blog/uk-fitness-market-2026' => 'resources.blog.uk-fitness-market-2026',
            '/resources/blog/member-retention-benchmark-2026' => 'resources.blog.member-retention-benchmark-2026',
            '/resources/blog/uk-gym-membership-prices-2026' => 'resources.blog.uk-gym-membership-prices-2026',
            '/resources/about' => 'resources.about',
        ] as $uri => $name) {
            $route = app('router')->getRoutes()->match(Request::create($uri));

            $this->assertSame($name, $route->getName(), "Expected [{$uri}] to resolve to [{$name}].");
            $this->assertContains('route.surface:master', $route->gatherMiddleware(), "Expected [{$name}] to require the master surface.");

            $localized = app('router')->getRoutes()->match(Request::create('/en'.$uri));
            $this->assertSame($name.'.localized', $localized->getName());
            $this->assertContains('route.surface:master', $localized->gatherMiddleware());
        }
    }

    #[Test]
    public function footer_navigation_links_help_center_blog_and_about_without_placeholder_hashes(): void
    {
        foreach (['en', 'fr'] as $locale) {
            $groups = collect(FooterNavigation::groups($locale));
            $resources = $groups->firstWhere('title', 'Resources');
            $company = $groups->firstWhere('title', 'Company');

            $this->assertNotNull($resources, "Expected a Resources footer group for [{$locale}].");
            $this->assertNotNull($company, "Expected a Company footer group for [{$locale}].");

            $this->assertSame(
                route('resources.help-center.localized', ['locale' => $locale]),
                collect($resources['links'])->firstWhere('label', 'Help Center')['href']
            );
            $this->assertSame(
                route('resources.blog.localized', ['locale' => $locale]),
                collect($resources['links'])->firstWhere('label', 'Blog')['href']
            );
            $this->assertSame(
                route('resources.about.localized', ['locale' => $locale]),
                collect($company['links'])->firstWhere('label', 'About')['href']
            );

            foreach (array_merge($resources['links'], $company['links']) as $link) {
                $this->assertStringNotContainsString(
                    '/#',
                    $link['href'],
                    "The [{$locale}] footer link [{$link['label']}] still uses a placeholder href."
                );
            }
        }
    }

    #[Test]
    public function help_center_explains_billing_and_failed_payments(): void
    {
        $html = view('marketing.help-center')->render();

        $this->assertStringContainsString('Answers to your questions', $html);
        $this->assertStringContainsString('Direct Debit', $html);
        $this->assertStringContainsString('Involuntary churn', $html);
    }

    #[Test]
    public function about_page_carries_the_live_market_and_retention_data(): void
    {
        $html = view('marketing.about')->render();

        $this->assertStringContainsString('Gym software built for', $html);
        $this->assertStringContainsString('12.2', $html);
        $this->assertStringContainsString('66.4', $html);
        $this->assertStringContainsString('ukactive', $html);
        $this->assertStringContainsString('HFA', $html);
    }

    #[Test]
    public function blog_index_presents_the_gym_owners_briefing(): void
    {
        $html = view('marketing.blog.index')->render();

        $this->assertStringContainsString("The Gym Owner's Briefing", $html);
    }

    #[Test]
    public function uk_fitness_market_article_carries_the_sourced_2026_figures(): void
    {
        $html = view('marketing.blog.uk-fitness-market-2026')->render();

        $this->assertStringContainsString('12.2 million', $html);
        $this->assertStringContainsString('679 million', $html);
        $this->assertStringContainsString('ukactive', $html);
    }

    #[Test]
    public function member_retention_article_explains_the_benchmark_and_reporting_period(): void
    {
        $html = view('marketing.blog.member-retention-benchmark-2026')->render();

        $this->assertStringContainsString('66.4', $html);
        $this->assertStringContainsString('2024 performance', $html);
        $this->assertStringContainsString('Gym member retention', $html);
    }

    #[Test]
    public function uk_membership_prices_article_carries_the_sourced_price_data(): void
    {
        $html = view('marketing.blog.uk-gym-membership-prices-2026')->render();

        $this->assertStringContainsString('£48.45', $html);
        $this->assertStringContainsString('Direct Debit', $html);
    }

    #[Test]
    public function resources_hub_lists_all_seven_resource_cards(): void
    {
        $html = view('marketing.resources')->render();
        $text = html_entity_decode($html, ENT_QUOTES | ENT_HTML5, 'UTF-8');

        $this->assertStringContainsString('Find the information', $text);
        $this->assertStringContainsString('you need.', $text);

        foreach ([
            'Visit the Help Center',
            "The Gym Owner's Briefing",
            'Customer stories',
            'Frequently asked questions',
            'Kiosk app downloads',
            'About Gyms Software',
            'Compare plans and add-ons',
        ] as $label) {
            $this->assertStringContainsString($label, $text, "Expected the resources hub to render the [{$label}] card.");
        }
    }

    private function signupState(bool $open, string $message = 'Registration will reopen soon'): void
    {
        app()->instance(SignupAvailabilityService::class, new class($open, $message) extends SignupAvailabilityService {
            public function __construct(private bool $open, private string $message) {}
            public function isOpen(): bool { return $this->open; }
            public function closedMessage(): string { return $this->message; }
        });
    }
}
