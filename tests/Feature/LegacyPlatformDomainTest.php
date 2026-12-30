<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * gyms.software after the move to gym.software: page visits move across,
 * webhooks, form posts and kiosk API calls are answered on the old name.
 */
class LegacyPlatformDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gym.software',
            'app.url' => 'https://gym.software',
            'cluster.cloudflare.base_domain' => 'gym.software',
            'cluster.legacy_base_domains' => ['gyms.software'],
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gym.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        // Probes that run through the web middleware group, where the
        // canonical-host redirect lives, and say which gym (if any) they saw.
        $probe = static fn () => response('served:'.(string) optional(app(\App\Support\TenantHostContext::class)->gym)->subdomain);
        Route::middleware('web')->post('/_legacy-probe', $probe);
        Route::middleware('web')->get('/api/_legacy-probe', $probe);
    }

    public function test_old_apex_page_visit_moves_to_the_same_path_on_the_new_domain(): void
    {
        $this->get('https://gyms.software/admin/login?ref=old')
            ->assertStatus(301)
            ->assertRedirect('https://gym.software/admin/login?ref=old');
    }

    public function test_old_www_host_moves_straight_to_the_new_apex(): void
    {
        $this->get('https://www.gyms.software/admin/login')
            ->assertStatus(301)
            ->assertRedirect('https://gym.software/admin/login');
    }

    public function test_old_gym_subdomain_moves_to_the_new_gym_subdomain(): void
    {
        Gym::factory()->create(['subdomain' => 'flexgym', 'custom_domain' => null, 'is_active' => true]);

        $this->get('https://flexgym.gyms.software/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://flexgym.gym.software/gym/login');
    }

    public function test_old_gym_subdomain_of_a_live_custom_domain_goes_to_the_custom_domain(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'flexgym.co.uk',
            'custom_domain_live_host' => 'flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://flexgym.gyms.software/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://flexgym.co.uk/gym/login');
    }

    public function test_posts_on_the_old_names_are_served_where_they_land(): void
    {
        Gym::factory()->create(['subdomain' => 'flexgym', 'custom_domain' => null, 'is_active' => true]);

        $this->withoutMiddleware(\Illuminate\Foundation\Http\Middleware\VerifyCsrfToken::class);

        $this->post('https://gyms.software/_legacy-probe')->assertOk()->assertSeeText('served:');
        $this->post('https://flexgym.gyms.software/_legacy-probe')->assertOk()->assertSeeText('served:flexgym');
    }

    public function test_kiosk_api_calls_on_the_old_gym_subdomain_are_served_where_they_land(): void
    {
        Gym::factory()->create(['subdomain' => 'flexgym', 'custom_domain' => null, 'is_active' => true]);

        $this->get('https://flexgym.gyms.software/api/_legacy-probe')->assertOk()->assertSeeText('served:flexgym');
    }

    public function test_without_a_legacy_domain_set_the_old_name_is_not_the_platform(): void
    {
        config(['cluster.legacy_base_domains' => []]);

        Gym::factory()->create(['subdomain' => 'flexgym', 'custom_domain' => null, 'is_active' => true]);

        $this->get('https://flexgym.gyms.software/api/_legacy-probe')->assertDontSeeText('served:flexgym');
    }
}
