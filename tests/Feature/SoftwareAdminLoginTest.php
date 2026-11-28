<?php

namespace Tests\Feature;

use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class SoftwareAdminLoginTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function software_admin_can_login_without_prior_approval(): void
    {
        config()->set('app.url', 'https://gyms.software');
        config()->set('cluster.admin_url', 'https://gyms.software');
        config()->set('cluster.node_role', 'admin');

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

        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        $user = User::factory()->create([
            'gym_id' => null,
            'role' => 'software_admin',
            'password' => bcrypt('password'),
            'approved_at' => null,
        ]);

        $token = 'test-csrf-token';

        $response = $this->withSession(['_token' => $token])->post('https://gyms.software/admin/login', [
            '_token' => $token,
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }
}
