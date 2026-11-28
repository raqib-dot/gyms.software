<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class InternalAdminGymOwnerActionTest extends TestCase
{
    use RefreshDatabase;

    public function test_client_node_can_fetch_owner_profile_and_apply_admin_update_action(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create([
            'is_active' => false,
            'deactivated_at' => now(),
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => false,
            'approved_at' => null,
            'email_verified_at' => null,
        ]);
        $originalEmail = $owner->email;

        $profileResponse = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/profile', [
                'gym_uuid' => $gym->uuid,
                'owner_uuid' => $owner->uuid,
            ]);

        $profileResponse->assertOk()
            ->assertJson([
                'success' => true,
                'owner' => [
                    'uuid' => $owner->uuid,
                    'gym_uuid' => $gym->uuid,
                ],
            ]);

        $updateResponse = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'admin_update',
                'owner_uuid' => $owner->uuid,
                'name' => 'Updated Owner',
                'email' => $originalEmail,
                'phone' => '+44 7700 900123',
                'is_active' => true,
                'email_verified' => true,
                'password' => 'NewOwnerPass#2026',
            ]);

        $updateResponse->assertOk()
            ->assertJson([
                'success' => true,
                'owner' => [
                    'uuid' => $owner->uuid,
                    'is_active' => true,
                    'email' => $originalEmail,
                ],
            ]);

        $owner->refresh();
        $gym->refresh();
        $this->assertSame('Updated Owner', $owner->name);
        $this->assertSame($originalEmail, $owner->email);
        $this->assertSame('+44 7700 900123', $owner->phone);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertNotNull($owner->approved_at);
        $this->assertNotNull($owner->email_verified_at);
        $this->assertTrue(Hash::check('NewOwnerPass#2026', (string) $owner->password));
        $this->assertTrue((bool) $gym->is_active);
        $this->assertNull($gym->deactivated_at);
    }

    public function test_client_node_rejects_owner_email_change_via_admin_update_action(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);
        $originalEmail = $owner->email;

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'admin_update',
                'owner_uuid' => $owner->uuid,
                'email' => 'mutated-owner@example.test',
            ]);

        $response->assertStatus(422)
            ->assertJson([
                'success' => false,
                'message' => 'Gym owner email cannot be changed from this screen.',
            ]);

        $owner->refresh();
        $this->assertSame($originalEmail, $owner->email);
    }

    public function test_client_node_can_soft_delete_owner_via_admin_action(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'delete',
                'owner_uuid' => $owner->uuid,
            ]);

        $response->assertOk()->assertJson([
            'success' => true,
            'deleted' => true,
        ]);

        $this->assertSoftDeleted('users', [
            'id' => $owner->id,
        ]);
    }
}
