<?php

namespace Tests\Feature;

use App\Http\Middleware\TenantLocalePrefixRedirect;
use App\Models\Gym;
use App\Models\GymPackage;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class TenantHostRoutingTest extends TestCase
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
        ]);
    }

    public function test_active_tenant_platform_host_renders_holding_page_when_website_is_unavailable(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Flex Fitness',
        ]);

        $response = $this->get('http://flexfitness.gyms.software/');

        $response->assertOk();
        $response->assertSeeText('Flex Fitness');
        $response->assertSeeText('The new home of Flex Fitness');
        $response->assertSee("Something powerful is moving. We'll be ready for you soon.", false);
        $response->assertSee('data-holding-page="quiet-luxury"', false);
        $response->assertSee('grid-rows-[auto_1fr_auto]', false);
        $response->assertSee('aria-label="Powered by gyms.software"', false);
        $response->assertDontSee('<p class="holding-footer-label">Powered by</p>', false);
        $response->assertDontSee('<span class="holding-powered-text">gyms.software</span>', false);
        $response->assertDontSeeText('The future home of Flex Fitness');
        $response->assertDontSeeText('Your branded member-facing website will live here.');
    }

    public function test_active_tenant_platform_host_falls_back_to_slug_when_subdomain_is_not_configured(): void
    {
        config(['cluster.node_role' => 'admin']);

        Gym::factory()->create([
            'slug' => 'flex-fitness',
            'subdomain' => null,
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Flex Fitness',
        ]);

        $response = $this->get('http://flex-fitness.gyms.software/');

        $response->assertOk();
        $response->assertSeeText('Flex Fitness');
        $response->assertSee('aria-label="Powered by gyms.software"', false);
        $response->assertDontSee('>gyms.software<', false);
    }

    public function test_active_tenant_platform_host_still_resolves_when_host_columns_are_not_migrated_yet(): void
    {
        config(['cluster.node_role' => 'admin']);

        Schema::table('gyms', function (Blueprint $table): void {
            $table->dropUnique(['subdomain']);
            $table->dropColumn('subdomain');
        });

        Schema::table('gyms', function (Blueprint $table): void {
            $table->dropUnique(['custom_domain']);
            $table->dropColumn('custom_domain');
        });

        Schema::table('gyms', function (Blueprint $table): void {
            $table->dropIndex(['custom_domain_hostname_id']);
            $table->dropColumn('custom_domain_hostname_id');
        });

        Schema::table('gyms', function (Blueprint $table): void {
            $table->dropIndex(['cloudflare_hostname_id']);
            $table->dropColumn('cloudflare_hostname_id');
        });

        Gym::factory()->create([
            'slug' => 'legacy-flex',
            'is_active' => true,
            'name' => 'Legacy Flex',
        ]);

        $response = $this->get('http://legacy-flex.gyms.software/');

        $response->assertOk();
        $response->assertSeeText('Legacy Flex');
        $response->assertSee('aria-label="Powered by gyms.software"', false);
        $response->assertDontSee('>gyms.software<', false);
    }

    public function test_platform_subdomain_redirects_to_custom_domain_when_present(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
            'custom_domain_live_host' => 'members.flexfitness.com',
            'is_active' => true,
        ]);

        $response = $this->get('https://flexfitness.gyms.software/');

        $response->assertRedirect('https://members.flexfitness.com/');
    }

    public function test_unknown_tenant_host_returns_not_found(): void
    {
        config(['cluster.node_role' => 'client']);

        $response = $this->get('http://missing.gyms.software/');

        $response->assertNotFound();
    }

    public function test_inactive_tenant_host_returns_not_found(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'inactivegym',
            'custom_domain' => null,
            'is_active' => false,
        ]);

        $response = $this->get('http://inactivegym.gyms.software/');

        $response->assertNotFound();
    }

    public function test_active_tenant_with_draft_website_uses_same_holding_page(): void
    {
        config(['cluster.node_role' => 'client']);

        Gym::factory()->create([
            'subdomain' => 'draftfitness',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Draft Fitness',
            'settings' => [
                'website' => [
                    'status' => 'draft',
                ],
            ],
        ]);

        $response = $this->get('http://draftfitness.gyms.software/');

        $response->assertOk();
        $response->assertSeeText('Draft Fitness');
        $response->assertSeeText('The new home of Draft Fitness');
        $response->assertSee('aria-label="Powered by gyms.software"', false);
        $response->assertDontSee('>gyms.software<', false);
    }

    public function test_published_tenant_without_website_entitlement_still_uses_holding_page(): void
    {
        config(['cluster.node_role' => 'admin']);

        Gym::factory()->create([
            'subdomain' => 'publishedholding',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Published Holding',
            'settings' => [
                'website' => [
                    'status' => 'published',
                ],
            ],
        ]);

        $response = $this->get('http://publishedholding.gyms.software/');

        $response->assertOk();
        $response->assertSeeText('Published Holding');
        $response->assertSeeText('The new home of Published Holding');
        $response->assertSee('aria-label="Powered by gyms.software"', false);
        $response->assertDontSee('>gyms.software<', false);
        $response->assertDontSeeText('Tenant website root');
    }

    public function test_published_tenant_with_website_entitlement_renders_tenant_website_response(): void
    {
        config(['cluster.node_role' => 'admin']);

        $package = GymPackage::query()->create([
            'code' => 'website-entitled',
            'name' => 'Website Entitled',
            'description' => 'Website-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'website_enabled' => true,
            ],
            'limits' => [],
        ]);

        Gym::factory()->create([
            'subdomain' => 'publishedlive',
            'custom_domain' => null,
            'is_active' => true,
            'name' => 'Published Live',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'settings' => [
                'website' => [
                    'status' => 'published',
                    'template_key' => 'strength-studio',
                ],
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'gym_network_package_id' => null,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        $this->get('http://publishedlive.gyms.software/')
            ->assertOk()
            ->assertSee('data-template-key="strength"', false)
            ->assertSeeText('Published Live')
            ->assertDontSeeText('Tenant website root');
    }
}
