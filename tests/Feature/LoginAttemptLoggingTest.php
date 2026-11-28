<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\LoginAttempt;
use App\Models\LoginIpBlock;
use App\Models\LoginIpWhitelist;
use App\Models\ServerNode;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class LoginAttemptLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'app.url' => 'https://gyms.software',
            'cluster.admin_url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
            'cluster.node_role' => 'admin',
            'cluster.admin_hosts_tenants' => true,
        ]);
    }

    #[Test]
    public function failed_password_logins_store_reason_and_context_metadata(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'attempt-failed',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->withHeader('User-Agent', 'PHPUnit Browser')
            ->from($this->tenantUrl($gym, '/gym/login'))
            ->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ]);

        $response->assertRedirect($this->tenantUrl($gym, '/gym/login'));
        $this->assertGuest();

        $attempt = LoginAttempt::query()->withoutGymScope()->latest('id')->first();

        $this->assertNotNull($attempt);
        $this->assertSame(LoginAttempt::STATUS_FAILED, $attempt->status);
        $this->assertSame(LoginAttempt::TYPE_FAILED, $attempt->type);
        $this->assertSame('Invalid credentials', $attempt->failure_reason);
        $this->assertGreaterThanOrEqual(1, (int) $attempt->failed_attempts);
        $this->assertIsArray($attempt->context);
        $this->assertSame('invalid_credentials', $attempt->context['reason_code'] ?? null);
        $this->assertSame('password_login', $attempt->context['auth_surface'] ?? null);
        $this->assertSame('gym/login', $attempt->context['path'] ?? null);
        $this->assertNotEmpty($attempt->ip_address);
    }

    #[Test]
    public function successful_password_logins_are_recorded(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'attempt-success',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->withHeader('User-Agent', 'PHPUnit Browser')
            ->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $response->assertRedirect(route('gym.dashboard', absolute: false));
        $this->assertAuthenticatedAs($user);

        $attempt = LoginAttempt::query()
            ->withoutGymScope()
            ->where('user_id', $user->id)
            ->where('status', LoginAttempt::STATUS_SUCCESS)
            ->where('type', LoginAttempt::TYPE_LOGIN)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertSame($user->email, $attempt->email);
        $this->assertIsArray($attempt->context);
        $this->assertSame('password_login', $attempt->context['auth_surface'] ?? null);
        $this->assertSame('gym/login', $attempt->context['path'] ?? null);
    }

    #[Test]
    public function password_login_bootstraps_the_gym_timezone_before_logging(): void
    {
        $originalTimezone = (string) config('app.timezone', 'UTC');
        $originalDefaultTimezone = date_default_timezone_get();

        try {
            config(['app.timezone' => 'UTC']);
            date_default_timezone_set('UTC');

            $gym = Gym::factory()->create([
                'subdomain' => 'attempt-timezone',
                'timezone' => 'America/Los_Angeles',
            ]);

            $user = User::factory()->gymOwner()->create([
                'gym_id' => $gym->id,
                'password' => bcrypt('password'),
                'approved_at' => now(),
            ]);

            $this->from($this->tenantUrl($gym, '/gym/login'))->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])->assertRedirect($this->tenantUrl($gym, '/gym/login'));

            $this->assertSame('America/Los_Angeles', config('app.timezone'));
            $this->assertSame('America/Los_Angeles', date_default_timezone_get());
        } finally {
            config(['app.timezone' => $originalTimezone]);
            date_default_timezone_set($originalDefaultTimezone);
        }
    }

    #[Test]
    public function cloudflare_proxy_requests_store_cf_connecting_ip_as_client_ip(): void
    {
        config()->set('security.proxy.trust_cloudflare_headers', true);

        $gym = Gym::factory()->create([
            'subdomain' => 'attempt-cf',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.77',
                'CF-Ray' => 'abc12345-LHR',
                'CF-IPCountry' => 'GB',
            ])
            ->from($this->tenantUrl($gym, '/gym/login'))
            ->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'wrong-password',
            ])
            ->assertRedirect($this->tenantUrl($gym, '/gym/login'));

        $attempt = LoginAttempt::query()->withoutGymScope()->latest('id')->first();

        $this->assertNotNull($attempt);
        $this->assertSame('198.51.100.77', $attempt->ip_address);
        $this->assertSame('cloudflare', $attempt->context['proxy_type'] ?? null);
        $this->assertSame('cf_connecting_ip', $attempt->context['ip_source'] ?? null);
        $this->assertSame('198.51.100.77', $attempt->context['resolved_client_ip'] ?? null);
        $this->assertSame('172.68.10.11', $attempt->context['remote_addr'] ?? null);
    }

    #[Test]
    public function blocked_ip_cannot_attempt_login_until_reenabled_or_expired(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => 'attempt-blocked',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '198.51.100.20',
            'reason' => 'Manual security block',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.20',
                'CF-Ray' => 'xyz12345-LHR',
            ])
            ->from($this->tenantUrl($gym, '/gym/login'))
            ->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();

        $attempt = LoginAttempt::query()
            ->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_BLOCKED)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertSame('198.51.100.20', $attempt->ip_address);
    }

    #[Test]
    public function blocked_ip_terminates_existing_authenticated_session_on_next_request(): void
    {
        config()->set('security.proxy.trust_cloudflare_headers', true);

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '198.51.100.21',
            'reason' => 'Manual security block',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.21',
                'CF-Ray' => 'blocked123-LHR',
            ])
            ->get('/dashboard');

        $response->assertRedirect(route('admin.login'));
        $response->assertSessionHasErrors('email');
        $this->assertGuest();

        $attempt = LoginAttempt::query()
            ->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_BLOCKED)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertSame('198.51.100.21', $attempt->ip_address);
        $this->assertSame('session_terminated_ip_blocked', $attempt->context['reason_code'] ?? null);
        $this->assertSame('session_middleware', $attempt->context['auth_surface'] ?? null);
    }

    /**
     * The /admin/login surface only exists on the registered admin host
     * (route.surface:master): TenantHostResolver requires the admin node to
     * be present in server_nodes with cluster.admin_node_uuid pointing at it.
     */
    private function registerCurrentAdminNode(): ServerNode
    {
        $adminNode = ServerNode::query()->create([
            'uuid' => (string) \Illuminate\Support\Str::uuid(),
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
    public function admin_whitelist_entry_allows_software_admin_to_bypass_ip_block(): void
    {
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '203.0.113.42',
            'reason' => 'Temporary lockout',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        LoginIpWhitelist::query()->create([
            'cidr' => '203.0.113.42',
            'label' => 'Admin office IP',
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.42'])
            ->post($this->adminUrl('/admin/login'), [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    #[Test]
    public function hardcoded_admin_bypass_ip_allows_software_admin_login_when_ip_is_blocked(): void
    {
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '192.248.151.38',
            'reason' => 'Temporary lockout',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '192.248.151.38'])
            ->post($this->adminUrl('/admin/login'), [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    #[Test]
    public function forged_cloudflare_headers_do_not_get_a_blocked_ip_past_its_block(): void
    {
        // The origin answers requests that never went through Cloudflare, so
        // CF-Connecting-IP from outside Cloudflare's ranges is ignored.
        $gym = Gym::factory()->create([
            'subdomain' => 'attempt-forged-cf',
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '203.0.113.77',
            'reason' => 'Manual security block',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.77'])
            ->withHeaders([
                'CF-Connecting-IP' => '198.51.100.5',
                'CF-Ray' => 'forged123-LHR',
                'CF-IPCountry' => 'GB',
            ])
            ->from($this->tenantUrl($gym, '/gym/login'))
            ->post($this->tenantUrl($gym, '/gym/login'), [
                'email' => $user->email,
                'password' => 'password',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest();

        $attempt = LoginAttempt::query()
            ->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_BLOCKED)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertSame('203.0.113.77', $attempt->ip_address);
        $this->assertSame('direct', $attempt->context['proxy_type'] ?? null);
        $this->assertSame('remote_addr', $attempt->context['ip_source'] ?? null);
        // The forged header is still kept for whoever looks into the attempt.
        $this->assertSame('198.51.100.5', $attempt->context['cf_connecting_ip'] ?? null);
    }

    #[Test]
    public function forged_cf_connecting_ip_cannot_claim_the_hardcoded_admin_bypass_ip(): void
    {
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '203.0.113.78',
            'reason' => 'Temporary lockout',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.78'])
            ->withHeaders([
                'CF-Connecting-IP' => '192.248.151.38',
                'CF-Ray' => 'forged456-LHR',
            ])
            ->from($this->adminUrl('/admin/login'))
            ->post($this->adminUrl('/admin/login'), [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest('admin');
    }

    #[Test]
    public function a_cloudflare_worker_cannot_claim_the_hardcoded_admin_bypass_ip(): void
    {
        // A Worker in anyone's Cloudflare zone can reach the origin from a
        // Cloudflare address with a CF-Connecting-IP it chose. Its request is
        // judged by the edge address instead, and that address is blocked here.
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '172.68.10.11',
            'reason' => 'Temporary lockout',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Worker' => 'attacker.example',
                'CF-Connecting-IP' => '192.248.151.38',
                'CF-Ray' => 'worker123-LHR',
            ])
            ->from($this->adminUrl('/admin/login'))
            ->post($this->adminUrl('/admin/login'), [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $response->assertSessionHasErrors('email');
        $this->assertGuest('admin');

        $attempt = LoginAttempt::query()
            ->withoutGymScope()
            ->where('status', LoginAttempt::STATUS_BLOCKED)
            ->latest('id')
            ->first();

        $this->assertNotNull($attempt);
        $this->assertSame('172.68.10.11', $attempt->ip_address);
        $this->assertSame('cloudflare_worker', $attempt->context['proxy_type'] ?? null);
    }

    #[Test]
    public function hardcoded_admin_bypass_ip_still_bypasses_a_block_behind_cloudflare(): void
    {
        $this->registerCurrentAdminNode();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'password' => bcrypt('password'),
        ]);

        LoginIpBlock::query()->create([
            'ip_address' => '192.248.151.38',
            'reason' => 'Temporary lockout',
            'blocked_until' => now()->addMinutes(30),
            'is_active' => true,
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '172.68.10.11'])
            ->withHeaders([
                'CF-Connecting-IP' => '192.248.151.38',
                'CF-Ray' => 'bypass789-LHR',
            ])
            ->post($this->adminUrl('/admin/login'), [
                'email' => $admin->email,
                'password' => 'password',
            ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($admin, 'admin');
    }

    #[Test]
    public function blocked_ip_does_not_fallback_to_proxy_authentication_on_admin_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        LoginIpBlock::query()->create([
            'ip_address' => '198.51.100.90',
            'reason' => 'Manual security block',
            'blocked_until' => now()->addMinutes(60),
            'is_active' => true,
        ]);

        ServerNode::query()->create([
            'name' => 'EU Client Node',
            'url' => 'https://client-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('node-secret'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        Http::fake([
            'https://client-1.gyms.software/api/internal/auth/verify-credentials*' => Http::response([
                'success' => true,
                'user' => [
                    'uuid' => (string) \Illuminate\Support\Str::uuid(),
                    'email' => 'remote@example.test',
                    'name' => 'Remote User',
                    'role' => 'gym_owner',
                    'gym_uuid' => null,
                    'is_active' => true,
                ],
            ], 200),
        ]);

        $response = $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.90'])
            ->from($this->adminUrl('/auth/cluster/login'))
            ->post($this->adminUrl('/auth/cluster/login'), [
                'email' => 'remote@example.test',
                'password' => 'password',
            ]);

        $response->assertSessionHasErrors('email');
        $location = (string) $response->headers->get('Location', '');
        $this->assertStringNotContainsString('/auth/cluster/callback', $location);
        $this->assertGuest();
    }

    private function tenantUrl(Gym $gym, string $path): string
    {
        return 'https://' . $gym->subdomain . '.gyms.software' . $path;
    }

    private function adminUrl(string $path): string
    {
        return 'https://gyms.software' . $path;
    }
}
