<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\ServerNode;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class PublicLegalPagesLayoutTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function legal_pages_do_not_render_sidebar_when_user_is_authenticated(): void
    {
        $user = User::factory()->create([
            'approved_at' => now(),
        ]);
        $this->seedAdminNode();

        $this->actingAs($user);

        foreach (['/en/privacy', '/en/terms', '/en/acceptable-use', '/en/contact'] as $uri) {
            $response = $this->get($uri);

            $response->assertOk();
            $response->assertDontSee('id="sidebar"', false);
            $response->assertDontSee('id="app-shell"', false);
        }
    }

    private function seedAdminNode(): void
    {
        config([
            'cluster.node_role' => 'admin',
            'cluster.admin_node_uuid' => 'public-legal-test-admin',
        ]);

        ServerNode::query()->create([
            'uuid' => 'public-legal-test-admin',
            'name' => 'Public Legal Test Admin',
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
}
