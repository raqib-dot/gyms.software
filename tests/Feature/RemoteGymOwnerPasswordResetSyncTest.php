<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Password;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class RemoteGymOwnerPasswordResetSyncTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function password_reset_on_admin_node_syncs_new_password_to_hosting_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        // The signed connector resolves the sending node's identity from the
        // server_nodes registry, so the admin node itself must be registered.
        $adminNode = ServerNode::query()->create([
            'name' => 'admin-node',
            'url' => 'https://admin.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('admin-token'),
            'api_token_encrypted' => encrypt('admin-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => true,
        ]);

        config()->set('cluster.node_id', (string) $adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $adminNode->uuid);

        $node = ServerNode::query()->create([
            'name' => 'client-eu-1',
            'url' => 'https://client-eu-1.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@example.test',
            'password' => Hash::make('OldPass#2026'),
        ]);

        $token = Password::broker()->createToken($owner);
        $newPassword = 'NewPass#2026';

        Http::fake([
            'https://client-eu-1.example.test/*' => Http::response([
                'success' => true,
            ], 200),
        ]);

        $response = $this->post(route('password.store'), [
            'token' => $token,
            'email' => $owner->email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
            'surface' => 'gym',
        ]);

        $response->assertRedirect(route('gym.login', absolute: false));
        $response->assertSessionHas('status');

        $owner = $owner->fresh();
        $this->assertTrue(Hash::check($newPassword, (string) $owner->password));

        Http::assertSent(function (HttpClientRequest $request) use ($gym, $owner, $newPassword): bool {
            if (!str_starts_with($request->url(), 'https://client-eu-1.example.test/api/internal/admin/gym-owner/action')) {
                return false;
            }

            return ($request['action'] ?? null) === 'admin_update'
                && ($request['gym_uuid'] ?? null) === $gym->uuid
                && ($request['owner_uuid'] ?? null) === $owner->uuid
                && ($request['password'] ?? null) === $newPassword
                && (($request['revoke_sessions'] ?? null) === true || (string) ($request['revoke_sessions'] ?? '') === '1');
        });
    }

    #[Test]
    public function password_reset_is_rejected_when_remote_password_sync_fails(): void
    {
        config()->set('cluster.node_role', 'admin');

        $node = ServerNode::query()->create([
            'name' => 'client-eu-2',
            'url' => 'https://client-eu-2.example.test',
            'region' => 'eu-west',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $oldPassword = 'OldPass#2026';
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner2@example.test',
            'password' => Hash::make($oldPassword),
        ]);

        $token = Password::broker()->createToken($owner);
        $newPassword = 'AnotherNewPass#2026';

        Http::fake([
            'https://client-eu-2.example.test/*' => Http::response([
                'success' => false,
                'message' => 'Node unavailable',
            ], 503),
        ]);

        $response = $this->from(route('password.reset', [
            'token' => $token,
            'email' => $owner->email,
            'surface' => 'gym',
        ]))->post(route('password.store'), [
            'token' => $token,
            'email' => $owner->email,
            'password' => $newPassword,
            'password_confirmation' => $newPassword,
            'surface' => 'gym',
        ]);

        $response->assertRedirect(route('password.reset', [
            'token' => $token,
            'email' => $owner->email,
            'surface' => 'gym',
        ]));
        $response->assertSessionHasErrors('email');

        $owner = $owner->fresh();
        $this->assertTrue(Hash::check($oldPassword, (string) $owner->password));
        $this->assertFalse(Hash::check($newPassword, (string) $owner->password));
    }

    #[Test]
    public function forgot_password_page_links_back_to_gym_login_when_using_gym_surface(): void
    {
        $response = $this->get(route('password.request', [
            'email' => 'owner@example.test',
            'surface' => 'gym',
        ], false));

        $response->assertOk();
        $response->assertSee('href="' . route('gym.login', absolute: false) . '"', false);
    }
}
