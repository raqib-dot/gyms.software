<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\GymBillingSyncService;
use App\Services\GymNodeReadyNotifier;
use App\Services\TenantMigrationService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Mockery;
use Tests\TestCase;

class OwnerOnboardingPendingNodeHandoffTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.auth_strategy', 'legacy_sso');
    }

    public function test_onboarding_complete_migrates_to_pending_node_and_redirects_to_target_sso(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Target Node',
            'url' => 'https://target-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'onboarding' => [
                    'pending_trial_days' => 14,
                ],
            ],
        ]);
        // Signup keeps the password (encrypted) for the dedicated-node email.
        GymNodeReadyNotifier::rememberSignupPassword($gym, 'ChosenAtSignup123!');

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($gym, $targetNode): array {
                $this->assertSame($gym->id, $gymArg->id);
                $this->assertSame($targetNode->id, $target->id);
                $gymArg->update(['server_node_id' => $targetNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect();
        $location = $response->headers->get('Location');
        $this->assertNotNull($location);
        $this->assertStringStartsWith(
            'https://target-node.example.test/auth/cluster/callback?token=',
            $location
        );

        $this->assertGuest();

        $gym->refresh();
        $owner->refresh();

        $this->assertSame($targetNode->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $owner->account_status);
        $this->assertNotNull($owner->onboarding_completed_at);
        // A shared-node gym gets no "node ready" email, so the password is not kept.
        $this->assertNull(data_get($gym->settings, 'onboarding.signup_credentials'));
    }

    public function test_onboarding_complete_sends_owner_to_the_gym_host_not_the_node_host(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Mail::fake();

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'UK London 1',
            'url' => 'https://uk-london-1.gyms.software',
            'region' => 'uk-london',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'iron-paradise',
            'custom_domain' => null,
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
                'onboarding' => [
                    'pending_trial_days' => 14,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg) use ($targetNode): array {
                $gymArg->update(['server_node_id' => $targetNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect('https://iron-paradise.gyms.software/gym/login');
        $this->assertGuest();
    }

    public function test_onboarding_complete_prefers_the_gym_custom_domain_for_the_handoff(): void
    {
        config()->set('cluster.node_role', 'admin');
        config()->set('cluster.auth_strategy', 'local');
        config()->set('cluster.cloudflare.base_domain', 'gyms.software');
        Setting::set('cluster.cloudflare.base_domain', 'gyms.software');

        Mail::fake();

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'UK London 1',
            'url' => 'https://uk-london-1.gyms.software',
            'region' => 'uk-london',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'subdomain' => 'iron-paradise',
            'custom_domain' => 'app.ironparadise.co.uk',
            'custom_domain_live_host' => 'app.ironparadise.co.uk',
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg) use ($targetNode): array {
                $gymArg->update(['server_node_id' => $targetNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect('https://app.ironparadise.co.uk/gym/login');
    }

    public function test_onboarding_handoff_migrates_after_final_trial_state_is_applied(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Target Node',
            'url' => 'https://target-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $package = GymPackage::query()->create([
            'code' => 'growth-private-trial',
            'name' => 'Growth Private Trial',
            'description' => 'Growth package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 99.00,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_growth_private_trial',
            'features' => [],
            'limits' => [],
        ]);
        $billingStartsAt = Carbon::parse('2026-11-14 10:00:00');

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'stripe_subscription_id' => 'sub_private_trial_handoff',
            'subscription_status' => 'trial',
            'trial_ends_at' => $billingStartsAt,
            'subscription_ends_at' => $billingStartsAt,
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'onboarding_checkout_completed_at' => now(),
        ]);

        $migratedSubscriptionStatus = null;
        $migratedTrialEndsAt = null;
        $migratedSubscriptionEndsAt = null;

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($gym, $targetNode, &$migratedSubscriptionStatus, &$migratedTrialEndsAt, &$migratedSubscriptionEndsAt): array {
                $this->assertSame($gym->id, $gymArg->id);
                $this->assertSame($targetNode->id, $target->id);
                $migratedSubscriptionStatus = (string) $gymArg->subscription_status;
                $migratedTrialEndsAt = $gymArg->trial_ends_at?->copy();
                $migratedSubscriptionEndsAt = $gymArg->subscription_ends_at?->copy();

                $gymArg->update(['server_node_id' => $targetNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect();

        $gym->refresh();
        $owner->refresh();

        $this->assertSame($targetNode->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $owner->account_status);
        $this->assertSame($billingStartsAt->toDateString(), $gym->trial_ends_at->toDateString());
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $migratedSubscriptionStatus);
        $this->assertSame($gym->trial_ends_at->toDateTimeString(), $migratedTrialEndsAt->toDateTimeString());
        $this->assertSame($gym->subscription_ends_at->toDateTimeString(), $migratedSubscriptionEndsAt->toDateTimeString());
    }

    public function test_onboarding_complete_keeps_state_when_pending_migration_fails(): void
    {
        config()->set('cluster.node_role', 'admin');

        $targetNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Target Node',
            'url' => 'https://target-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturn([
                'success' => false,
                'message' => 'simulated failure',
            ]);
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldNotReceive('syncToAdmin');
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('error', 'Regional handoff failed: simulated failure. Please retry.');
        $this->assertAuthenticatedAs($owner);

        $gym->refresh();
        $owner->refresh();

        $this->assertNull($gym->server_node_id);
        $this->assertSame($targetNode->id, (int) $gym->pending_server_node_id);
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
        $this->assertNull($owner->onboarding_completed_at);
    }

    public function test_onboarding_handoff_copies_the_owner_to_the_node_already_marked_finished(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $targetNode = $this->handoffTargetNode();
        [$gym, $owner] = $this->gymAndOwnerWaitingForHandoff($targetNode);

        // The move copies the owner's row as it stands when migrate() runs.
        $copiedStatus = null;
        $copiedCompletedAt = null;

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg) use ($owner, $targetNode, &$copiedStatus, &$copiedCompletedAt): array {
                $ownerRow = User::query()->findOrFail($owner->id);
                $copiedStatus = $ownerRow->account_status;
                $copiedCompletedAt = $ownerRow->onboarding_completed_at;

                $gymArg->update(['server_node_id' => $targetNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $this->actingAs($owner)->post(route('owner.onboarding.complete'))->assertRedirect();

        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $copiedStatus);
        $this->assertNotNull($copiedCompletedAt);
    }

    public function test_onboarding_complete_puts_the_owner_back_in_setup_when_the_handoff_throws(): void
    {
        config()->set('cluster.node_role', 'admin');

        $targetNode = $this->handoffTargetNode();
        [$gym, $owner] = $this->gymAndOwnerWaitingForHandoff($targetNode);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andThrow(new \RuntimeException('simulated crash'));
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldNotReceive('syncToAdmin');
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('error', 'Regional handoff failed: simulated crash. Please retry.');

        $gym->refresh();
        $owner->refresh();

        // Still in setup, so pressing Finish again runs the handoff again.
        $this->assertNull($gym->server_node_id);
        $this->assertSame(User::ACCOUNT_STATUS_ONBOARDING, $owner->account_status);
        $this->assertNull($owner->onboarding_completed_at);
        $this->assertTrue((bool) $owner->is_active);
    }

    public function test_onboarding_complete_keeps_the_owner_finished_when_the_gym_moved_but_source_cleanup_failed(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $targetNode = $this->handoffTargetNode();
        [$gym, $owner] = $this->gymAndOwnerWaitingForHandoff($targetNode);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg) use ($targetNode): array {
                $gymArg->update(['server_node_id' => $targetNode->id, 'pending_server_node_id' => null]);

                return [
                    'success' => false,
                    'partial_success' => true,
                    'requires_cleanup_resume' => true,
                    'message' => 'Target import and cutover succeeded, but source cleanup failed.',
                ];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        // The gym is live on the node, so the owner is sent there as usual.
        $response->assertRedirect();
        $this->assertStringStartsWith(
            'https://target-node.example.test/auth/cluster/callback?token=',
            (string) $response->headers->get('Location')
        );

        $gym->refresh();
        $owner->refresh();

        $this->assertSame($targetNode->id, (int) $gym->server_node_id);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE_TRIAL, $owner->account_status);
        $this->assertNotNull($owner->onboarding_completed_at);
    }

    private function handoffTargetNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Target Node',
            'url' => 'https://target-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymAndOwnerWaitingForHandoff(ServerNode $targetNode): array
    {
        User::factory()->softwareAdmin()->create([
            'email' => 'ops-admin@example.test',
            'is_active' => true,
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => $targetNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        return [$gym, $owner];
    }

    public function test_onboarding_complete_re_picks_a_default_node_when_the_signup_pick_went_unreachable(): void
    {
        config()->set('cluster.node_role', 'admin');

        Mail::fake();

        $nodeAttributes = static fn (string $name, string $url, string $health): array => [
            'uuid' => (string) Str::uuid(),
            'name' => $name,
            'url' => $url,
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => $health,
        ];
        // Picked at signup, since gone unreachable (stale heartbeat).
        $staleNode = ServerNode::query()->create($nodeAttributes('Stale Node', 'https://stale-node.example.test', 'unreachable'));
        $healthyNode = ServerNode::query()->create($nodeAttributes('Healthy Node', 'https://healthy-node.example.test', 'healthy'));

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => $staleNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldReceive('migrate')
            ->once()
            ->andReturnUsing(function (Gym $gymArg, ServerNode $target) use ($healthyNode): array {
                $this->assertSame($healthyNode->id, $target->id);
                $gymArg->update(['server_node_id' => $healthyNode->id]);

                return ['success' => true, 'message' => 'ok'];
            });
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $billingSyncService = Mockery::mock(GymBillingSyncService::class);
        $billingSyncService->shouldReceive('syncToAdmin')->once()->andReturnNull();
        $this->app->instance(GymBillingSyncService::class, $billingSyncService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect();
        $this->assertStringStartsWith(
            'https://healthy-node.example.test/auth/cluster/callback?token=',
            (string) $response->headers->get('Location')
        );

        $gym->refresh();
        $this->assertSame($healthyNode->id, (int) $gym->server_node_id);
        $this->assertNull($gym->pending_server_node_id);
    }

    public function test_onboarding_complete_still_asks_for_a_retry_when_no_default_node_can_accept_tenants(): void
    {
        config()->set('cluster.node_role', 'admin');

        $staleNode = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Stale Node',
            'url' => 'https://stale-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('token'),
            'api_token_encrypted' => encrypt('token'),
            'is_admin_node' => false,
            'is_default_assignment' => true,
            'status' => 'active',
            'health_status' => 'unreachable',
        ]);

        $gym = Gym::factory()->create([
            'server_node_id' => null,
            'pending_server_node_id' => $staleNode->id,
            'subscription_status' => 'none',
            'settings' => [
                'owner_onboarding_wizard' => $this->completedWizardState(),
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
        ]);

        $migrationService = Mockery::mock(TenantMigrationService::class);
        $migrationService->shouldNotReceive('migrate');
        $this->app->instance(TenantMigrationService::class, $migrationService);

        $response = $this->actingAs($owner)->post(route('owner.onboarding.complete'));

        $response->assertRedirect(route('owner.onboarding.show'));
        $response->assertSessionHas('error', 'Your target regional node is not available right now. Please retry in a few minutes.');

        $gym->refresh();
        $this->assertNull($gym->server_node_id);
        $this->assertSame($staleNode->id, (int) $gym->pending_server_node_id);
    }

    /**
     * @return array<string, array<string, bool>>
     */
    private function completedWizardState(): array
    {
        return [
            'address' => ['completed' => true],
            'server' => ['completed' => true],
            'plans' => ['completed' => true],
            'pos' => ['completed' => true],
            'domain_email' => ['completed' => true],
        ];
    }
}
