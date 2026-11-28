<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Services\LocaleResolver;
use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Support\Facades\Route;
use Tests\TestCase;

class LocalizedPublicPagesSmokeTest extends TestCase
{
    use DatabaseTransactions;

    protected function setUp(): void
    {
        parent::setUp();

        // Master-surface routes 404 unless the request host resolves to the
        // master host. Register an admin node on the loopback host so the
        // testing carve-out in TenantHostResolver treats localhost as master.
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'localized-smoke-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'localized-smoke-test-admin',
            'name' => 'Localized Smoke Test Admin',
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

    /**
     * Every in-scope localized GET page, as route name => path template.
     *
     * @return array<string, string>
     */
    private static function pageTemplates(): array
    {
        return [
            'home.localized' => '/{locale}',
            'pricing.localized' => '/{locale}/pricing',
            'customers.localized' => '/{locale}/customers',
            'resources.localized' => '/{locale}/resources',
            'resources.help-center.localized' => '/{locale}/resources/help-center',
            'resources.downloads.localized' => '/{locale}/resources/downloads',
            'resources.blog.localized' => '/{locale}/resources/blog',
            'resources.blog.uk-fitness-market-2026.localized' => '/{locale}/resources/blog/uk-fitness-market-2026',
            'resources.blog.member-retention-benchmark-2026.localized' => '/{locale}/resources/blog/member-retention-benchmark-2026',
            'resources.blog.uk-gym-membership-prices-2026.localized' => '/{locale}/resources/blog/uk-gym-membership-prices-2026',
            'resources.about.localized' => '/{locale}/resources/about',
            'features.localized' => '/{locale}/features',
            'features.membership-management.localized' => '/{locale}/features/membership-management-software',
            'features.branded-mobile-app.localized' => '/{locale}/features/branded-mobile-app',
            'features.class-scheduling.localized' => '/{locale}/features/class-scheduling',
            'features.member-crm.localized' => '/{locale}/features/member-crm',
            'features.staff-management.localized' => '/{locale}/features/staff-management',
            'features.access-control.localized' => '/{locale}/features/cloud-access-control',
            'features.billing-and-payments.localized' => '/{locale}/features/billing-and-payments',
            'features.reports.localized' => '/{locale}/features/reports',
            'features.multi-location.localized' => '/{locale}/features/multi-location',
            'solutions.localized' => '/{locale}/solutions',
            'solutions.gyms.localized' => '/{locale}/solutions/gyms',
            'solutions.yoga.localized' => '/{locale}/solutions/yoga-studio-management',
            'solutions.personal-training.localized' => '/{locale}/solutions/personal-trainer-software',
            'solutions.cycling.localized' => '/{locale}/solutions/cycling-studio-software',
            'solutions.wellness.localized' => '/{locale}/solutions/wellness-studio-management-software',
            'solutions.pilates.localized' => '/{locale}/solutions/pilates-management-software',
            'solutions.boxing.localized' => '/{locale}/solutions/boxing-gym-management-software',
            'solutions.martial-arts.localized' => '/{locale}/solutions/mixed-martial-arts-mma-gym-software',
            'solutions.fitness.localized' => '/{locale}/solutions/fitness-studio-management-software',
        ];
    }

    public function test_every_localized_public_page_renders_for_every_supported_locale(): void
    {
        $resolver = app(LocaleResolver::class);

        foreach (self::pageTemplates() as $routeName => $template) {
            if (! Route::has($routeName)) {
                continue; // downloads routes are conditionally registered
            }

            foreach ($resolver->supportedLocales() as $locale) {
                $segment = $resolver->toUrlSegment($locale);
                $url = str_replace('{locale}', $segment, $template);

                $response = $this->get($url);

                $response->assertOk();
                $response->assertSee('lang="'.$resolver->toHreflang($locale).'"', false);
            }
        }
    }

    public function test_arabic_pages_render_right_to_left(): void
    {
        foreach (['/{locale}', '/{locale}/pricing', '/{locale}/features', '/{locale}/solutions', '/{locale}/resources'] as $template) {
            $response = $this->get(str_replace('{locale}', 'ar', $template));

            $response->assertOk();
            $response->assertSee('dir="rtl"', false);
        }
    }

    public function test_pricing_page_does_not_leak_english_addon_copy(): void
    {
        $englishOnly = [
            'Extend your gym with add-ons',
            'Optional extras that bolt onto any plan',
            'Handle calls smarter with member recognition',
            'Provisioned manually after purchase',
        ];

        foreach (['es', 'fr', 'de', 'ar', 'ja', 'hi', 'th', 'zh-cn'] as $segment) {
            $html = $this->get('/'.$segment.'/pricing')->assertOk()->getContent();

            foreach ($englishOnly as $needle) {
                $this->assertStringNotContainsString($needle, $html, $segment.' pricing leaks: '.$needle);
            }
        }
    }

    public function test_pricing_amounts_and_plan_names_survive_translation(): void
    {
        foreach (['en', 'es', 'fr', 'ar', 'ja'] as $segment) {
            $html = $this->get('/'.$segment.'/pricing?currency=GBP')->assertOk()->getContent();

            foreach (['Basic', 'Scale', 'Pro', '£'] as $fixed) {
                $this->assertStringContainsString($fixed, $html, $segment.' pricing lost '.$fixed);
            }
        }
    }
}
