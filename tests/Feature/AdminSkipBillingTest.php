<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\ClusterSyncJob;
use App\Models\Gym;
use App\Models\ServerNode;
use App\Models\User;
use App\Services\AdminGymOwnerClusterService;
use App\Services\TenantProvisioningService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class AdminSkipBillingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_skip_billing_and_the_gym_goes_live(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);

        $gym = Gym::factory()->create([
            'is_active' => false,
            'activated_at' => null,
            'subscription_status' => 'none',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => false,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
            'onboarding_completed_at' => null,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('success', 'Billing skipped. The gym is live and the owner can sign in.');

        $gym->refresh();
        $owner->refresh();

        $this->assertTrue((bool) $gym->is_active);
        $this->assertNotNull($gym->activated_at);
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame((int) $admin->id, (int) data_get($gym->settings, 'billing.skipped.skipped_by_user_id'));
        $this->assertNotNull(data_get($gym->settings, 'billing.skipped.skipped_at'));
        $this->assertNull($gym->stripe_subscription_id);

        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, (string) $owner->account_status);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertNotNull($owner->approved_at);
        $this->assertNotNull($owner->registration_email_otp_verified_at);
        $this->assertNotNull($owner->onboarding_checkout_completed_at);
        $this->assertNotNull($owner->onboarding_completed_at);
    }

    public function test_skip_billing_keeps_existing_activation_and_owner_timestamps(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $activatedAt = now()->subMonth();

        $gym = Gym::factory()->create([
            'is_active' => true,
            'activated_at' => $activatedAt,
            'subscription_status' => 'trial',
        ]);

        $checkoutAt = now()->subWeeks(2);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            'approved_at' => $checkoutAt,
            'is_active' => true,
            'registration_email_otp_verified_at' => $checkoutAt,
            'onboarding_checkout_completed_at' => $checkoutAt,
            'onboarding_completed_at' => $checkoutAt,
        ]);

        $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym))
            ->assertRedirect(route('admin.gyms.edit', $gym));

        $gym->refresh();
        $owner->refresh();

        $this->assertSame($activatedAt->toDateTimeString(), $gym->activated_at->toDateTimeString());
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertSame($checkoutAt->toDateTimeString(), $owner->onboarding_checkout_completed_at->toDateTimeString());
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, (string) $owner->account_status);
    }

    public function test_admin_can_stop_a_billing_skip(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);

        $gym = Gym::factory()->create([
            'is_active' => false,
            'activated_at' => null,
            'subscription_status' => 'none',
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => false,
        ]);

        $this->actingAs($admin)->post(route('admin.gyms.skip-billing.store', $gym));

        $response = $this->actingAs($admin)
            ->delete(route('admin.gyms.skip-billing.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('success', 'Billing skip stopped. The gym stays live and its subscription is now inactive.');

        $gym->refresh();
        $owner->refresh();

        $this->assertNull(data_get($gym->settings, 'billing.skipped'));
        $this->assertSame((int) $admin->id, (int) data_get($gym->settings, 'billing.skip_stopped.stopped_by_user_id'));
        $this->assertNotNull(data_get($gym->settings, 'billing.skip_stopped.previously_skipped_at'));
        $this->assertSame('inactive', (string) $gym->subscription_status);

        // Stopping is a billing decision only: the gym and its owner stay live.
        $this->assertTrue((bool) $gym->is_active);
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, (string) $owner->account_status);
        $this->assertTrue((bool) $owner->is_active);
    }

    public function test_stopping_without_an_active_skip_changes_nothing(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $gym = Gym::factory()->create(['subscription_status' => 'trial']);

        $response = $this->actingAs($admin)
            ->delete(route('admin.gyms.skip-billing.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('info', 'Billing is not being skipped for this gym.');

        $gym->refresh();
        $this->assertSame('trial', (string) $gym->subscription_status);
        $this->assertNull(data_get($gym->settings, 'billing.skip_stopped'));
    }

    public function test_non_admin_cannot_stop_a_billing_skip(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->delete(route('admin.gyms.skip-billing.destroy', $gym))
            ->assertForbidden();
    }

    public function test_non_admin_cannot_skip_billing(): void
    {
        config()->set('cluster.node_role', 'admin');

        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
        ]);

        $this->actingAs($owner)
            ->post(route('admin.gyms.skip-billing.store', $gym))
            ->assertForbidden();
    }

    public function test_skip_billing_is_refused_for_a_gym_stripe_already_bills(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $gym = Gym::factory()->create([
            'is_active' => true,
            'subscription_status' => 'past_due',
            'stripe_subscription_id' => 'sub_still_charging',
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('error', "This gym is linked to Stripe subscription sub_still_charging, so skipping billing would not stop Stripe charging it. "
            .'Cancel the subscription in Stripe, then skip billing. Stripe then removes the gym\'s package, so assign the package again after the skip. '
            ."If Stripe shows the subscription already ended, clear the link with php artisan billing:reset-stale-stripe-links --gym={$gym->id} instead of cancelling.");

        $gym->refresh();
        $this->assertNull(data_get($gym->settings, 'billing.skipped'));
        $this->assertSame('past_due', (string) $gym->subscription_status);
        $this->assertSame('sub_still_charging', (string) $gym->stripe_subscription_id);
    }

    public function test_stopping_a_leftover_skip_leaves_a_stripe_billed_gym_status_alone(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $gym = Gym::factory()->create([
            'is_active' => true,
            'subscription_status' => 'active',
            'stripe_subscription_id' => 'sub_paying',
            'settings' => [
                'billing' => [
                    'skipped' => ['skipped_by_user_id' => 1, 'skipped_at' => '2026-09-01T09:00:00+00:00'],
                ],
            ],
        ]);

        $response = $this->actingAs($admin)
            ->delete(route('admin.gyms.skip-billing.destroy', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('success', 'Billing skip stopped. Stripe already bills this gym, so its subscription is unchanged.');

        $gym->refresh();
        $this->assertNull(data_get($gym->settings, 'billing.skipped'));
        // A paying gym must not be marked inactive and pushed to its node.
        $this->assertSame('active', (string) $gym->subscription_status);
    }

    public function test_edit_page_does_not_show_a_leftover_skip_on_a_gym_stripe_bills(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $gym = Gym::factory()->create([
            'stripe_subscription_id' => 'sub_paying',
            'settings' => [
                'billing' => [
                    'skipped' => ['skipped_by_user_id' => 1, 'skipped_at' => '2026-09-01T09:00:00+00:00'],
                ],
            ],
        ]);

        $payload = $this->actingAs($admin)
            ->getJson(route('admin.gyms.edit', $gym))
            ->assertOk()
            ->json();

        $this->assertSame('', data_get($payload, 'billing.billingSkippedAt'));
    }

    public function test_skip_billing_marks_the_owner_live_on_the_hosting_node(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $node = ServerNode::query()->create([
            'name' => 'client-eu-skip',
            'url' => 'https://client-eu-skip.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
        $gym = Gym::factory()->create([
            'is_active' => false,
            'subscription_status' => 'none',
            'server_node_id' => $node->id,
        ]);
        User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'onboarding_checkout_completed_at' => null,
        ]);

        $this->mock(TenantProvisioningService::class, function ($mock): void {
            $mock->shouldReceive('syncGymToNode')->once()->andReturn(['success' => true]);
        });
        $this->mock(AdminGymOwnerClusterService::class, function ($mock) use ($gym): void {
            $mock->shouldReceive('isRemoteHostedGym')->andReturn(true);
            $mock->shouldReceive('performAction')
                ->once()
                ->withArgs(fn (Gym $resolvedGym, string $action): bool => $resolvedGym->is($gym) && $action === 'skip_billing')
                ->andReturn(['success' => true, 'queued' => false]);
        });

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym));

        $response->assertRedirect(route('admin.gyms.edit', $gym));
        $response->assertSessionHas('success', 'Billing skipped. The gym is live and the owner can sign in.');
        $response->assertSessionMissing('warning');
    }

    public function test_skip_billing_warns_when_the_hosting_node_owner_was_not_updated(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $node = ServerNode::query()->create([
            'name' => 'client-eu-skip-2',
            'url' => 'https://client-eu-skip-2.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        $this->mock(TenantProvisioningService::class, function ($mock): void {
            $mock->shouldReceive('syncGymToNode')->once()->andReturn(['success' => true]);
        });
        $this->mock(AdminGymOwnerClusterService::class, function ($mock): void {
            $mock->shouldReceive('isRemoteHostedGym')->andReturn(true);
            $mock->shouldReceive('performAction')->once()->andReturn([
                'success' => false,
                'message' => 'Gym owner not found.',
            ]);
        });

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym));

        $response->assertSessionHas('warning', "The owner's account on client-eu-skip-2 was not updated, so they may still be asked to pay when they sign in there. client-eu-skip-2 said: Gym owner not found.");
    }

    public function test_skip_billing_says_when_the_hosting_node_turned_the_change_down(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $node = ServerNode::query()->create([
            'name' => 'client-eu-skip-3',
            'url' => 'https://client-eu-skip-3.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('test-token'),
            'api_token_encrypted' => encrypt('test-token'),
            'status' => 'active',
            'health_status' => 'healthy',
            'is_admin_node' => false,
        ]);
        $gym = Gym::factory()->create(['server_node_id' => $node->id]);

        // Every failed answer is queued, a 404 as much as an unreachable node.
        $job = ClusterSyncJob::query()->create([
            'direction' => 'admin_to_client',
            'event_type' => 'gym_owner_action_skip_billing',
            'idempotency_key' => (string) Str::uuid(),
            'status' => ClusterSyncJob::STATUS_PENDING,
            'target_kind' => ClusterSyncJob::TARGET_NODE,
            'endpoint' => '/api/internal/admin/gym-owner/action',
            'method' => 'POST',
            'payload' => ['gym_uuid' => $gym->uuid, 'action' => 'skip_billing'],
            'attempts' => 0,
            'max_attempts' => 25,
            'last_http_status' => 404,
            'last_error' => 'Gym owner not found.',
        ]);

        $this->mock(TenantProvisioningService::class, function ($mock): void {
            $mock->shouldReceive('syncGymToNode')->once()->andReturn(['success' => true]);
        });
        $this->mock(AdminGymOwnerClusterService::class, function ($mock) use ($job): void {
            $mock->shouldReceive('isRemoteHostedGym')->andReturn(true);
            $mock->shouldReceive('performAction')->once()->andReturn([
                'success' => true,
                'queued' => true,
                'queued_job_id' => $job->id,
            ]);
        });

        $response = $this->actingAs($admin)
            ->post(route('admin.gyms.skip-billing.store', $gym));

        $response->assertSessionHas('warning', "client-eu-skip-3 did not accept the change to the owner's account (404: Gym owner not found.), so they may still be asked to pay when they sign in there. It is tried again automatically.");
    }

    public function test_client_node_leaves_owners_alone_when_the_skip_is_no_longer_on(): void
    {
        config()->set('cluster.node_role', 'client');

        // The admin stopped the skip before a queued retry of it arrived.
        $gym = Gym::factory()->create([
            'settings' => ['billing' => ['skip_stopped' => ['stopped_at' => '2026-09-02T09:00:00+00:00']]],
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => false,
            'onboarding_checkout_completed_at' => null,
        ]);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'skip_billing',
            ])
            ->assertStatus(409)
            ->assertJson(['success' => false]);

        $owner->refresh();
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, (string) $owner->account_status);
        $this->assertFalse((bool) $owner->is_active);
        $this->assertNull($owner->onboarding_checkout_completed_at);
    }

    public function test_skip_billing_does_not_switch_back_on_an_owner_an_admin_switched_off(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create([
            'settings' => [
                'billing' => [
                    'skipped' => ['skipped_by_user_id' => 1, 'skipped_at' => '2026-09-01T09:00:00+00:00'],
                ],
            ],
        ]);
        $waiting = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'is_active' => false,
            'onboarding_checkout_completed_at' => null,
        ]);
        $suspended = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ACTIVE,
            'is_active' => false,
            'onboarding_checkout_completed_at' => now()->subMonth(),
        ]);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'owner_uuid' => $waiting->uuid,
                'action' => 'skip_billing',
            ])
            ->assertOk();

        $this->assertTrue((bool) $waiting->fresh()->is_active);
        $this->assertFalse((bool) $suspended->fresh()->is_active);
    }

    public function test_client_node_marks_owners_past_checkout_for_a_skipped_gym(): void
    {
        config()->set('cluster.node_role', 'client');

        $gym = Gym::factory()->create([
            'settings' => [
                'billing' => [
                    'skipped' => ['skipped_by_user_id' => 1, 'skipped_at' => '2026-09-01T09:00:00+00:00'],
                ],
            ],
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => false,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
            'onboarding_completed_at' => null,
        ]);

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->postJson('/api/internal/admin/gym-owner/action', [
                'gym_uuid' => $gym->uuid,
                'action' => 'skip_billing',
            ])
            ->assertOk()
            ->assertJson(['success' => true, 'owner' => ['uuid' => $owner->uuid, 'is_active' => true]]);

        $owner->refresh();
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, (string) $owner->account_status);
        $this->assertTrue((bool) $owner->is_active);
        $this->assertNotNull($owner->approved_at);
        $this->assertNotNull($owner->onboarding_checkout_completed_at);
        $this->assertNotNull($owner->onboarding_completed_at);
    }

    public function test_repair_lets_owners_stuck_before_checkout_on_a_skipped_gym_sign_in(): void
    {
        $skipped = ['billing' => ['skipped' => ['skipped_by_user_id' => 1, 'skipped_at' => '2026-09-01T09:00:00+00:00']]];

        $gym = Gym::factory()->create(['settings' => $skipped]);
        // As the gym's node holds it: copied from the admin node switched on,
        // but never through checkout.
        $stuck = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => true,
            'registration_email_otp_verified_at' => null,
            'onboarding_checkout_completed_at' => null,
            'onboarding_completed_at' => null,
        ]);

        // Switched off by an admin: a repair does not switch them back on.
        $suspended = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'approved_at' => null,
            'is_active' => false,
            'onboarding_checkout_completed_at' => null,
        ]);

        // Stripe bills this one, so its skip is over and its owner is left alone.
        $paying = Gym::factory()->create(['settings' => $skipped, 'stripe_subscription_id' => 'sub_paying']);
        $payingOwner = User::factory()->gymOwner()->create([
            'gym_id' => $paying->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
        ]);

        // Not skipped at all.
        $normal = Gym::factory()->create();
        $normalOwner = User::factory()->gymOwner()->create([
            'gym_id' => $normal->id,
            'account_status' => User::ACCOUNT_STATUS_PRE_ONBOARDING,
            'onboarding_checkout_completed_at' => null,
        ]);

        $migration = require database_path('migrations/2026_09_27_160000_let_owners_of_skipped_billing_gyms_past_checkout.php');
        $migration->up();
        $migration->up();

        $stuck->refresh();
        $this->assertSame(User::ACCOUNT_STATUS_ACTIVE, (string) $stuck->account_status);
        $this->assertTrue((bool) $stuck->is_active);
        $this->assertNotNull($stuck->onboarding_checkout_completed_at);
        $this->assertNotNull($stuck->approved_at);
        // An email address nobody verified is not marked verified.
        $this->assertNull($stuck->registration_email_otp_verified_at);

        $suspended->refresh();
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, (string) $suspended->account_status);
        $this->assertFalse((bool) $suspended->is_active);
        $this->assertNull($suspended->onboarding_checkout_completed_at);

        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, (string) $payingOwner->fresh()->account_status);
        $this->assertSame(User::ACCOUNT_STATUS_PRE_ONBOARDING, (string) $normalOwner->fresh()->account_status);
    }

    public function test_admin_gym_edit_payload_exposes_the_skip_billing_route(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create(['is_active' => true]);
        $gym = Gym::factory()->create();

        $payload = $this->actingAs($admin)
            ->getJson(route('admin.gyms.edit', $gym))
            ->assertOk()
            ->json();

        $this->assertSame(
            route('admin.gyms.skip-billing.store', $gym, absolute: false),
            data_get($payload, 'routes.skipBilling'),
        );
        $this->assertSame('', data_get($payload, 'billing.billingSkippedAt'));
        $this->assertArrayNotHasKey('privateTrialSnapshot', (array) data_get($payload, 'billing'));
    }
}
