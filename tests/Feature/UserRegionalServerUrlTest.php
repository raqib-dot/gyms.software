<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class UserRegionalServerUrlTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_prefers_custom_domain_over_platform_subdomain_for_remote_gyms(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-eu'),
            'api_token_encrypted' => encrypt('token-eu'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
            'subdomain' => 'flexfitness',
            'custom_domain' => 'members.flexfitness.com',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->assertSame('https://members.flexfitness.com', $user->regionalServerUrl());
    }

    #[Test]
    public function it_falls_back_to_platform_subdomain_when_custom_domain_is_not_set(): void
    {
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::query()->create([
            'name' => 'Europe Node',
            'url' => 'https://europe-01.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token-eu'),
            'api_token_encrypted' => encrypt('token-eu'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
            'subdomain' => 'fit-hub',
            'custom_domain' => null,
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->assertSame('https://fit-hub.gyms.software', $user->regionalServerUrl());
    }
}

