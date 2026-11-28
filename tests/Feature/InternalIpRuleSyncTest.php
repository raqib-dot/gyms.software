<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\LoginIpWhitelist;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InternalIpRuleSyncTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function client_node_sync_endpoint_applies_block_and_terminates_matching_sessions(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('session.driver', 'database');
        config()->set('session.table', 'sessions');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        DB::table('sessions')->insert([
            'id' => 'client-node-admin-session',
            'user_id' => $admin->id,
            'ip_address' => '198.51.100.210',
            'user_agent' => 'PHPUnit Browser',
            'payload' => 'test-payload',
            'last_activity' => now()->timestamp,
        ]);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/security/ip-rules/sync', [
                'action' => 'block_upsert',
                'ip_address' => '198.51.100.210',
                'reason' => 'Synced block from admin node',
                'blocked_until' => now()->addMinutes(30)->toIso8601String(),
                'terminate_sessions' => true,
                'session_role' => 'software_admin',
            ]);

        $response->assertOk()->assertJson(['success' => true, 'action' => 'block_upsert']);
        $this->assertDatabaseHas('login_ip_blocks', [
            'ip_address' => '198.51.100.210',
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('sessions', [
            'id' => 'client-node-admin-session',
        ]);
    }

    #[Test]
    public function client_node_sync_endpoint_upserts_and_removes_admin_whitelist_entries(): void
    {
        config()->set('cluster.node_role', 'client');

        $upsert = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/security/ip-rules/sync', [
                'action' => 'whitelist_upsert',
                'cidr' => '203.0.113.0/24',
                'label' => 'Synced admin vpn',
                'expires_at' => now()->addMinutes(90)->toIso8601String(),
            ]);

        $upsert->assertOk()->assertJson(['success' => true, 'action' => 'whitelist_upsert']);
        $this->assertDatabaseHas('login_ip_whitelists', [
            'cidr' => '203.0.113.0/24',
            'is_active' => true,
            'label' => 'Synced admin vpn',
        ]);

        $remove = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/security/ip-rules/sync', [
                'action' => 'whitelist_remove',
                'cidr' => '203.0.113.0/24',
            ]);

        $remove->assertOk()->assertJson(['success' => true, 'action' => 'whitelist_remove']);

        $entry = LoginIpWhitelist::query()->where('cidr', '203.0.113.0/24')->firstOrFail();
        $this->assertFalse((bool) $entry->is_active);
    }
}

