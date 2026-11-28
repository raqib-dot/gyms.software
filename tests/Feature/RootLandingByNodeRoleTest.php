<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RootLandingByNodeRoleTest extends TestCase
{
    #[Test]
    public function admin_node_shows_marketing_homepage(): void
    {
        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'root-landing-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'root-landing-test-admin',
            'name' => 'Root Landing Test Admin',
            'url' => 'https://gyms.software',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => true,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 100,
        ]);

        $response = $this->get('https://gyms.software/en');

        $response->assertOk();
        $response->assertSee('<title>Gym Management Software for Gym Owners | Gyms Software</title>', false);
        $response->assertSeeText('Run a more professional gym.');
        $response->assertSeeText('Starting today.');
    }

    #[Test]
    public function client_node_unknown_root_host_returns_not_found(): void
    {
        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.node_role' => 'client',
        ]);

        $response = $this->get('http://localhost/');

        $response->assertNotFound();
    }
}
