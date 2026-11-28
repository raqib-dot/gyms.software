<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class AdminNodeLoginRestrictionTest extends TestCase
{
    use RefreshDatabase;

    private ServerNode $adminNode;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'cluster.auth_strategy' => 'legacy_sso',
            'cluster.admin_url' => 'https://gyms.software',
            'app.url' => 'https://gyms.software',
            'cluster.cloudflare.base_domain' => 'gyms.software',
        ]);

        $this->adminNode = ServerNode::query()->create([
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

        config()->set('cluster.node_id', (string) $this->adminNode->uuid);
        config()->set('cluster.admin_node_uuid', (string) $this->adminNode->uuid);
    }

    #[Test]
    public function gym_user_cannot_login_on_admin_node_when_admin_does_not_host_tenants()
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->from($this->adminUrl('/auth/cluster/login'))
            ->post($this->adminUrl('/auth/cluster/login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect($this->adminUrl('/auth/cluster/login'));
        $this->assertGuest();

        $response->assertSessionHasErrors([
            'email' => 'This account cannot sign in on the admin node. Please sign in on your regional server: https://europe-1.gyms.software.',
        ]);
    }

    #[Test]
    public function software_admin_can_login_on_admin_node_even_when_admin_does_not_host_tenants()
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $user = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $response = $this->post($this->adminUrl('/admin/login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticatedAs($user, 'admin');
    }

    #[Test]
    public function pre_onboarding_owner_can_resume_registration_from_master_host_gym_login(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => null,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => null,
            'is_active' => false,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => now(),
            'onboarding_checkout_completed_at' => null,
        ]);

        $response = $this->post($this->adminUrl('/gym/login'), [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('register.packages.show', absolute: false));
        $this->assertAuthenticatedAs($owner);
    }

    #[Test]
    public function approved_owner_an_admin_made_by_hand_signs_in_without_being_sent_to_the_package_step(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        // Never went through the signup wizard, so the package step answers
        // 403 to them: sign-in must not land them on it.
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
        ]);

        $response = $this->post($this->adminUrl('/gym/login'), [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('gym.login.host', absolute: false));
        $this->assertAuthenticatedAs($owner);

        $this->get($this->adminUrl('/gym/host'))->assertOk();
    }

    #[Test]
    public function provisioned_owner_logging_in_from_master_host_gym_login_is_redirected_to_owner_handoff_page(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $response = $this->post($this->adminUrl('/gym/login'), [
            'email' => $owner->email,
            'password' => 'password',
        ]);

        $response->assertRedirect(route('gym.login.host', absolute: false));
        $this->assertAuthenticatedAs($owner);
    }

    #[Test]
    public function remote_owner_without_central_record_can_reach_master_host_handoff_in_local_auth_mode(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('successful')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('success')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('message')->andReturnNull();
        $responseMock->shouldReceive('json')->with('user')->andReturn([
            'uuid' => (string) Str::uuid(),
            'name' => 'Flex Fitness Owner',
            'first_name' => 'Flex',
            'last_name' => 'Owner',
            'email' => 'owner@flexfitness.test',
            'role' => 'gym_owner',
            'gym_uuid' => $gym->uuid,
            'gym_name' => 'Flex Fitness',
            'host_url' => 'https://flexfitness.gyms.software',
            'is_active' => true,
            'two_factor_enabled' => false,
        ]);

        $connectorMock = Mockery::mock(ServerConnector::class);
        $connectorMock->shouldReceive('postToNode')
            ->andReturn($responseMock);

        $this->app->instance(ServerConnector::class, $connectorMock);

        $response = $this->from($this->adminUrl('/gym/login'))
            ->post($this->adminUrl('/gym/login'), [
                'email' => 'owner@flexfitness.test',
                'password' => 'password',
            ]);

        $response->assertRedirect(route('gym.login.host', absolute: false));
        $this->assertGuest();

        $handoffResponse = $this->get($this->adminUrl('/gym/host'));

        $handoffResponse->assertOk();
        $handoffResponse->assertSee('Flex Fitness');
        $handoffResponse->assertSee('https://flexfitness.gyms.software');
    }

    #[Test]
    public function remote_owner_handoff_prefers_gym_host_over_node_url_when_proxy_payload_has_no_host_url(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.admin_hosts_tenants', false);
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('successful')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('success')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('message')->andReturnNull();
        $responseMock->shouldReceive('json')->with('user')->andReturn([
            'uuid' => (string) Str::uuid(),
            'name' => 'Flex Fitness Owner',
            'first_name' => 'Flex',
            'last_name' => 'Owner',
            'email' => 'owner@flexfitness.test',
            'role' => 'gym_owner',
            'gym_uuid' => $gym->uuid,
            'gym_name' => 'Flex Fitness',
            'host_url' => null,
            'is_active' => true,
            'two_factor_enabled' => false,
        ]);

        $connectorMock = Mockery::mock(ServerConnector::class);
        $connectorMock->shouldReceive('postToNode')
            ->andReturn($responseMock);

        $this->app->instance(ServerConnector::class, $connectorMock);

        $response = $this->from($this->adminUrl('/gym/login'))
            ->post($this->adminUrl('/gym/login'), [
                'email' => 'owner@flexfitness.test',
                'password' => 'password',
            ]);

        $response->assertRedirect(route('gym.login.host', absolute: false));

        $handoffResponse = $this->get($this->adminUrl('/gym/host'));

        $handoffResponse->assertOk();
        $handoffResponse->assertSee('https://flexfitness.gyms.software');
        $handoffResponse->assertDontSee('https://europe-1.gyms.software');
    }

    #[Test]
    public function master_host_gym_login_rejects_non_owner_accounts(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
        ]);

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->from($this->adminUrl('/gym/login'))
            ->post($this->adminUrl('/gym/login'), [
                'email' => $trainer->email,
                'password' => 'password',
            ]);

        $response->assertRedirect($this->adminUrl('/gym/login'));
        $response->assertSessionHasErrors([
            'email' => 'This sign-in page is only for gym owners. Please use your gym URL to sign in.',
        ]);
        $this->assertGuest();
    }

    #[Test]
    public function owner_handoff_page_shows_the_gym_host_on_the_master_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'server_node_id' => $node->id,
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $response = $this->actingAs($owner)->get($this->adminUrl('/gym/host'));

        $response->assertOk();
        $response->assertSee('Flex Fitness');
        $response->assertSee('https://flexfitness.gyms.software');
    }

    #[Test]
    public function approved_gym_user_can_continue_cluster_sso_login_flow_on_admin_node(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->withSession([
            'cluster_redirect_url' => $node->url,
        ])->post($this->adminUrl('/auth/cluster/login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringContainsString('/auth/cluster/issue-token?redirect_url=', $location);
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function approved_gym_user_cluster_sso_flow_normalizes_www_redirect_host(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', false);

        $node = ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => $node->id,
        ]);

        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $response = $this->withSession([
            'cluster_redirect_url' => 'https://www.europe-1.gyms.software',
        ])->post($this->adminUrl('/auth/cluster/login'), [
            'email' => $user->email,
            'password' => 'password',
        ]);

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringContainsString(
            'redirect_url=https%3A%2F%2Feurope-1.gyms.software',
            $location
        );
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function gym_user_is_logged_out_on_admin_node_after_issue_token_redirect()
    {
        $user = User::factory()->gymOwner()->create([
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->get('/auth/cluster/issue-token?redirect_url=https://mumbai-1.gyms.software');

        $response->assertRedirect();

        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://mumbai-1.gyms.software/auth/cluster/callback?token=', $location);

        $this->assertGuest();
    }

    #[Test]
    public function software_admin_stays_logged_in_on_admin_node_after_issue_token_redirect()
    {
        $user = User::factory()->softwareAdmin()->create([
            'password' => bcrypt('password'),
        ]);

        $this->actingAs($user);

        $response = $this->get('/auth/cluster/issue-token?redirect_url=https://mumbai-1.gyms.software');

        $response->assertRedirect();
        $this->assertAuthenticatedAs($user);
    }

    #[Test]
    public function issue_token_normalizes_www_redirect_host_to_registered_client_node_url(): void
    {
        ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $user = User::factory()->gymOwner()->create([
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        $this->actingAs($user);

        $response = $this->get('/auth/cluster/issue-token?redirect_url=https://www.europe-1.gyms.software');

        $response->assertRedirect();

        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://europe-1.gyms.software/auth/cluster/callback?token=', $location);
    }

    #[Test]
    public function issue_token_route_bypasses_tenant_scope_for_cluster_auth_handoff(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);

        $gym = Gym::factory()->create();
        $user = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'password' => bcrypt('password'),
            'approved_at' => now(),
        ]);

        // Simulate a remote-tenant shadow-user state where tenant scoping would
        // otherwise reject the session before cluster token issuance.
        $gym->delete();

        $this->actingAs($user);

        $response = $this->get('/auth/cluster/issue-token?redirect_url=https://europe-1.gyms.software');

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith('https://europe-1.gyms.software/auth/cluster/callback?token=', $location);
        $this->assertGuest();
    }

    #[Test]
    public function client_node_cluster_redirect_to_admin_normalizes_www_redirect_url(): void
    {
        config()->set('cluster.node_role', 'client');
        config()->set('cluster.admin_url', 'https://gyms.software');
        config()->set('app.url', 'https://www.europe-1.gyms.software');

        ServerNode::create([
            'name' => 'Europe-1',
            'url' => 'https://europe-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'is_admin_node' => false,
            'status' => 'active',
        ]);

        $firstHop = $this->get('https://www.europe-1.gyms.software/auth/cluster/redirect');
        $firstHop->assertStatus(301);
        $firstHop->assertRedirect('https://europe-1.gyms.software/auth/cluster/redirect');

        $secondHop = $this->get('https://europe-1.gyms.software/auth/cluster/redirect');
        $secondHop->assertRedirect();
        $location = $secondHop->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertSame(
            'https://gyms.software/auth/cluster/login?redirect_url=https%3A%2F%2Feurope-1.gyms.software',
            $location
        );
    }

    #[Test]
    public function cluster_callback_syncs_existing_local_user_gym_assignment_from_validated_payload(): void
    {
        config()->set('cluster.node_role', 'client');

        $targetGym = Gym::factory()->create();
        $otherGym = Gym::factory()->create();

        $userUuid = (string) Str::uuid();
        $localUser = User::factory()->gymOwner()->create([
            'uuid' => $userUuid,
            'email' => 'ironparadise@gyms.software',
            'gym_id' => $otherGym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $responseMock = Mockery::mock(Response::class);
        $responseMock->shouldReceive('successful')->once()->andReturnTrue();
        $responseMock->shouldReceive('json')->with('success')->andReturnTrue();
        $responseMock->shouldReceive('json')->with('user')->andReturn([
            'uuid' => $userUuid,
            'name' => 'Iron Paradise',
            'first_name' => 'Iron',
            'last_name' => 'Paradise',
            'email' => 'ironparadise@gyms.software',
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

        $response = $this->get('/auth/cluster/callback?token=test-token');

        $response->assertRedirect('/dashboard');
        $this->assertAuthenticated();

        $localUser->refresh();
        $this->assertSame($targetGym->id, $localUser->gym_id);
        $this->assertSame('gym_owner', $localUser->role);
    }

    private function adminUrl(string $path): string
    {
        return 'https://gyms.software' . $path;
    }

}
