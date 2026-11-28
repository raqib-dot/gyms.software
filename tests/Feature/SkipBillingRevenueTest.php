<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\ServerNode;
use App\Models\Setting;
use App\Models\User;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use App\Services\ServerConnector;
use App\Services\SignupSubscriptionProvisioningService;
use App\Services\SkipBillingService;
use App\Services\StripeBillingConfigService;
use App\Services\TenantProvisioningService;
use GuzzleHttp\Psr7\Response as GuzzleResponse;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Str;
use Mockery;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym put live with Skip Billing pays nothing for its package: no
 * subscription is started for it and it stays out of platform revenue until
 * Stripe bills the package.
 */
class SkipBillingRevenueTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<int, array<string, mixed>> */
    private array $nodeSyncPayloads = [];

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');

        // The reprice migration seeds these catalogue rows at migrate time;
        // this test creates its own package with one of those codes.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    #[Test]
    public function platform_mrr_leaves_a_gym_on_skipped_billing_out(): void
    {
        $admin = $this->admin();
        $package = $this->package();

        $this->gymOnPackage($package);
        app(SkipBillingService::class)->skip($this->gymOnPackage($package), $admin);

        $mrr = $this->platformBillingMrr($admin);

        $this->assertSame(4900, $mrr['amountMinor']);
        $this->assertSame('USD', $mrr['currency']);
        $this->assertSame(1, $mrr['gyms']);
        $this->assertSame(1, $mrr['skippedGyms']);
    }

    #[Test]
    public function a_skipped_gym_counts_again_once_stripe_bills_its_package(): void
    {
        $admin = $this->admin();
        $package = $this->package();

        $this->gymOnPackage($package);
        $skipped = $this->gymOnPackage($package);
        app(SkipBillingService::class)->skip($skipped, $admin);
        $skipped->forceFill(['stripe_subscription_id' => 'sub_platform_live'])->save();

        $mrr = $this->platformBillingMrr($admin);

        $this->assertSame(9800, $mrr['amountMinor']);
        $this->assertSame(2, $mrr['gyms']);
        $this->assertSame(0, $mrr['skippedGyms']);
    }

    #[Test]
    public function no_subscription_is_started_for_a_gym_whose_billing_is_skipped(): void
    {
        $admin = $this->admin();
        $gym = $this->gymOnPackage($this->package(), [
            'settings' => [
                'onboarding' => [
                    'initial_payment' => ['status' => 'paid', 'paid_at' => now()->subDay()->toIso8601String()],
                    'pending_trial_days' => 14,
                ],
            ],
        ]);

        app(SkipBillingService::class)->skip($gym, $admin);

        $result = app(SignupSubscriptionProvisioningService::class)->ensureForPaidSignup($gym->fresh());

        $this->assertFalse($result['success']);
        $this->assertTrue($result['billing_skipped']);
        $this->assertNull($gym->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function add_ons_cannot_be_bought_while_billing_is_skipped(): void
    {
        $admin = $this->admin();
        $this->configureAddonPrices();

        $gym = $this->gymOnPackage($this->package());
        app(SkipBillingService::class)->skip($gym, $admin);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldNotReceive('enable');
        $billing->shouldNotReceive('updateQuantity');
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->actingAs($owner)
            ->post(route('settings.billing.addons.enable', PackageAddonConfigService::POS))
            ->assertSessionHas(
                'error',
                'Billing is paused for your gym, so you cannot buy add-ons yet. Contact support to start your subscription.',
            );

        $this->assertNull($gym->fresh()->stripe_subscription_id);
    }

    #[Test]
    public function stripe_billing_the_package_ends_the_skip(): void
    {
        $admin = $this->admin();
        $gym = $this->gymOnPackage($this->package());
        app(SkipBillingService::class)->skip($gym, $admin);

        $gym = $gym->fresh();
        $skippedAt = (string) data_get($gym->settings, 'billing.skipped.skipped_at');
        $gym->forceFill(['stripe_subscription_id' => 'sub_platform_live'])->save();

        $this->assertTrue(app(SkipBillingService::class)->endForStripeBilling($gym, 'sub_platform_live'));

        $gym->refresh();
        $this->assertNull(data_get($gym->settings, 'billing.skipped'));
        $this->assertSame('sub_platform_live', data_get($gym->settings, 'billing.skip_ended_by_stripe.stripe_subscription_id'));
        $this->assertSame($skippedAt, data_get($gym->settings, 'billing.skip_ended_by_stripe.previously_skipped_at'));
        $this->assertNotNull(data_get($gym->settings, 'billing.skip_ended_by_stripe.ended_at'));

        // Stripe owns the subscription state from here; nothing else changes.
        $this->assertSame('active', (string) $gym->subscription_status);
        $this->assertTrue((bool) $gym->is_active);
    }

    #[Test]
    public function the_skip_is_synced_to_the_gyms_own_node(): void
    {
        $admin = $this->admin();
        $node = ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'EU Client Node',
            'url' => 'https://eu-node.example.test',
            'region' => 'eu-west',
            'api_token_hash' => bcrypt('eu-token'),
            'api_token_encrypted' => encrypt('eu-token'),
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);

        $gym = $this->gymOnPackage($this->package(), ['server_node_id' => $node->id]);
        $this->captureNodeSyncPayloads();

        app(SkipBillingService::class)->skip($gym, $admin);
        app(TenantProvisioningService::class)->syncGymToNode($gym->fresh(), $node);

        $skippedEntry = data_get($this->nodeSyncPayloads[0] ?? [], 'gym.settings.billing.skipped');
        $this->assertIsArray($skippedEntry);
        $this->assertSame((int) $admin->id, (int) ($skippedEntry['skipped_by_user_id'] ?? 0));

        // Stopping the skip has to travel the same way, or the gym's own node
        // would go on believing billing is paused.
        app(SkipBillingService::class)->stop($gym->fresh(), $admin);
        app(TenantProvisioningService::class)->syncGymToNode($gym->fresh(), $node);

        $this->assertSame([], data_get($this->nodeSyncPayloads[1] ?? [], 'gym.settings.billing.skipped'));
    }

    #[Test]
    public function ending_a_skip_that_is_not_on_changes_nothing(): void
    {
        $gym = $this->gymOnPackage($this->package());

        $this->assertFalse(app(SkipBillingService::class)->endForStripeBilling($gym, 'sub_platform_live'));
        $this->assertNull(data_get($gym->fresh()->settings, 'billing.skip_ended_by_stripe'));
    }

    private function admin(): User
    {
        return User::factory()->softwareAdmin()->create(['is_active' => true]);
    }

    /**
     * Record every payload the provisioning service posts to a gym's own node.
     */
    private function captureNodeSyncPayloads(): void
    {
        $this->nodeSyncPayloads = [];

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('postToNode')
            ->andReturnUsing(function (ServerNode $node, string $path, array $payload): Response {
                $this->nodeSyncPayloads[] = $payload;

                return new Response(new GuzzleResponse(200, [], json_encode(['success' => true])));
            });
        $this->app->instance(ServerConnector::class, $connector);
    }

    /**
     * The MRR block of the admin Platform Billing page.
     *
     * @return array<string, mixed>
     */
    private function platformBillingMrr(User $admin): array
    {
        $payload = $this->actingAs($admin)
            ->get(route('admin.billing.payments'))
            ->assertOk()
            ->viewData('platformBillingPayload');

        return $payload['metrics']['mrr'];
    }

    private function gymOnPackage(GymPackage $package, array $overrides = []): Gym
    {
        return Gym::factory()->create(array_merge([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ], $overrides));
    }

    private function package(array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Package for skip billing tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'stripe_price_id' => 'price_package',
            'features' => [],
            'limits' => [],
        ], $overrides));
    }

    private function configureAddonPrices(): void
    {
        PackageAddon::query()
            ->where('key', PackageAddonConfigService::POS)
            ->update(['stripe_price_id' => 'price_pos']);
        Setting::set('services.package_addons.'.PackageAddonConfigService::POS.'.stripe_price_id', 'price_pos');

        app(PackageAddonConfigService::class)->flush();

        $stripeConfig = Mockery::mock(StripeBillingConfigService::class);
        $stripeConfig->shouldReceive('resolveConfig')->andReturn([
            'billing_enabled' => true,
            'key' => 'pk_test_skip_billing',
            'secret' => 'sk_test_skip_billing',
            'webhook_secret' => 'whsec_skip_billing',
        ]);
        $this->app->instance(StripeBillingConfigService::class, $stripeConfig);
    }
}
