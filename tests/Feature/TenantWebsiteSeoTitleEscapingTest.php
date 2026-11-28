<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The strength template's page titles hold a literal ampersand. The layout
 * hands them to the seo-meta component, which escapes on output, so a title
 * written as "&amp;" in the section reached browsers as "&amp;amp;" and the
 * tab read "Memberships &amp; Pricing". Both live tenant sites showed it.
 */
class TenantWebsiteSeoTitleEscapingTest extends TestCase
{
    use RefreshDatabase;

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

    public function test_memberships_page_title_escapes_its_ampersand_once(): void
    {
        $gym = $this->createPublishedStrengthGym();

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly Access',
            'price' => 30,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->get('http://titlegym.gyms.software/memberships')->assertOk();

        $this->assertTitleEscapedOnce($response->getContent(), 'Memberships &amp; Pricing — Title Gym');
    }

    public function test_classes_page_title_escapes_its_ampersand_once(): void
    {
        $gym = $this->createPublishedStrengthGym();

        GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Engine Room',
            'short_description' => 'Intervals, sleds, and coaching blocks.',
            'is_visible' => true,
            'is_active' => true,
        ]);

        $response = $this->get('http://titlegym.gyms.software/classes')->assertOk();

        $this->assertTitleEscapedOnce($response->getContent(), 'Classes &amp; Training Sessions — Title Gym');
    }

    private function assertTitleEscapedOnce(string $html, string $expectedTitle): void
    {
        $this->assertStringContainsString('<title>'.$expectedTitle.'</title>', $html);
        $this->assertStringContainsString('<meta property="og:title" content="'.$expectedTitle.'">', $html);
        $this->assertStringNotContainsString('&amp;amp;', $html);
    }

    private function createPublishedStrengthGym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'website-title-'.str()->lower((string) str()->uuid()),
            'name' => 'Website Title',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
                'classes_enabled' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => 'titlegym',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Title Gym',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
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
            ],
        ]);
    }
}
