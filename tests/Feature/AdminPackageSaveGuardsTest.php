<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Package prices must fit the decimal(10,2) columns, and a package that gyms
 * are on cannot be deleted out from under them.
 */
class AdminPackageSaveGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_a_price_too_large_for_the_column_is_a_validation_error_not_a_500(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('range-pkg');

        foreach (['price', 'annual_price'] as $field) {
            $this->actingAs($admin)
                ->putJson(route('admin.packages.update', $package), $this->payload('range-pkg', [$field => '99999999999']))
                ->assertStatus(422)
                ->assertJsonValidationErrors($field);
        }

        $this->assertSame('49.00', (string) $package->fresh()->price);

        $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->payload('range-new', ['price' => '99999999999']))
            ->assertStatus(422)
            ->assertJsonValidationErrors('price');
    }

    public function test_the_largest_price_the_column_holds_still_saves(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('range-pkg');

        $this->actingAs($admin)
            ->putJson(route('admin.packages.update', $package), $this->payload('range-pkg', [
                'price' => '99999999.99',
                'annual_price' => '99999999.99',
            ]))
            ->assertOk();

        $this->assertSame('99999999.99', (string) $package->fresh()->price);
    }

    public function test_a_package_gyms_are_on_cannot_be_deleted(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('in-use');
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.packages.destroy', $package))
            ->assertStatus(422);

        $this->actingAs($admin)
            ->from(route('admin.packages.edit', $package))
            ->delete(route('admin.packages.destroy', $package))
            ->assertRedirect(route('admin.packages.edit', $package))
            ->assertSessionHas('error');

        $this->assertNotNull($package->fresh());
        $this->assertSame((int) $package->id, (int) $gym->fresh()->gym_package_id);
    }

    public function test_a_package_a_gym_network_is_on_cannot_be_deleted(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('network-pkg');
        $network = GymNetwork::query()->create(['name' => null, 'share_dataset' => false, 'gym_package_id' => $package->id]);

        $this->actingAs($admin)
            ->deleteJson(route('admin.packages.destroy', $package))
            ->assertStatus(422);

        $this->assertSame((int) $package->id, (int) $network->fresh()->gym_package_id);
    }

    public function test_a_package_only_archived_gyms_are_on_cannot_be_deleted(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('archived-only');
        $gym = Gym::factory()->create(['gym_package_id' => $package->id]);
        $gym->delete();

        $this->actingAs($admin)
            ->deleteJson(route('admin.packages.destroy', $package))
            ->assertStatus(422);

        $this->assertNotNull($package->fresh());
        $this->assertSame((int) $package->id, (int) Gym::withTrashed()->find($gym->id)->gym_package_id);
    }

    public function test_an_unused_package_can_still_be_deleted(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('unused');

        $this->actingAs($admin)
            ->deleteJson(route('admin.packages.destroy', $package))
            ->assertOk();

        $this->assertNull(GymPackage::query()->find($package->id));
    }

    private function createPackage(string $code): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => 'Package '.$code,
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => false,
            'is_public' => false,
            'currency' => 'USD',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(string $code, array $overrides = []): array
    {
        return array_merge([
            'code' => $code,
            'name' => 'Package '.$code,
            'currency' => 'USD',
            'price' => '49.00',
            'billing_period' => 'monthly',
            'is_active' => false,
            'is_public' => false,
        ], $overrides);
    }
}
