<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * The admin "Edit gym" save: a refused save must leave the gym as it was, and
 * a gym in a billing state the dropdown does not offer must still be savable.
 */
class AdminGymEditSaveGuardsTest extends TestCase
{
    use RefreshDatabase;

    public function test_max_gyms_refusal_as_json_leaves_the_gym_unchanged(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('one-gym', 1);

        $gym = Gym::factory()->create([
            'name' => 'Before Name',
            'city' => null,
            'subscription_status' => 'active',
            'gym_package_id' => null,
        ]);
        $other = Gym::factory()->create();

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'name' => 'After Name',
                'city' => 'York',
                'subscription_status' => 'trial',
                'gym_package_id' => $package->id,
                'linked_gym_ids' => [$gym->id, $other->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('linked_gym_ids');

        $gym->refresh();
        $this->assertSame('Before Name', $gym->name);
        $this->assertNull($gym->city);
        $this->assertSame('active', $gym->subscription_status);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->gym_network_id);
        $this->assertNull($other->fresh()->gym_network_id);
    }

    public function test_max_gyms_refusal_from_the_html_form_leaves_the_gym_unchanged(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $package = $this->createPackage('one-gym', 1);

        $gym = Gym::factory()->create([
            'name' => 'Before Name',
            'subscription_status' => 'active',
            'gym_package_id' => null,
        ]);
        $other = Gym::factory()->create();

        $this->actingAs($admin)
            ->from(route('admin.gyms.edit', $gym))
            ->put(route('admin.gyms.update', $gym), $this->payload($gym, [
                'name' => 'After Name',
                'gym_package_id' => $package->id,
                'linked_gym_ids' => [$gym->id, $other->id],
            ]))
            ->assertRedirect(route('admin.gyms.edit', $gym))
            ->assertSessionHasErrors('linked_gym_ids');

        $gym->refresh();
        $this->assertSame('Before Name', $gym->name);
        $this->assertNull($gym->gym_package_id);
    }

    public function test_max_gyms_is_judged_against_the_package_being_saved(): void
    {
        // The gym is on a roomy package today and the save moves it to a
        // one-gym package while linking two gyms: the new package decides.
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $roomy = $this->createPackage('roomy', 5);
        $small = $this->createPackage('small', 1);

        $gym = Gym::factory()->create(['gym_package_id' => $roomy->id, 'subscription_status' => 'active']);
        $other = Gym::factory()->create();

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'gym_package_id' => $small->id,
                'linked_gym_ids' => [$gym->id, $other->id],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('linked_gym_ids');

        $this->assertSame((int) $roomy->id, (int) $gym->fresh()->gym_package_id);
    }

    public function test_shared_dataset_refusal_writes_no_network_and_leaves_the_gym_unchanged(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        $gym = Gym::factory()->create([
            'name' => 'Before Name',
            'tenant_database' => null,
            'subscription_status' => 'active',
        ]);
        $other = Gym::factory()->create();

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'name' => 'After Name',
                'tenant_database' => null,
                'linked_gym_ids' => [$gym->id, $other->id],
                'share_dataset' => true,
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('tenant_database');

        $this->assertSame('Before Name', $gym->fresh()->name);
        $this->assertSame(0, GymNetwork::query()->count());
    }

