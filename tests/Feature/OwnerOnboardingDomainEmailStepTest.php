<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpClientRequest;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class OwnerOnboardingDomainEmailStepTest extends TestCase
{
    use RefreshDatabase;

    public function test_onboarding_renders_four_required_steps_asking_only_for_a_subdomain(): void
    {
        $gym = Gym::factory()->create([
            'subdomain' => null,
            'settings' => [
                'owner_onboarding_wizard' => [],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $response->assertOk();
        $response->assertSee('0/4');
        $response->assertSee('1. Pick Your Web Address');
        $response->assertSee('2. Gym Address');
        $response->assertSee('3. Server Location, Time Zone &amp; Currency', false);
        $response->assertSee('4. Add Your Membership Plans');
        $response->assertSee('name="subdomain_prefix"', false);
        $response->assertDontSee('name="email_prefix"', false);
        $response->assertDontSee('name="catch_all_local_part"', false);
        $response->assertDontSee('Add Your First Member');
        $response->assertDontSee('Add First Member');
    }

    public function test_subdomain_step_keeps_the_regional_handoff_queued_at_signup(): void
    {
        // Signup parks the gym on the admin node with pending_server_node_id
        // pointing at the regional node it will hand off to on completion.
        // Choosing a subdomain must route the hostname without dropping that.
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);
        config()->set('services.mailcow.provisioning.enabled', false);

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Regional Node',
            'url' => 'https://regional-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => null,
            'custom_domain' => null,
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'settings' => ['owner_onboarding_wizard' => []],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($owner)
            ->post(route('owner.onboarding.step', ['step' => 'domain-email']), ['subdomain_prefix' => 'iron-works'])
            ->assertRedirect(route('owner.onboarding.show'))
            ->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame('iron-works', (string) $gym->subdomain);
        $this->assertNull($gym->server_node_id);
        $this->assertSame($targetNode->id, (int) $gym->pending_server_node_id);
    }

    public function test_subdomain_step_derives_the_managed_sender_prefix_when_none_is_submitted(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 1024);

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([[
                'type' => 'danger',
                'msg' => ['object_exists', 'domain', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'subdomain' => null,
            'custom_domain' => null,
            'settings' => [
                'owner_onboarding_wizard' => [],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldReceive('syncAdminHostedRouting')->once()->andReturn(['success' => true]);
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'domain-email']), [
            'subdomain_prefix' => 'iron-works',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame('iron-works', (string) $gym->subdomain);
        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.domain_email.completed'));
        $this->assertSame('iron-works.gyms.software', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.hostname'));
        $this->assertSame('ironworksgym@gyms.software', data_get($gym->settings, 'mail.managed_sender.address'));
    }

    public function test_subdomain_step_completes_with_a_warning_when_managed_email_provisioning_fails(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');

        Http::fake([
            'https://ms01.gyms.software/api/v1/*' => Http::response([[
                'type' => 'danger',
                'msg' => 'mailcow is unavailable',
            ]], 500),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Iron Works',
            'subdomain' => null,
            'custom_domain' => null,
            'settings' => [
                'owner_onboarding_wizard' => [],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldReceive('syncAdminHostedRouting')->once()->andReturn(['success' => true]);
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'domain-email']), [
            'subdomain_prefix' => 'iron-works',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('warning');

        $gym->refresh();

        $this->assertSame('iron-works', (string) $gym->subdomain);
        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.domain_email.completed'));
    }

    public function test_onboarding_does_not_ask_for_catch_all_inbox_when_custom_domain_exists(): void
    {
        $gym = Gym::factory()->create([
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'owner_onboarding_wizard' => [],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $response->assertOk();
        $response->assertDontSee('name="catch_all_local_part"', false);
        $response->assertDontSee('@theirgym.com');
    }

    public function test_onboarding_does_not_auto_complete_already_provisioned_domain_and_inbox_on_render(): void
    {
        $gym = $this->createAlreadyProvisionedDomainEmailGym();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $response->assertOk();
        $response->assertSee('3/4');
        $response->assertDontSee('already.gyms.software');
        $response->assertDontSee('alreadygym@gyms.software');
        $response->assertDontSee('hello@theirgym.com');

        $gym->refresh();

        $this->assertNull(data_get($gym->settings, 'owner_onboarding_wizard.domain_email.completed'));
        $this->assertNull(data_get($gym->settings, 'owner_onboarding_wizard.domain_email.hostname'));
        $this->assertNull(data_get($gym->settings, 'owner_onboarding_wizard.domain_email.sender_email'));
        $this->assertNull(data_get($gym->settings, 'owner_onboarding_wizard.domain_email.catch_all_mailbox'));
    }

    public function test_step_four_already_provisioned_domain_and_inbox_submit_skips_reprovisioning(): void
    {
        $gym = $this->createAlreadyProvisionedDomainEmailGym();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldNotReceive('provision');
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'domain-email']), [
            'subdomain_prefix' => 'already',
            'email_prefix' => 'already',
            'catch_all_local_part' => 'hello',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('success', 'Onboarding step saved.');

        $gym->refresh();

        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.domain_email.completed'));
        $this->assertSame('already.gyms.software', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.hostname'));
        $this->assertSame('alreadygym@gyms.software', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.sender_email'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.catch_all_mailbox'));
    }

    public function test_step_four_provisions_platform_subdomain_and_managed_mailcow_sender(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 1024);

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([[
                'type' => 'danger',
                'msg' => ['object_exists', 'domain', 'gyms.software'],
            ]], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'SH Gym',
            'subdomain' => null,
            'settings' => [
                'owner_onboarding_wizard' => [
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                    'pos' => ['completed' => true],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldReceive('syncAdminHostedRouting')
            ->once()
            ->with(Mockery::on(function (Gym $provisionedGym) use ($gym): bool {
                return $provisionedGym->id === $gym->id
                    && (string) $provisionedGym->subdomain === 'sh';
            }))
            ->andReturn(['success' => true]);
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'domain-email']), [
            'subdomain_prefix' => 'sh',
            'email_prefix' => 'sh',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame('sh', (string) $gym->subdomain);
        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.domain_email.completed'));
        $this->assertSame('sh.gyms.software', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.hostname'));
        $this->assertSame('shgym@gyms.software', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.sender_email'));
        $this->assertSame('provisioned', data_get($gym->settings, 'mail.managed_sender.status'));
        $this->assertSame('shgym', data_get($gym->settings, 'mail.managed_sender.local_part'));
        $this->assertSame('shgym@gyms.software', data_get($gym->settings, 'mail.managed_sender.address'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'shgym'
                && $request['domain'] === 'gyms.software';
        });
    }

    public function test_step_four_provisions_custom_domain_catch_all_inbox(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('services.mailcow.provisioning.enabled', true);
        config()->set('services.mailcow.provisioning.base_url', 'https://ms01.gyms.software');
        config()->set('services.mailcow.provisioning.api_key', 'mailcow-api-key');
        config()->set('services.mailcow.provisioning.mailbox_quota_mb', 1024);
        config()->set('services.mailcow.provisioning.local_parts', ['reply']);
        config()->set('services.mailcow.provisioning.aliases', []);

        Http::fake([
            'https://ms01.gyms.software/api/v1/add/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/domain' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/edit/mailbox' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/add/alias' => Http::response([['type' => 'success']], 200),
            'https://ms01.gyms.software/api/v1/get/dkim/theirgym.com' => Http::response([
                'dkim_txt' => 'v=DKIM1; k=rsa; p=abc123',
            ], 200),
        ]);

        $gym = Gym::factory()->create([
            'name' => 'Their Gym',
            'subdomain' => null,
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'owner_onboarding_wizard' => [
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                    'pos' => ['completed' => true],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldReceive('syncAdminHostedRouting')
            ->once()
            ->andReturn(['success' => true]);
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'domain-email']), [
            'subdomain_prefix' => 'their',
            'email_prefix' => 'their',
            'catch_all_local_part' => 'hello',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('success');

        $gym->refresh();

        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.reply_mailbox'));
        $this->assertSame('@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.address'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'mailcow.provisioning.catch_all_alias.goto'));
        $this->assertSame('hello@theirgym.com', data_get($gym->settings, 'owner_onboarding_wizard.domain_email.catch_all_mailbox'));

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/mailbox'
                && $request['local_part'] === 'hello'
                && $request['domain'] === 'theirgym.com';
        });

        Http::assertSent(function (HttpClientRequest $request): bool {
            return $request->method() === 'POST'
                && $request->url() === 'https://ms01.gyms.software/api/v1/add/alias'
                && $request['address'] === '@theirgym.com'
                && $request['goto'] === 'hello@theirgym.com';
        });
    }

    public function test_onboarding_complete_is_blocked_until_a_subdomain_is_chosen(): void
    {
        Mail::fake();

        $gym = Gym::factory()->create([
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => [
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('error');

        $owner->refresh();
        $this->assertNull($owner->onboarding_completed_at);
    }

    public function test_onboarding_complete_requires_subdomain_address_and_plan_steps(): void
    {
        Mail::fake();

        $gym = Gym::factory()->create([
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => [
                    'domain_email' => ['completed' => true],
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->once()->with(Mockery::type(Gym::class));
        $this->app->instance(GymBillingSyncService::class, $billingSync);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));

        $owner->refresh();
        $this->assertNotNull($owner->onboarding_completed_at);
    }

    /**
     * Routing a gym's name replaces the DNS record on that name. A gym given
     * a server node's name (or its origin- host, or a platform name) would
     * take that server off the internet, and a "bio-" name is where another
     * gym's fingerprint tunnel lives, so those names are refused before
     * anything is routed.
     */
    public function test_subdomain_step_refuses_names_that_belong_to_platform_servers(): void
    {
        \App\Models\Setting::set('cluster.cloudflare.base_domain', 'gyms.software');
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.admin_hosts_tenants', true);
        config()->set('services.mailcow.provisioning.enabled', false);

        ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'UK London 1',
            'url' => 'https://uk-london-1.gyms.software',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        \App\Models\ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'status' => \App\Models\ServerNodeLaunch::STATUS_FAILED,
            'request_payload' => ['name' => 'US East', 'node_subdomain' => 'us-ironworks'],
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => null,
            'custom_domain' => null,
            'server_node_id' => null,
            'settings' => ['owner_onboarding_wizard' => []],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $tenantProvisioning = Mockery::mock(TenantProvisioningService::class);
        $tenantProvisioning->shouldNotReceive('syncAdminHostedRouting');
        $tenantProvisioning->shouldNotReceive('provision');
        $this->app->instance(TenantProvisioningService::class, $tenantProvisioning);

        foreach (['uk-london-1', 'UK-London-1', 'origin-uk-london-1', 'origin-anything', 'us-ironworks', 'www', 'mail', 'api', 'bio-ironworks', 'Bio-Anything'] as $taken) {
            $this->actingAs($owner)
                ->post(route('owner.onboarding.step', ['step' => 'domain-email']), ['subdomain_prefix' => $taken])
                ->assertSessionHasErrors('subdomain_prefix');
        }

        $this->assertNull($gym->fresh()->subdomain);
    }

    private function createAlreadyProvisionedDomainEmailGym(): Gym
    {
        return Gym::factory()->create([
            'name' => 'Already Provisioned Gym',
            'subdomain' => 'already',
            'custom_domain' => 'theirgym.com',
            'settings' => [
                'owner_onboarding_wizard' => [
                    'address' => ['completed' => true],
                    'server' => ['completed' => true],
                    'plans' => ['completed' => true],
                    'pos' => ['completed' => true],
                ],
                'mail' => [
                    'managed_sender' => [
                        'status' => 'provisioned',
                        'local_part' => 'alreadygym',
                        'address' => 'alreadygym@gyms.software',
                    ],
                ],
                'mailcow' => [
                    'provisioning' => [
                        'status' => 'provisioned',
                        'reply_mailbox' => 'hello@theirgym.com',
                        'catch_all_alias' => [
                            'address' => '@theirgym.com',
                            'goto' => 'hello@theirgym.com',
                        ],
                    ],
                ],
            ],
        ]);
    }
}
