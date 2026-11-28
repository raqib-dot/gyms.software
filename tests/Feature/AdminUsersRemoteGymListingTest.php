<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminUsersRemoteGymListingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function admin_users_index_does_not_fetch_remote_node_user_directory(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $remoteNode = ServerNode::query()->create([
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Remote Gym',
            'server_node_id' => $remoteNode->id,
        ]);

        Http::fake();

        $response = $this->actingAs($admin)
            ->get(route('admin.users.index', [
                'gym_id' => $gym->id,
            ]));

        $response->assertOk();
        $response->assertSee('No users found');

        Http::assertNothingSent();
    }
}