    public function test_shared_dataset_refusal_does_not_change_an_existing_network(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $network = GymNetwork::query()->create(['name' => null, 'share_dataset' => false, 'gym_package_id' => null]);

        $gym = Gym::factory()->create(['tenant_database' => null, 'gym_network_id' => $network->id, 'subscription_status' => 'active']);
        $other = Gym::factory()->create(['gym_network_id' => $network->id]);

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'tenant_database' => null,
                'linked_gym_ids' => [$gym->id, $other->id],
                'share_dataset' => true,
            ]))
            ->assertStatus(422);

        $this->assertFalse((bool) $network->fresh()->share_dataset);
    }

    public function test_shared_dataset_uses_the_tenant_database_being_saved(): void
    {
        // Setting the schema name and switching sharing on in the same save
        // is a legitimate edit and must still go through.
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['tenant_database' => null, 'subscription_status' => 'active']);
        $other = Gym::factory()->create();

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'tenant_database' => 'shared_schema',
                'linked_gym_ids' => [$gym->id, $other->id],
                'share_dataset' => true,
            ]))
            ->assertOk();

        $this->assertSame('shared_schema', $other->fresh()->tenant_database);
        $this->assertNotNull($gym->fresh()->gym_network_id);
    }

    public function test_gym_with_an_inactive_or_none_status_can_be_saved_unchanged(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);

        foreach (['inactive', 'none'] as $status) {
            $gym = Gym::factory()->create(['subscription_status' => $status, 'name' => 'Old '.$status]);

            $this->actingAs($admin)
                ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                    'name' => 'New '.$status,
                    'subscription_status' => $status,
                ]))
                ->assertOk();

            $gym->refresh();
            $this->assertSame('New '.$status, $gym->name);
            $this->assertSame($status, $gym->subscription_status);
        }
    }

    public function test_statuses_outside_the_list_cannot_be_picked_for_another_gym(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subscription_status' => 'active']);

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'subscription_status' => 'inactive',
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors('subscription_status');

        $this->assertSame('active', $gym->fresh()->subscription_status);
    }

    public function test_edit_payload_offers_the_gyms_current_status(): void
    {
        config()->set('cluster.node_role', 'admin');
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create(['subscription_status' => 'inactive']);

        $response = $this->actingAs($admin)->getJson(route('admin.gyms.edit', $gym))->assertOk();

        $values = collect($response->json('options.subscriptionStatuses'))->pluck('value')->all();
        $this->assertContains('inactive', $values);
        $this->assertContains('active', $values);
        $this->assertSame('inactive', $response->json('billing.subscriptionStatus'));
    }

    private function createPackage(string $code, int $maxGyms): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst($code),
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => ['max_gyms' => $maxGyms],
        ]);
    }

    public function test_made_up_time_zones_and_currencies_are_refused(): void
    {
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'timezone' => 'Europe/London',
            'currency' => 'GBP',
            'subscription_status' => 'active',
        ]);

        foreach ([
            ['timezone' => 'Mars/Olympus'],
            ['currency' => 'ZZZ'],
            ['currency' => '123'],
        ] as $bad) {
            $this->actingAs($admin)
                ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, $bad))
                ->assertStatus(422)
                ->assertJsonValidationErrors(array_keys($bad));
        }

        $gym->refresh();
        $this->assertSame('Europe/London', $gym->timezone);
        $this->assertSame('GBP', $gym->currency);

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, [
                'timezone' => 'America/New_York',
                'currency' => 'USD',
            ]))
            ->assertOk();

        $gym->refresh();
        $this->assertSame('America/New_York', $gym->timezone);
        $this->assertSame('USD', $gym->currency);
    }

    public function test_a_gym_already_holding_an_odd_value_can_still_be_saved(): void
    {
        // Rows written before the check must not block every other edit.
        $admin = User::factory()->softwareAdmin()->create(['gym_id' => null]);
        $gym = Gym::factory()->create([
            'name' => 'Before Name',
            'timezone' => 'Mars/Olympus',
            'currency' => 'ZZZ',
            'subscription_status' => 'active',
        ]);

        $this->actingAs($admin)
            ->putJson(route('admin.gyms.update', $gym), $this->payload($gym, ['name' => 'After Name']))
            ->assertOk();

        $this->assertSame('After Name', $gym->fresh()->name);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function payload(Gym $gym, array $overrides = []): array
    {
        return array_merge([
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'address_line_1' => $gym->address_line_1,
            'city' => $gym->city,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone ?: 'Europe/London',
            'currency' => $gym->currency ?: 'GBP',
            'subscription_status' => $gym->subscription_status,
            'is_active' => $gym->is_active ? 1 : 0,
            'tenant_database' => $gym->tenant_database,
            'linked_gym_ids' => [$gym->id],
            'share_dataset' => false,
            'gym_package_id' => $gym->gym_package_id,
        ], $overrides);
    }
}
