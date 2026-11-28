<?php

namespace Tests\Feature;

use App\Jobs\LaunchServerNodeJob;
use App\Jobs\MigrateGymToDedicatedNodeJob;
use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\Setting;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\TenantMigrationService;
use App\Services\VultrRegionCatalogService;
use App\Support\Geo\Countries;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class OwnerOnboardingServerStepTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_wizard_page_offers_every_vultr_location_nearest_to_the_gym_first(): void
    {
        [$gym, $owner] = $this->onboardingGym(['country' => 'GB', 'timezone' => 'Europe/London']);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $response->assertOk();
        $response->assertSee('Server Location, Time Zone &amp; Currency', false);
        $response->assertSee('Which country would you like your server in?');
        $response->assertSee('Time zone for your gym and server');

        $payload = $response->viewData('serverStep');
        $ids = array_column($payload['locations'], 'id');

        // Every shipped Vultr location is offered.
        foreach (VultrRegionCatalogService::shipped() as $region) {
            $this->assertContains($region['id'], $ids);
        }

        // Nearest first: a UK gym sees the UK locations before anything else,
        // and the far side of the world last.
        $this->assertSame(['man', 'lhr'], array_slice($ids, 0, 2));
        $this->assertContains(end($ids), ['syd', 'mel', 'hnl']);

        $this->assertSame(['Europe/London'], $payload['timezonesByCountry']['GB']);
        // Multi-zone countries list their most-used zone first, not America/Adak.
        $this->assertSame('America/New_York', $payload['timezonesByCountry']['US'][0]);
        $this->assertContains('America/Los_Angeles', $payload['timezonesByCountry']['US']);
        $this->assertSame('Europe/London', $payload['selectedTimezone']);
        $this->assertFalse($payload['regionLocked']);
    }

    public function test_address_step_offers_a_country_dropdown_and_stores_the_code(): void
    {
        [$gym, $owner] = $this->onboardingGym(['country' => 'GB']);

        $page = $this->actingAs($owner)->get(route('owner.onboarding.show'));
        $page->assertSee('<option value="US"', false);
        $page->assertSee('United States');

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'address']), [
            'address_line_1' => '1 Main St',
            'city' => 'Austin',
            'postcode' => '73301',
            'country' => 'us',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $this->assertSame('US', $gym->fresh()->country);
    }

    public function test_server_step_saves_time_zone_location_and_currency_without_launching_yet(): void
    {
        Queue::fake();
        $this->configureLaunchAutomation(enabled: true);

        [$gym, $owner] = $this->onboardingGym(
            ['name' => 'Iron Paradise', 'subdomain' => 'iron-paradise', 'country' => 'GB', 'timezone' => 'Europe/London', 'currency' => 'GBP'],
            ['onboarding_checkout_completed_at' => now()],
        );
        MembershipPlan::query()->create([
            'gym_id' => $gym->id, 'name' => 'Monthly', 'price' => 30, 'billing_period' => 'monthly', 'currency' => 'GBP',
            'is_active' => true, 'is_visible' => true, 'display_order' => 0,
        ]);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'server']), [
            'vultr_region' => 'ewr',
            'timezone' => 'America/New_York',
            'currency' => 'usd',
        ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('success');

        $gym->refresh();
        $this->assertSame('America/New_York', $gym->timezone);
        $this->assertSame('USD', $gym->currency);
        $this->assertSame('ewr', data_get($gym->settings, 'server.vultr_region'));
        $this->assertSame('New Jersey', data_get($gym->settings, 'server.city'));
        $this->assertSame('USD', data_get($gym->settings, 'server.currency'));
        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.server.completed'));
        // Plans priced earlier follow the currency.
        $this->assertSame('USD', MembershipPlan::query()->where('gym_id', $gym->id)->value('currency'));

        // The server itself is only started when onboarding is finished.
        $this->assertSame(0, ServerNodeLaunch::query()->count());
        Queue::assertNothingPushed();

        $page = $this->actingAs($owner)->get(route('owner.onboarding.show'));
        $page->assertSee('Price (<span data-currency-symbol>$</span>)', false);
        $this->assertSame('USD', $page->viewData('serverStep')['selectedCurrency']);
    }

    public function test_server_step_suggests_a_currency_from_the_gym_country(): void
    {
        [$gym, $owner] = $this->onboardingGym(['country' => 'DE', 'currency' => 'GBP']);

        $page = $this->actingAs($owner)->get(route('owner.onboarding.show'));

        $payload = $page->viewData('serverStep');
        $this->assertSame('EUR', $payload['selectedCurrency']);
        $this->assertFalse($payload['currencyChosen']);
        $this->assertSame('EUR', $payload['currencyByCountry']['FR']);
        $this->assertSame('USD', $payload['currencyByCountry']['US']);
        $this->assertContains('GBP', array_column($payload['currencies'], 'value'));
    }

    public function test_server_step_rejects_unknown_locations_time_zones_and_currencies(): void
    {
        [$gym, $owner] = $this->onboardingGym();

        $response = $this->actingAs($owner)
            ->from(route('owner.onboarding.show'))
            ->post(route('owner.onboarding.step', ['step' => 'server']), [
                'vultr_region' => 'moon',
                'timezone' => 'Mars/Olympus',
                'currency' => 'XYZ',
            ]);

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHasErrors(['vultr_region', 'timezone', 'currency']);
        $this->assertFalse((bool) data_get($gym->fresh()->settings, 'owner_onboarding_wizard.server.completed'));
    }

    public function test_completing_onboarding_launches_a_five_dollar_node_and_keeps_the_gym_here_until_it_is_ready(): void
    {
        Queue::fake();
        Mail::fake();
        $this->configureLaunchAutomation(enabled: true);
        $this->fakeBillingSync();

        $sharedNode = $this->sharedDefaultNode();

        [$gym, $owner] = $this->onboardingGym([
            'name' => 'Iron Paradise',
            'subdomain' => 'iron-paradise',
            'country' => 'GB',
            'timezone' => 'Europe/London',
            'pending_server_node_id' => $sharedNode->id,
            // A subscription already exists, so completing does not touch Stripe.
            'stripe_subscription_id' => 'sub_existing',
            'subscription_ends_at' => now()->addDays(14),
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'server' => ['vultr_region' => 'lhr', 'currency' => 'GBP'],
            ],
        ], ['onboarding_checkout_completed_at' => now()]);

        // No shared-node handoff happens: the gym waits on the admin node for its own server.
        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migration);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('dashboard'));
        $this->assertStringContainsString('Your own server is being set up now', (string) session('success'));

        $gym->refresh();
        $owner->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
        $this->assertNotNull($owner->onboarding_completed_at);
        $this->assertSame('queued', data_get($gym->settings, 'owner_onboarding_wizard.server.launch_result'));

        $launch = ServerNodeLaunch::query()->where('gym_id', $gym->id)->first();
        $this->assertNotNull($launch);
        $this->assertSame(ServerNodeLaunch::STATUS_PENDING, $launch->status);

        $request = $launch->request_payload;
        $this->assertSame('vc2-1c-1gb', $request['vultr_plan']);
        $this->assertSame('lhr', $request['vultr_region']);
        $this->assertSame('uk-main', $request['vultr_account_id']);
        $this->assertSame('eu-west', $request['region']);
        $this->assertSame('lhr-iron-paradise', $request['node_subdomain']);
        $this->assertSame('Iron Paradise lhr', $request['name']);
        $this->assertSame(1, $request['max_tenants']);
        $this->assertSame((int) $gym->id, $request['gym_id']);
        $this->assertSame('Europe/London', $request['timezone']);

        Queue::assertPushed(LaunchServerNodeJob::class, fn (LaunchServerNodeJob $job) => $job->launchId === (int) $launch->id);
    }

    public function test_completing_onboarding_hands_off_to_the_shared_node_when_auto_launch_is_off(): void
    {
        Queue::fake();
        Mail::fake();
        $this->configureLaunchAutomation(enabled: false);
        $this->fakeBillingSync();

        $sharedNode = $this->sharedDefaultNode();

        [$gym, $owner] = $this->onboardingGym([
            'pending_server_node_id' => $sharedNode->id,
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'server' => ['vultr_region' => 'lhr'],
            ],
        ], ['onboarding_checkout_completed_at' => null]);

        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldReceive('migrate')->once()->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($sharedNode): array {
            $this->assertSame($sharedNode->id, $target->id);
            $gymArg->update(['server_node_id' => $sharedNode->id]);

            return ['success' => true];
        });
        $this->app->instance(TenantMigrationService::class, $migration);

        $this->actingAs($owner)->post(route('owner.onboarding.complete'))->assertRedirect();

        $this->assertSame($sharedNode->id, (int) $gym->fresh()->server_node_id);
        $this->assertSame(0, ServerNodeLaunch::query()->count());
        Queue::assertNothingPushed();
    }

    public function test_completing_onboarding_retries_a_failed_launch_instead_of_giving_up(): void
    {
        Queue::fake();
        Mail::fake();
        $this->configureLaunchAutomation(enabled: true);
        $this->fakeBillingSync();

        $failedNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Iron Paradise lhr',
            'url' => 'https://lhr-iron-paradise.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'maintenance',
            'health_status' => 'degraded',
            'max_tenants' => 1,
        ]);

        [$gym, $owner] = $this->onboardingGym([
            'country' => 'GB',
            'server_node_id' => null,
            'pending_server_node_id' => $failedNode->id,
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'server' => ['vultr_region' => 'lhr'],
            ],
        ], ['onboarding_checkout_completed_at' => null]);

        $launch = ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $failedNode->id,
            'requested_by_user_id' => $owner->id,
            'status' => ServerNodeLaunch::STATUS_FAILED,
            'current_step' => 'install_nodepanel_agent',
            'progress_percent' => 45,
            'request_payload' => ['vultr_region' => 'lhr'],
            'error_message' => 'SSH command failed: Connection refused',
            'failed_at' => now(),
        ]);

        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migration);

        $this->actingAs($owner)->post(route('owner.onboarding.complete'))->assertRedirect(route('dashboard'));

        $launch->refresh();
        $this->assertSame(ServerNodeLaunch::STATUS_PENDING, $launch->status);
        $this->assertNull($launch->error_message);
        $this->assertSame(1, ServerNodeLaunch::query()->count());
        Queue::assertPushed(LaunchServerNodeJob::class, fn (LaunchServerNodeJob $job) => $job->launchId === (int) $launch->id);

        $gym->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertSame($failedNode->id, (int) $gym->pending_server_node_id);
        $this->assertNotNull($owner->fresh()->onboarding_completed_at);
    }

    public function test_completing_onboarding_hands_off_immediately_when_the_dedicated_node_is_already_built(): void
    {
        Queue::fake();
        Mail::fake();
        $this->configureLaunchAutomation(enabled: true);
        $this->fakeBillingSync();

        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Iron Paradise lhr',
            'url' => 'https://lhr-iron-paradise.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 1,
        ]);

        [$gym, $owner] = $this->onboardingGym([
            'server_node_id' => null,
            'pending_server_node_id' => $node->id,
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'server' => ['vultr_region' => 'lhr'],
            ],
        ], ['onboarding_checkout_completed_at' => null]);

        ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'gym_id' => $gym->id,
            'server_node_id' => $node->id,
            'requested_by_user_id' => $owner->id,
            'status' => ServerNodeLaunch::STATUS_SUCCEEDED,
            'progress_percent' => 100,
            'request_payload' => ['vultr_region' => 'lhr'],
        ]);

        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldReceive('migrate')->once()->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($node): array {
            $this->assertSame($node->id, $target->id);
            $gymArg->update(['server_node_id' => $node->id]);

            return ['success' => true];
        });
        $this->app->instance(TenantMigrationService::class, $migration);

        $this->actingAs($owner)->post(route('owner.onboarding.complete'))->assertRedirect();

        $this->assertSame($node->id, (int) $gym->fresh()->server_node_id);
        Queue::assertNotPushed(LaunchServerNodeJob::class);
    }

    public function test_migrate_job_moves_a_finished_gym_onto_its_dedicated_node(): void
    {
        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Iron Paradise lhr',
            'url' => 'https://lhr-iron-paradise.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 1,
        ]);

        [$gym, $owner] = $this->onboardingGym(['server_node_id' => null, 'pending_server_node_id' => $node->id]);
        $owner->forceFill(['onboarding_completed_at' => now(), 'account_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL])->save();

        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldReceive('migrate')->once()->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($node): array {
            $this->assertSame($node->id, $target->id);
            $gymArg->update(['server_node_id' => $node->id]);

            return ['success' => true];
        });

        (new MigrateGymToDedicatedNodeJob((int) $gym->id, (int) $node->id))->handle($migration);

        $gym->refresh();
        $this->assertSame($node->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
        $this->assertSame('migrated', data_get($gym->settings, 'server.migration.status'));
    }

    public function test_migrate_job_leaves_a_gym_still_onboarding_for_the_finish_step(): void
    {
        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Iron Paradise lhr',
            'url' => 'https://lhr-iron-paradise.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => false,
            'status' => 'active',
            'health_status' => 'healthy',
            'max_tenants' => 1,
        ]);

        [$gym] = $this->onboardingGym(['server_node_id' => null, 'pending_server_node_id' => null]);

        $migration = Mockery::mock(TenantMigrationService::class);
        $migration->shouldNotReceive('migrate');

        (new MigrateGymToDedicatedNodeJob((int) $gym->id, (int) $node->id))->handle($migration);

        $gym->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertSame($node->id, (int) $gym->pending_server_node_id);
    }

    private function sharedDefaultNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Shared EU',
            'url' => 'https://shared-eu.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    private function fakeBillingSync(): void
    {
        $billingSync = Mockery::mock(GymBillingSyncService::class);
        $billingSync->shouldReceive('syncToAdmin')->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSync);
    }

    public function test_country_distance_helper_ranks_locations_sensibly(): void
    {
        $london = Countries::centre('GB');
        $sydney = Countries::centre('AU');
        $this->assertNotNull($london);
        $this->assertNotNull($sydney);

        $toParis = Countries::distanceKm($london['lat'], $london['lng'], 48.86, 2.35);
        $toSydney = Countries::distanceKm($london['lat'], $london['lng'], -33.87, 151.21);

        $this->assertLessThan(1000, $toParis);
        $this->assertGreaterThan(15000, $toSydney);
        $this->assertSame(['Europe/London'], Countries::timezones('gb'));
        $this->assertSame([], Countries::timezones('ZZ'));
    }

    /**
     * @param  array<string, mixed>  $gymOverrides
     * @param  array<string, mixed>  $ownerOverrides
     * @return array{0: Gym, 1: User}
     */
    private function onboardingGym(array $gymOverrides = [], array $ownerOverrides = []): array
    {
        $gym = Gym::factory()->create(array_merge([
            'server_node_id' => null,
            'pending_server_node_id' => null,
            'subscription_status' => 'none',
        ], $gymOverrides));

        $owner = User::factory()->gymOwner()->create(array_merge([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
        ], $ownerOverrides));

        return [$gym, $owner];
    }

    private function configureLaunchAutomation(bool $enabled): void
    {
        Setting::set('cluster.launch.auto.enabled', $enabled, 'boolean');
        Setting::set('cluster.launch.auto.plan', ServerNodeLaunchConfigService::DEFAULT_AUTO_LAUNCH_PLAN);
        Setting::set('cluster.launch.vultr.accounts', json_encode([[
            'id' => 'uk-main',
            'label' => 'UK Main',
            'token' => 'vultr-token',
            'default_region' => 'lhr',
            'default_plan' => 'vc2-2c-4gb',
            'default_os_id' => '2284',
            'ssh_key_id' => 'ssh-1',
        ]]), 'encrypted');
        Setting::set('cluster.launch.nodepanel.base_url', 'https://panel.example.test');
        Setting::set('cluster.launch.nodepanel.api_token', 'panel-token', 'encrypted');
        Setting::set('cluster.launch.github.api_token', 'gh-token', 'encrypted');
        Setting::set('cluster.launch.github.default_repo', ['owner' => 'acme', 'name' => 'gym-software', 'branch' => 'main'], 'json');
        Setting::set('cluster.launch.bootstrap_ssh.private_key', 'PRIVATE KEY', 'encrypted');
        Setting::set('cluster.cloudflare.enabled', true, 'boolean');
        Setting::set('cluster.cloudflare.api_token', 'cf-token', 'encrypted');
        Setting::set('cluster.cloudflare.zone_id', 'zone-1');
        Setting::set('cluster.cloudflare.base_domain', 'example.test');
        // Region catalogue must not reach out to Vultr in tests.
        \Illuminate\Support\Facades\Cache::put(VultrRegionCatalogService::CACHE_KEY, [], 3600);
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function completedWizardState(): array
    {
        return [
            'domain_email' => ['completed' => true],
            'address' => ['completed' => true],
            'server' => ['completed' => true],
            'plans' => ['completed' => true],
        ];
    }
}
