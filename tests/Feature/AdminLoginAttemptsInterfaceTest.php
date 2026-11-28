<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminLoginAttemptsInterfaceTest extends TestCase
{
    use RefreshDatabase;

    /**
     * Register the current (admin) node in the cluster registry so the
     * ServerConnector can resolve a signing identity and deliver sync
     * requests to client nodes immediately instead of queueing them.
     */
    private function registerCurrentAdminNode(): ServerNode
    {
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

        return $adminNode;
    }

    #[Test]
    public function software_admin_can_view_login_attempts_index_and_detail_pages(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Iron Paradise Fitness',
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => 'member@example.test',
            'name' => 'Member One',
        ]);

        $attempt = LoginAttempt::query()->withoutGymScope()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'type' => LoginAttempt::TYPE_FAILED,
            'method' => LoginAttempt::METHOD_EMAIL,
            'status' => LoginAttempt::STATUS_FAILED,
            'email' => $member->email,
            'ip_address' => '203.0.113.10',
            'user_agent' => 'PHPUnit Browser',
            'device_type' => 'desktop',
            'failure_reason' => 'Invalid credentials',
            'failed_attempts' => 2,
            'context' => [
                'reason_code' => 'invalid_credentials',
                'path' => 'login',
                'auth_surface' => 'password_login',
                'proxy_type' => 'cloudflare',
                'cf_connecting_ip' => '203.0.113.10',
                'cf_ray' => '1234abcd-LHR',
                'cf_ipcountry' => 'GB',
                'ip_source' => 'cf_connecting_ip',
                'resolved_client_ip' => '203.0.113.10',
            ],
        ]);

        $index = $this->actingAs($admin)->get(route('admin.login-attempts.index'));

        $index->assertOk();
        $index->assertSee('id="admin-login-attempts-root"', false);

        $payload = $index->viewData('loginAttemptsPayload');

        $this->assertSame(1, $payload['stats']['total']);
        $this->assertSame(1, $payload['stats']['failed']);

        $row = collect($payload['attempts'])->firstWhere('id', $attempt->id);
        $this->assertNotNull($row);
        $this->assertSame('member@example.test', $row['account']['email']);
        $this->assertSame('203.0.113.10', $row['ip']);
        $this->assertSame('Invalid credentials', $row['failureReason']);
        $this->assertSame('cloudflare', $row['proxyType']);
        $this->assertSame('cf_connecting_ip', $row['ipSource']);
        $this->assertSame(
            route('admin.login-attempts.show', $attempt->id),
            $row['showUrl']
        );

        $detail = $this->actingAs($admin)->get(route('admin.login-attempts.show', $attempt->id));

        $detail->assertOk();
        $detail->assertSee('Login Attempt #' . $attempt->id);
        $detail->assertSee('invalid_credentials');
        $detail->assertSee('password_login');
        $detail->assertSee('CF-Connecting-IP');
        $detail->assertSee('1234abcd-LHR');
    }

    #[Test]
    public function software_admin_can_disable_and_reenable_ip_from_login_attempts(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $disable = $this->actingAs($admin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '198.51.100.44',
            'duration_minutes' => 120,
            'reason' => 'Repeated brute-force attempts',
        ]);

        $disable->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('login_ip_blocks', [
            'ip_address' => '198.51.100.44',
            'is_active' => true,
        ]);

        $block = LoginIpBlock::query()->where('ip_address', '198.51.100.44')->firstOrFail();

        $reenable = $this->actingAs($admin)->delete(route('admin.login-attempts.unblock-ip', $block->id));

        $reenable->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('login_ip_blocks', [
            'id' => $block->id,
            'is_active' => false,
        ]);
    }

    #[Test]
    public function block_and_unblock_actions_sync_to_all_client_nodes(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        ServerNode::query()->create([
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        ServerNode::query()->create([
            'name' => 'US Client Node',
            'url' => 'https://us-node.example.test',
            'region' => 'us-east',
            'api_token_hash' => bcrypt('us-token'),
            'api_token_encrypted' => encrypt('us-token'),
            'is_admin_node' => false,
            'status' => 'maintenance',
            'health_status' => 'degraded',
        ]);

        // ServerConnector signs each call with a nonce it also appends to the
        // query string (?__cn=&cn=), so a stub URL without the trailing wildcard
        // matches nothing and the request escapes to the real network.
        Http::fake([
            'https://eu-node.example.test/api/internal/security/ip-rules/sync*' => Http::response(['success' => true], 200),
            'https://us-node.example.test/api/internal/security/ip-rules/sync*' => Http::response(['success' => true], 200),
        ]);

        $disable = $this->actingAs($admin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '198.51.100.44',
            'duration_minutes' => 120,
            'reason' => 'Repeated brute-force attempts',
        ]);

        $disable->assertRedirect(route('admin.login-attempts.index'));

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/api/internal/security/ip-rules/sync')) {
                return false;
            }

            return data_get($request->data(), 'action') === 'block_upsert'
                && data_get($request->data(), 'ip_address') === '198.51.100.44'
                && data_get($request->data(), 'terminate_sessions') === true
                && data_get($request->data(), 'session_role') === null;
        });
        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'security_ip_rules_block_upsert',
            'endpoint' => '/api/internal/security/ip-rules/sync',
        ]);

        $block = LoginIpBlock::query()->where('ip_address', '198.51.100.44')->firstOrFail();

        $reenable = $this->actingAs($admin)->delete(route('admin.login-attempts.unblock-ip', $block->id));

        $reenable->assertRedirect(route('admin.login-attempts.index'));

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/api/internal/security/ip-rules/sync')) {
                return false;
            }

            return data_get($request->data(), 'action') === 'block_remove'
                && data_get($request->data(), 'ip_address') === '198.51.100.44';
        });
        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'security_ip_rules_block_remove',
            'endpoint' => '/api/internal/security/ip-rules/sync',
        ]);
    }

    #[Test]
    public function blocking_an_ip_terminates_active_admin_sessions_on_that_ip(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.table', 'sessions');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $targetAdmin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        DB::table('sessions')->insert([
            [
                'id' => 'blocked-ip-admin-session',
                'user_id' => $targetAdmin->id,
                'ip_address' => '198.51.100.44',
                'user_agent' => 'PHPUnit Browser',
                'payload' => 'test-payload',
                'last_activity' => now()->timestamp,
            ],
            [
                'id' => 'other-ip-admin-session',
                'user_id' => $targetAdmin->id,
                'ip_address' => '198.51.100.45',
                'user_agent' => 'PHPUnit Browser',
                'payload' => 'test-payload',
                'last_activity' => now()->timestamp,
            ],
        ]);

        $disable = $this->actingAs($admin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '198.51.100.44',
            'duration_minutes' => 120,
            'reason' => 'Terminate active attacker session',
        ]);

        $disable->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseMissing('sessions', [
            'id' => 'blocked-ip-admin-session',
        ]);
        $this->assertDatabaseHas('sessions', [
            'id' => 'other-ip-admin-session',
        ]);
    }

    #[Test]
    public function blocking_an_ip_terminates_active_admin_sessions_for_recent_admin_login_from_that_ip(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.table', 'sessions');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $targetAdmin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'target-admin@example.test',
        ]);

        LoginAttempt::query()->withoutGymScope()->create([
            'gym_id' => null,
            'user_id' => $targetAdmin->id,
            'type' => LoginAttempt::TYPE_LOGIN,
            'method' => LoginAttempt::METHOD_EMAIL,
            'status' => LoginAttempt::STATUS_SUCCESS,
            'email' => $targetAdmin->email,
            'ip_address' => '203.0.113.66',
            'failed_attempts' => 0,
        ]);

        DB::table('sessions')->insert([
            'id' => 'proxy-edge-ip-admin-session',
            'user_id' => $targetAdmin->id,
            'ip_address' => '172.68.10.11',
            'user_agent' => 'PHPUnit Browser',
            'payload' => 'test-payload',
            'last_activity' => now()->timestamp,
        ]);

        $disable = $this->actingAs($admin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '203.0.113.66',
            'duration_minutes' => 120,
            'reason' => 'Terminate active admin session behind proxy',
        ]);

        $disable->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseMissing('sessions', [
            'id' => 'proxy-edge-ip-admin-session',
        ]);
    }

    #[Test]
    public function blocking_an_ip_preserves_acting_admin_session_while_terminating_other_admin_sessions(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.table', 'sessions');

        $actingAdmin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'acting-admin@example.test',
        ]);

        $targetAdmin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'target-admin@example.test',
        ]);

        LoginAttempt::query()->withoutGymScope()->create([
            'gym_id' => null,
            'user_id' => $actingAdmin->id,
            'type' => LoginAttempt::TYPE_LOGIN,
            'method' => LoginAttempt::METHOD_EMAIL,
            'status' => LoginAttempt::STATUS_SUCCESS,
            'email' => $actingAdmin->email,
            'ip_address' => '203.0.113.66',
            'failed_attempts' => 0,
        ]);

        LoginAttempt::query()->withoutGymScope()->create([
            'gym_id' => null,
            'user_id' => $targetAdmin->id,
            'type' => LoginAttempt::TYPE_LOGIN,
            'method' => LoginAttempt::METHOD_EMAIL,
            'status' => LoginAttempt::STATUS_SUCCESS,
            'email' => $targetAdmin->email,
            'ip_address' => '203.0.113.66',
            'failed_attempts' => 0,
        ]);

        DB::table('sessions')->insert([
            [
                'id' => 'acting-admin-edge-session',
                'user_id' => $actingAdmin->id,
                'ip_address' => '172.68.10.11',
                'user_agent' => 'PHPUnit Browser',
                'payload' => 'test-payload',
                'last_activity' => now()->timestamp,
            ],
            [
                'id' => 'target-admin-edge-session',
                'user_id' => $targetAdmin->id,
                'ip_address' => '172.68.10.12',
                'user_agent' => 'PHPUnit Browser',
                'payload' => 'test-payload',
                'last_activity' => now()->timestamp,
            ],
        ]);

        $disable = $this->actingAs($actingAdmin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '203.0.113.66',
            'duration_minutes' => 120,
            'reason' => 'Terminate other sessions without logging out acting admin',
        ]);

        $disable->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('sessions', [
            'id' => 'acting-admin-edge-session',
        ]);
        $this->assertDatabaseMissing('sessions', [
            'id' => 'target-admin-edge-session',
        ]);
    }

    #[Test]
    public function software_admin_cannot_block_their_current_ip(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $response = $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.88',
                'CF-Ray' => 'selfblock123-LHR',
            ])
            ->post(route('admin.login-attempts.block-ip'), [
                'ip_address' => '198.51.100.88',
                'duration_minutes' => 120,
                'reason' => 'Should be refused for current admin IP',
            ]);

        $response->assertRedirect(route('admin.login-attempts.index'));
        $response->assertSessionHasErrors('ip_address');
        $this->assertDatabaseMissing('login_ip_blocks', [
            'ip_address' => '198.51.100.88',
            'is_active' => true,
        ]);
    }

    #[Test]
    public function blocking_admin_bypass_whitelisted_ip_preserves_admin_sessions(): void
    {
        config()->set('session.driver', 'database');
        config()->set('session.table', 'sessions');
        config()->set('security.auth.ip_blocking.admin_bypass_cidrs', ['198.51.100.99/32']);

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $targetAdmin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        DB::table('sessions')->insert([
            'id' => 'whitelisted-admin-session',
            'user_id' => $targetAdmin->id,
            'ip_address' => '198.51.100.99',
            'user_agent' => 'PHPUnit Browser',
            'payload' => 'test-payload',
            'last_activity' => now()->timestamp,
        ]);

        $response = $this->actingAs($admin)->post(route('admin.login-attempts.block-ip'), [
            'ip_address' => '198.51.100.99',
            'duration_minutes' => 120,
            'reason' => 'Block with admin bypass active',
        ]);

        $response->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('sessions', [
            'id' => 'whitelisted-admin-session',
        ]);
    }

    #[Test]
    public function whitelist_add_and_remove_actions_sync_to_all_client_nodes(): void
    {
        config()->set('cluster.node_role', 'admin');
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        ServerNode::query()->create([
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        Http::fake([
            'https://eu-node.example.test/api/internal/security/ip-rules/sync*' => Http::response(['success' => true], 200),
        ]);

        $add = $this->actingAs($admin)->post(route('admin.login-attempts.whitelist-ip'), [
            'cidr' => '203.0.113.0/24',
            'label' => 'Admin VPN',
            'expires_minutes' => 120,
        ]);

        $add->assertRedirect(route('admin.login-attempts.index'));

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/api/internal/security/ip-rules/sync')) {
                return false;
            }

            return data_get($request->data(), 'action') === 'whitelist_upsert'
                && data_get($request->data(), 'cidr') === '203.0.113.0/24'
                && data_get($request->data(), 'label') === 'Admin VPN';
        });
        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'security_ip_rules_whitelist_upsert',
            'endpoint' => '/api/internal/security/ip-rules/sync',
        ]);

        $entry = LoginIpWhitelist::query()->where('cidr', '203.0.113.0/24')->firstOrFail();

        $remove = $this->actingAs($admin)->delete(route('admin.login-attempts.unwhitelist-ip', $entry->id));

        $remove->assertRedirect(route('admin.login-attempts.index'));

        Http::assertSent(function ($request) {
            if (!str_contains($request->url(), '/api/internal/security/ip-rules/sync')) {
                return false;
            }

            return data_get($request->data(), 'action') === 'whitelist_remove'
                && data_get($request->data(), 'cidr') === '203.0.113.0/24';
        });
        $this->assertDatabaseHas('cluster_sync_jobs', [
            'event_type' => 'security_ip_rules_whitelist_remove',
            'endpoint' => '/api/internal/security/ip-rules/sync',
        ]);
    }

    #[Test]
    public function software_admin_can_manage_admin_whitelist_entries(): void
    {
        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $add = $this->actingAs($admin)->post(route('admin.login-attempts.whitelist-ip'), [
            'cidr' => '203.0.113.0/24',
            'label' => 'Admin VPN',
            'expires_minutes' => 120,
        ]);

        $add->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('login_ip_whitelists', [
            'cidr' => '203.0.113.0/24',
            'is_active' => true,
        ]);

        $entry = LoginIpWhitelist::query()->where('cidr', '203.0.113.0/24')->firstOrFail();

        $remove = $this->actingAs($admin)->delete(route('admin.login-attempts.unwhitelist-ip', $entry->id));

        $remove->assertRedirect(route('admin.login-attempts.index'));
        $this->assertDatabaseHas('login_ip_whitelists', [
            'id' => $entry->id,
            'is_active' => false,
        ]);
    }

    #[Test]
    public function non_admin_users_cannot_access_login_attempt_audit_pages(): void
    {
        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $response = $this->actingAs($owner)->get(route('admin.login-attempts.index'));

        $response->assertForbidden();
    }
}
