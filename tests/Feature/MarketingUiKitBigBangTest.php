<?php

namespace Tests\Feature;

use Illuminate\Support\ViewErrorBag;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MarketingUiKitBigBangTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // The public layout is rendered with view()->render() here, outside a
        // request, so the web middleware never shares $errors.
        $this->app['view']->share('errors', new ViewErrorBag);
    }

    #[Test]
    public function homepage_contains_required_ui_kit_sections(): void
    {
        $html = view('welcome', [
            'publicMarketingPackages' => collect(),
        ])->render();

        foreach ([
            'gs-hero',
            'gs-outcome-bar',
            'gs-platform-grid',
            'gs-integration-strip',
            'gs-touchpoints',
            'gs-final-card',
        ] as $marker) {
            $this->assertStringContainsString($marker, $html);
        }
    }

    #[Test]
    public function subpages_share_marketing_shell_and_navigation(): void
    {
        foreach ([
            'marketing.features',
            'marketing.solutions',
            'marketing.customers',
            'marketing.resources',
            'plans',
        ] as $view) {
            $html = view($view, [
                'publicMarketingPackages' => collect(),
            ])->render();

            $this->assertStringContainsString('data-marketing="true"', $html, "Expected [{$view}] to use the marketing shell.");
            $this->assertStringContainsString('class="mk-nav-link"', $html, "Expected [{$view}] to use marketing navigation links.");
            $this->assertStringContainsString('id="marketing-language-switcher"', $html, "Expected [{$view}] to include the marketing language selector.");
        }
    }

    #[Test]
    public function pricing_page_uses_exact_reference_sections(): void
    {
        $html = view('plans', [
            'publicMarketingPackages' => collect(),
        ])->render();

        foreach ([
            '<main class="mk-page">',
            'class="mk-subhero mk-section pr-hero"',
            'class="pr-billing-toggle"',
            'id="billing-toggle"',
            'class="pr-tier-grid"',
            'class="pr-table"',
            'class="pr-faq"',
            'class="mk-final-card pr-final-card"',
            'data-period="monthly"',
            'data-period="annual"',
            'data-monthly=',
            'data-annual=',
        ] as $marker) {
            $this->assertStringContainsString($marker, $html, "Expected pricing page to include exact reference marker [{$marker}].");
        }

        preg_match_all('/<article class="[^"]*\bpr-tier\b[^"]*"/', $html, $tierMatches);

        // The catalogue has had three tiers since the September 2026 repricing.
        $this->assertCount(3, $tierMatches[0], 'Expected pricing page to render exactly three reference tier cards.');

        foreach ([
            'pricing-hero',
            'pricing-card',
            'pricing-table',
            'pricing-addon-section',
            'pricing-billing-switch',
        ] as $legacyMarker) {
            $this->assertStringNotContainsString($legacyMarker, $html, "Expected pricing page to remove legacy pricing marker [{$legacyMarker}].");
        }
    }

    #[Test]
    public function production_marketing_sources_do_not_import_the_private_ui_kit(): void
    {
        $paths = [
            base_path('resources/views/welcome.blade.php'),
            base_path('resources/views/plans.blade.php'),
            base_path('resources/views/marketing/features.blade.php'),
            base_path('resources/views/marketing/solutions.blade.php'),
            base_path('resources/views/marketing/customers.blade.php'),
            base_path('resources/views/marketing/resources.blade.php'),
            base_path('resources/views/marketing/infrastructure-page.blade.php'),
            base_path('resources/views/marketing/partials/navigation.blade.php'),
            base_path('resources/views/marketing/partials/page-styles.blade.php'),
            base_path('resources/views/marketing/partials/home-page-styles.blade.php'),
            base_path('resources/css/app.css'),
        ];

        foreach ($paths as $path) {
            $source = file_get_contents($path);

            $this->assertIsString($source);
            $this->assertStringNotContainsString('resources/design-system', $source, "Private reference path leaked in [{$path}].");
            $this->assertStringNotContainsString('design-system/ui_kits', $source, "Private UI kit path leaked in [{$path}].");
        }
    }
}
