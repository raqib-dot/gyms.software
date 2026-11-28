<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class AdminUserRemoteSyncQueueTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function remote_user_update_is_blocked_from_admin_users_screen(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.node_id', 'c8a1197c-0061-40de-98d0-867cdfc212a8');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'uuid' => 'b3aaf1b5-77e3-4fd2-a21f-9dac6b568435',
            'name' => 'europe-1',
            'url' => 'https://europe-1.example.test',
            'region' => 'eu',
            'api_token_hash' => Hash::make('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $user = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member@example.test',
            'name' => 'Remote Member',
        ]);

        $response = $this->actingAs($admin)->put(route('admin.users.update', $user), [
            'name' => 'Remote Member Updated',
            'email' => 'member@example.test',
            'role' => 'member',
            'gym_id' => $gym->id,
            'is_active' => true,
            'email_verified' => true,
        ]);

        $response->assertRedirect(route('admin.users.show', $user));
        $response->assertSessionHas('error');

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'name' => 'Remote Member',
        ]);

        $this->assertDatabaseCount('cluster_sync_jobs', 0);
    }
}
