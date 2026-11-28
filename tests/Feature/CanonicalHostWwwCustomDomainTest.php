<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class CanonicalHostWwwCustomDomainTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);

        $adminNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin Node',
            'url' => 'https://gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'is_admin_node' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);
    }

    public function test_www_custom_domain_is_served_instead_of_bounced_to_an_apex_no_gym_owns(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'www.flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://www.flexgym.co.uk/gym/login')->assertOk();
    }

    public function test_platform_subdomain_of_a_www_custom_domain_gym_lands_on_the_www_host(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'www.flexgym.co.uk',
            'custom_domain_live_host' => 'www.flexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://flexgym.gyms.software/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://www.flexgym.co.uk/gym/login');
    }

    public function test_www_in_front_of_an_apex_custom_domain_still_redirects_to_the_apex(): void
    {
        Gym::factory()->create([
            'subdomain' => 'apexgym',
            'custom_domain' => 'apexgym.co.uk',
            'is_active' => true,
        ]);

        $this->get('https://www.apexgym.co.uk/gym/login')
            ->assertStatus(301)
            ->assertRedirect('https://apexgym.co.uk/gym/login');
    }

    public function test_apex_of_a_www_custom_domain_lands_on_the_www_host(): void
    {
        Gym::factory()->create([
            'subdomain' => 'flexgym',
            'custom_domain' => 'www.flexgym.co.uk',
            'custom_domain_live_host' => 'www.flexgym.co.uk',
            'is_active' => true,
        ]);

        // Visitors who type the bare domain, and links we used to redirect
        // there, must reach the gym rather than a dead host.
        $this->get('https://flexgym.co.uk/gym/login?x=1')
            ->assertStatus(301)
            ->assertRedirect('https://www.flexgym.co.uk/gym/login?x=1');
    }

    public function test_a_www_custom_domain_on_our_own_domain_does_not_take_over_the_platform(): void
    {
        Gym::factory()->create([
            'subdomain' => 'claimgym',
            'custom_domain' => 'www.gyms.software',
            'is_active' => true,
        ]);

        $this->get('https://gyms.software/admin/login')->assertOk();
    }

    public function test_www_platform_host_still_redirects_to_the_bare_domain(): void
    {
        $this->get('https://www.gyms.software/admin/login')
            ->assertStatus(301)
            ->assertRedirect('https://gyms.software/admin/login');
    }
}
