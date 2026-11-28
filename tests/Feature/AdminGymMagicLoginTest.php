<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AdminGymMagicLoginTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_gyms_index_payload_exposes_clickable_hostname_server_and_sso_action(): void
    {
        $this->usePlatformBaseDomain();

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.gyms.index'));

        $response->assertOk();

        $payload = $this->adminGymsPayload($response->getContent());
        $row = $payload['table']['rows'][0];

        $this->assertSame('flexfitness.gyms.software', $row['hostname']);
        $this->assertSame('https://flexfitness.gyms.software', $row['hostnameUrl']);
        $this->assertSame('Europe-1', $row['server']);
        $this->assertArrayHasKey('ssoLogin', $row['actions']);
        $this->assertStringContainsString('/magic-login?expires=', $row['actions']['ssoLogin']);
    }

    public function test_admin_magic_login_redirects_to_tenant_callback_with_token_even_on_local_auth_strategy(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);
        $response = $this->actingAs($admin)->get($magicLink);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://flexfitness.gyms.software/auth/cluster/callback?token=', $location);
    }

    public function test_admin_magic_login_prefers_platform_subdomain_callback_when_custom_domain_is_also_present(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
            'custom_domain' => 'media.flexfitness.example',
            'server_node_id' => $node->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);
        $response = $this->actingAs($admin)->get($magicLink);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://flexfitness.gyms.software/auth/cluster/callback?token=', $location);
    }

    public function test_admin_magic_login_signed_route_can_generate_json_url_for_react_modal(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);
        $response = $this->actingAs($admin)->getJson($magicLink);

        $response->assertOk();
        $response->assertJsonStructure(['loginUrl', 'tenantUrl', 'targetUrl', 'expiresAt', 'expiresIn', 'audit']);
        $response->assertJsonPath('tenantUrl', 'https://flexfitness.gyms.software');
        $this->assertStringStartsWith(
            'https://flexfitness.gyms.software/auth/cluster/callback?token=',
            (string) $response->json('loginUrl')
        );
    }

    /**
     * Inside the gym everything the admin does is saved under the owner's
     * name, so the admin node keeps a row naming the admin who went in.
     */
    public function test_admin_magic_login_records_which_admin_signed_in_to_which_gym(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'email' => 'support-agent@gyms.software',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);

        $this->actingAs($admin)->getJson($magicLink)
            ->assertOk()
            ->assertJsonPath('audit.logged', true)
            ->assertJsonPath('audit.actingAdminId', $admin->id);

        $this->actingAs($admin)->get($magicLink)->assertRedirect();

        $rows = AuditLog::query()->where('event', 'admin_magic_login')->get();
        $this->assertCount(2, $rows, 'Every sign-in gets its own row.');

        $row = $rows->first();
        $this->assertSame($admin->id, (int) $row->user_id);
        $this->assertSame($gym->id, (int) $row->gym_id);
        $this->assertSame(Gym::class, $row->auditable_type);
        $this->assertSame($gym->id, (int) $row->auditable_id);
        $this->assertSame('support-agent@gyms.software', $row->new_values['admin_email']);
        $this->assertSame('owner@flexfitness.gyms.software', $row->new_values['owner_email']);
        $this->assertNotEmpty($row->new_values['token_id']);
        $this->assertNotSame($rows->first()->new_values['token_id'], $rows->last()->new_values['token_id']);
    }

    /**
     * The admin views sign this route relatively, and plain `signed` middleware
     * validates the absolute URL — so every magic login came back "Invalid
     * signature." while these tests, which signed absolutely, stayed green.
     * Drive the exact URL the page hands the browser.
     */
    public function test_the_url_the_gym_view_emits_passes_signature_validation(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $payload = $this->actingAs($admin)
            ->get(route('admin.gyms.show', $gym))
            ->assertOk()
            ->viewData('adminGymViewPayload');

        $magicLink = (string) ($payload['routes']['magicLogin'] ?? '');
        $this->assertNotSame('', $magicLink, 'The gym view must offer a magic login URL.');
        $this->assertStringStartsNotWith('http', $magicLink, 'The view emits a relative URL.');

        $this->actingAs($admin)
            ->getJson($magicLink)
            ->assertOk()
            ->assertJsonPath('tenantUrl', 'https://flexfitness.gyms.software');
    }

    /**
     * The signed link in the page payload dies ten minutes after the page
     * loads. The modal strips the query string and POSTs the same path, which
     * must work on the admin session alone however long the page was open.
     */
    public function test_the_modal_can_still_generate_a_link_after_the_page_link_expired(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);

        $this->travel(11)->minutes();

        $this->actingAs($admin)->getJson($magicLink)->assertForbidden();

        $response = $this->actingAs($admin)->postJson(strtok($magicLink, '?'));

        $response->assertOk();
        $response->assertJsonPath('tenantUrl', 'https://flexfitness.gyms.software');
        $response->assertJsonPath('audit.actingAdminId', $admin->id);
        $this->assertStringStartsWith(
            'https://flexfitness.gyms.software/auth/cluster/callback?token=',
            (string) $response->json('loginUrl')
        );
        $this->assertSame(1, AuditLog::query()->where('event', 'admin_magic_login')->count());
    }

    public function test_generating_a_magic_login_link_by_post_needs_an_admin(): void
    {
        $this->usePlatformBaseDomain();

        $gym = Gym::factory()->create(['subdomain' => 'flexfitness']);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->postJson(route('admin.gyms.magic-login', $gym, false))
            ->assertForbidden();

        $this->assertSame(0, AuditLog::query()->where('event', 'admin_magic_login')->count());
    }

    public function test_a_tampered_magic_login_url_is_still_rejected(): void
    {
        $this->usePlatformBaseDomain();

        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subdomain' => 'flexfitness']);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);

        $this->actingAs($admin)
            ->get($magicLink.'&tampered=1')
            ->assertForbidden();
    }

    public function test_admin_magic_login_rejects_unapproved_owner_account(): void
    {
        $this->usePlatformBaseDomain();
        config()->set('cluster.auth_strategy', 'local');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
        ]);

        $node = ServerNode::query()->create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu',
            'api_token_hash' => Hash::make('node-token'),
            'api_token_encrypted' => encrypt('node-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness Gym',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'email' => 'owner@flexfitness.gyms.software',
            'approved_at' => null,
            'is_active' => true,
        ]);

        $magicLink = URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false);
        $response = $this->actingAs($admin)->get($magicLink);

        $response->assertRedirect(route('admin.gyms.index'));
        $response->assertSessionHas('error', 'Magic login is blocked until the gym owner is approved.');
    }

    public function test_validate_auth_token_allows_admin_magic_login_tokens_when_legacy_sso_is_disabled(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.auth_strategy', 'local');

        $this->withoutMiddleware();

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $magicToken = encrypt([
            'admin_magic_login' => true,
            'token_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'role' => $owner->role,
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(2)->timestamp,
            'nonce' => Str::random(24),
        ]);

        $magicResponse = $this->postJson('/api/internal/auth/validate-token', [
            'token' => $magicToken,
        ]);

        $magicResponse->assertOk();
        $magicResponse->assertJsonPath('success', true);
        $magicResponse->assertJsonPath('user.id', $owner->id);

        $normalToken = encrypt([
            'token_id' => (string) Str::uuid(),
            'user_id' => $owner->id,
            'role' => $owner->role,
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(2)->timestamp,
            'nonce' => Str::random(24),
        ]);

        $normalResponse = $this->postJson('/api/internal/auth/validate-token', [
            'token' => $normalToken,
        ]);

        $normalResponse->assertStatus(409);
        $normalResponse->assertJsonPath('success', false);
        $normalResponse->assertJsonPath('message', 'Legacy token validation is disabled.');
    }

    public function test_cluster_callback_still_processes_magic_login_token_when_auth_strategy_is_local(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.auth_strategy', 'local');

        $targetGym = Gym::factory()->create();

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('successful')->once()->andReturnTrue();
        $responseMock->shouldReceive('json')->with('success')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('user')->andReturn([
            'uuid' => (string) Str::uuid(),
            'name' => 'Flex Owner',
            'first_name' => 'Flex',
            'last_name' => 'Owner',
            'email' => 'owner@flexfitness.gyms.software',
            'role' => 'gym_owner',
            'gym_uuid' => $targetGym->uuid,
            'is_active' => true,
        ]);

        $connectorMock = Mockery::mock(ServerConnector::class);
        $connectorMock->shouldReceive('postToAdmin')
            ->once()
            ->with(
                '/api/internal/auth/validate-token',
                Mockery::on(fn (array $payload): bool => isset($payload['token']) && is_string($payload['token']))
            )
            ->andReturn($responseMock);

        $this->app->instance(ServerConnector::class, $connectorMock);

        $token = encrypt([
            'admin_magic_login' => true,
            'token_id' => (string) Str::uuid(),
            'issued_at' => now()->timestamp,
            'expires_at' => now()->addMinutes(2)->timestamp,
            'nonce' => Str::random(24),
        ]);

        $response = $this->get('/auth/cluster/callback?token=' . urlencode($token));

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();
    }

    /**
     * @return array<string, mixed>
     */
    private function adminGymsPayload(string $html): array
    {
        $this->assertMatchesRegularExpression(
            '/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gyms-props")[^>]*>\s*(.*?)\s*<\/script>/s',
            $html,
        );

        preg_match('/<script\b(?=[^>]*\bnonce="[^"]+")(?=[^>]*\btype="application\/json")(?=[^>]*\bid="admin-gyms-props")[^>]*>\s*(.*?)\s*<\/script>/s', $html, $matches);

        return json_decode($matches[1], true, flags: JSON_THROW_ON_ERROR);
    }

    private function usePlatformBaseDomain(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
    }
}
