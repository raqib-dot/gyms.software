<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\ServerNode;
use App\Services\PackageAddonBillingService;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Mockery;
use Stripe\Exception\InvalidRequestException;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Repair for gyms the billing page re-billed for an add-on their plan already
 * includes. It lists by default and only turns add-ons off with --apply.
 */
class ReleaseIncludedPackageAddonsCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    #[Test]
    public function it_only_lists_without_apply(): void
    {
        $gym = $this->gymOn($this->package(includesQr: true));
        $this->activeQr($gym);

        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldNotReceive('disable');
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->artisan('package-addons:release-included')
            ->expectsOutputToContain("Gym {$gym->id} pays for qr_access, which its plan includes.")
            ->assertSuccessful();

        $this->assertDatabaseHas('gym_package_addons', ['gym_id' => $gym->id, 'key' => 'qr_access', 'status' => 'active']);
    }

    #[Test]
    public function apply_turns_off_only_included_addons_of_gyms_this_node_hosts_and_is_safe_to_rerun(): void
    {
        $includedHere = $this->gymOn($this->package(includesQr: true));
        $notIncluded = $this->gymOn($this->package(includesQr: false));
        $elsewhere = $this->gymOn($this->package(includesQr: true), $this->otherNode()->id);
        foreach ([$includedHere, $notIncluded, $elsewhere] as $gym) {
            $this->activeQr($gym);
        }

        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldReceive('disable')
            ->once()
            ->with(Mockery::on(fn (Gym $called): bool => $called->is($includedHere)), PackageAddonConfigService::QR_ACCESS)
            ->andReturnUsing(function (Gym $gym, string $key): void {
                GymPackageAddon::query()->where('gym_id', $gym->id)->where('key', $key)
                    ->update(['status' => 'inactive', 'quantity' => 0, 'stripe_subscription_item_id' => null, 'cancelled_at' => now()]);
            });
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->artisan('package-addons:release-included', ['--apply' => true])
            ->expectsOutputToContain('Turned off 1 of 1 add-ons.')
            ->assertSuccessful();

        // A second run finds nothing left to do.
        $this->artisan('package-addons:release-included', ['--apply' => true])
            ->expectsOutputToContain('Turned off 0 of 0 add-ons.')
            ->assertSuccessful();

        $this->assertDatabaseHas('gym_package_addons', ['gym_id' => $includedHere->id, 'key' => 'qr_access', 'status' => 'inactive']);
        $this->assertDatabaseHas('gym_package_addons', ['gym_id' => $notIncluded->id, 'key' => 'qr_access', 'status' => 'active']);
        $this->assertDatabaseHas('gym_package_addons', ['gym_id' => $elsewhere->id, 'key' => 'qr_access', 'status' => 'active']);
    }

    #[Test]
    public function apply_says_which_rows_need_a_look_when_stripe_has_no_item(): void
    {
        $gym = $this->gymOn($this->package(includesQr: true));
        $this->activeQr($gym);

        $billing = Mockery::mock(PackageAddonBillingService::class);
        $billing->shouldReceive('disable')->once()->andThrow(InvalidRequestException::factory(
            'No such subscription item: si_qr_'.$gym->id,
            404,
            null,
            null,
            null,
            'resource_missing'
        ));
        $this->app->instance(PackageAddonBillingService::class, $billing);

        $this->artisan('package-addons:release-included', ['--apply' => true])
            ->expectsOutputToContain("Gym {$gym->id}: Stripe has no subscription item si_qr_{$gym->id}. Check the gym in Stripe, then turn qr_access off by hand.")
            ->assertFailed();

        // Left on: the command never guesses that Stripe stopped billing.
        $this->assertDatabaseHas('gym_package_addons', ['gym_id' => $gym->id, 'key' => 'qr_access', 'status' => 'active']);
    }

    private function package(bool $includesQr): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'release-included-'.Str::random(8),
            'name' => 'Release Included Test',
            'description' => 'Package for the release-included command test',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'USD',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_qr_code' => $includesQr],
            'limits' => [],
        ]);
    }

    private function gymOn(GymPackage $package, ?int $serverNodeId = null): Gym
    {
        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'server_node_id' => $serverNodeId,
        ]);
    }

    private function activeQr(Gym $gym): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => PackageAddonConfigService::QR_ACCESS,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 3900,
            'currency' => 'USD',
            'stripe_price_id' => 'price_qr_access',
            'stripe_subscription_item_id' => 'si_qr_'.$gym->id,
        ]);
    }

    private function otherNode(): ServerNode
    {
        return ServerNode::query()->create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Dedicated Node',
            'url' => 'https://node-9.example.test',
            'region' => 'test',
            'api_token_hash' => 'test-token-hash',
            'is_admin_node' => false,
            'status' => 'active',
            'health_status' => 'healthy',
        ]);
    }
}
