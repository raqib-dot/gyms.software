<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TenantWebsiteTemplateContentOverridesTest extends TestCase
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

    public function test_template_pages_use_page_specific_content_and_media_overrides(): void
    {
        $package = $this->createWebsitePackage();

        $gym = Gym::factory()->create([
            'subdomain' => 'pageoverride',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Page Override Club',
            'email' => 'hello@pageoverride.test',
            'phone' => '01234 111222',
            'address_line_1' => '12 Spa Lane',
            'city' => 'Harrogate',
            'postcode' => 'HG1 1AA',
            'country' => 'UK',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'wellness',
                    'brand' => [
                        'primary' => '#f3e8d5',
                        'secondary' => '#7c8b75',
                        'accent' => '#c86f5d',
                    ],
                    'content' => [
                        'classes' => [
                            'hero' => [
                                'heading' => 'Guided sessions for strength, recovery, and reset',
                                'subheading' => 'A calmer daily rhythm for members who train with intent.',
                            ],
                        ],
                        'memberships' => [
                            'hero' => [
                                'heading' => 'Memberships designed around access and care',
                                'subheading' => 'Choose the level of support that fits your routine.',
                            ],
                        ],
                        'contact' => [
                            'hero' => [
                                'heading' => 'Speak with the wellness team',
                                'subheading' => 'Ask about access, programming, and recovery services.',
                            ],
                        ],
                    ],
                    'images' => [
                        'classes' => [
                            'hero' => [
                                'url' => '/storage/website/pageoverride/classes-hero.jpg',
                            ],
                        ],
                        'memberships' => [
                            'hero' => [
                                'url' => '/storage/website/pageoverride/memberships-hero.jpg',
                            ],
                        ],
                        'contact' => [
                            'hero' => [
                                'url' => '/storage/website/pageoverride/contact-hero.jpg',
                            ],
                        ],
                    ],
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Recovery Access',
            'price' => 89,
            'is_visible' => true,
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Mobility Reset',
            'short_description' => 'Slow strength and guided recovery.',
            'is_visible' => true,
            'is_active' => true,
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addDay()->setTime(10, 0),
            'ends_at' => now()->addDay()->setTime(11, 0),
            'status' => 'scheduled',
            'location' => 'Recovery Studio',
        ]);

        $this->get('http://pageoverride.gyms.software/classes')
            ->assertOk()
            ->assertSeeText('Guided sessions for strength, recovery, and reset')
            ->assertSee('/storage/website/pageoverride/classes-hero.jpg', false)
            ->assertSee('--brand-accent: #c86f5d', false);

        $this->get('http://pageoverride.gyms.software/memberships')
            ->assertOk()
            ->assertSeeText('Memberships designed around access and care')
            ->assertSee('/storage/website/pageoverride/memberships-hero.jpg', false);

        $this->get('http://pageoverride.gyms.software/contact')
            ->assertOk()
            ->assertSeeText('Speak with the wellness team')
            ->assertSee('/storage/website/pageoverride/contact-hero.jpg', false);
    }

    /**
     * @param  array<string, bool>  $features
     */
    private function createWebsitePackage(array $features = []): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'website-content-' . str()->lower((string) str()->uuid()),
            'name' => 'Website Content Package',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => array_merge([
                'website_enabled' => true,
                'classes_enabled' => true,
            ], $features),
            'limits' => [],
        ]);
    }
}
