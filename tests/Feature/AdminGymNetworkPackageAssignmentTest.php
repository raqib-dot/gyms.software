<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminGymNetworkPackageAssignmentTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function software_admin_can_clear_network_package_override_on_gym_update(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $basicPackage = $this->createPackage('basic-plan', 5);
        $plusPackage = $this->createPackage('plus-plan', 5);

        $network = GymNetwork::query()->create([
            'name' => 'Test Network',
            'share_dataset' => false,
            'gym_package_id' => $plusPackage->id,
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $basicPackage->id,
            'gym_network_id' => $network->id,
            'subscription_status' => 'active',
        ]);

        $linkedGym = Gym::factory()->create([
            'gym_package_id' => $basicPackage->id,
            'gym_network_id' => $network->id,
            'subscription_status' => 'active',
        ]);

        $payload = $this->gymUpdatePayload($gym, [
            'gym_package_id' => $basicPackage->id,
            'gym_network_package_id' => '',
            'linked_gym_ids' => [$gym->id, $linkedGym->id],
            'share_dataset' => '0',
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $payload)
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $network->refresh();
        $this->assertNull($network->gym_package_id);

        $gym->refresh();
        $gym->load(['gymPackage', 'gymNetwork.gymPackage']);

        $this->assertSame((int) $basicPackage->id, (int) $gym->gym_package_id);
        $this->assertSame((int) $basicPackage->id, (int) ($gym->effectiveGymPackage()?->id ?? 0));
    }

    /**
     * A Stripe subscription or a gym move leaves a copy of the package in the
     * gym's settings, and that copy outranks the column. The package chosen on
     * Edit gym has to replace it, or the gym stays on the old one.
     */
    #[Test]
    public function the_package_set_on_edit_gym_replaces_an_older_assignment_kept_in_settings(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $starter = $this->createPackage('starter-plan', 5);
        $pro = $this->createPackage('pro-plan', 5);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
            'subscription_status' => 'active',
            'settings' => ['package_assignment' => [
                'gym_package_id' => $starter->id,
                'gym_network_package_id' => null,
                'effective_package_id' => $starter->id,
            ]],
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, ['gym_package_id' => $pro->id]))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym = Gym::query()->findOrFail($gym->id);
        $this->assertSame((int) $pro->id, (int) $gym->gym_package_id);
        $this->assertSame((int) $pro->id, (int) ($gym->effectiveGymPackage()?->id ?? 0));
    }

    #[Test]
    public function removing_the_package_on_edit_gym_also_removes_the_assignment_kept_in_settings(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $starter = $this->createPackage('starter-plan', 5);

        $gym = Gym::factory()->create([
            'gym_package_id' => $starter->id,
            'subscription_status' => 'active',
            'settings' => ['package_assignment' => [
                'gym_package_id' => $starter->id,
                'gym_network_package_id' => null,
                'effective_package_id' => $starter->id,
            ]],
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, ['gym_package_id' => '']))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym = Gym::query()->findOrFail($gym->id);
        $this->assertNull($gym->gym_package_id);
        $this->assertNull($gym->effectiveGymPackage());
    }

    /**
     * A gym that moved back from another server keeps the network package it
     * had there in its settings. On this server the network itself says which
     * package applies, so a gym that is in no network must not keep one.
     */
    #[Test]
    public function a_network_package_kept_in_settings_does_not_outlive_the_network(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $basic = $this->createPackage('basic-plan', 5);
        $plus = $this->createPackage('plus-plan', 5);

        $gym = Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'subscription_status' => 'active',
            'settings' => ['package_assignment' => [
                'gym_package_id' => $basic->id,
                'gym_network_package_id' => $plus->id,
                'effective_package_id' => $plus->id,
            ]],
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $gym = Gym::query()->findOrFail($gym->id);
        $this->assertSame((int) $basic->id, (int) ($gym->effectiveGymPackage()?->id ?? 0));
    }

    /**
     * Taking one gym out of a network of three must leave the other two
     * linked, with the network's package.
     */
    #[Test]
    public function taking_one_gym_out_of_a_network_leaves_the_other_gyms_linked(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $basic = $this->createPackage('basic-plan', 5);
        $plus = $this->createPackage('plus-plan', 5);

        $network = GymNetwork::query()->create([
            'name' => 'Test Network',
            'share_dataset' => false,
            'gym_package_id' => $plus->id,
        ]);

        [$gymA, $gymB, $gymC] = collect(range(1, 3))->map(fn (): Gym => Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'gym_network_id' => $network->id,
            'subscription_status' => 'active',
        ]))->all();

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gymA), $this->gymUpdatePayload($gymA, [
                'linked_gym_ids' => [$gymA->id],
                'gym_network_package_id' => '',
            ]))
            ->assertRedirect(route('admin.gyms.show', $gymA->fresh()));

        $this->assertNull($gymA->fresh()->gym_network_id);
        $this->assertSame((int) $basic->id, (int) ($gymA->fresh()->effectiveGymPackage()?->id ?? 0));

        $this->assertDatabaseHas('gym_networks', ['id' => $network->id, 'gym_package_id' => $plus->id]);
        foreach ([$gymB, $gymC] as $stillLinked) {
            $stillLinked = $stillLinked->fresh();
            $this->assertSame((int) $network->id, (int) $stillLinked->gym_network_id);
            $this->assertSame((int) $plus->id, (int) ($stillLinked->effectiveGymPackage()?->id ?? 0));
        }
    }

    #[Test]
    public function taking_one_gym_out_of_a_network_of_two_still_removes_the_network(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $basic = $this->createPackage('basic-plan', 5);

        $network = GymNetwork::query()->create([
            'name' => 'Test Network',
            'share_dataset' => false,
            'gym_package_id' => null,
        ]);

        [$gymA, $gymB] = collect(range(1, 2))->map(fn (): Gym => Gym::factory()->create([
            'gym_package_id' => $basic->id,
            'gym_network_id' => $network->id,
            'subscription_status' => 'active',
        ]))->all();

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gymA), $this->gymUpdatePayload($gymA, ['linked_gym_ids' => [$gymA->id]]))
            ->assertRedirect(route('admin.gyms.show', $gymA->fresh()));

        $this->assertNull($gymA->fresh()->gym_network_id);
        $this->assertNull($gymB->fresh()->gym_network_id);
        $this->assertDatabaseMissing('gym_networks', ['id' => $network->id]);
    }

    private function createPackage(string $code, int $maxGyms): GymPackage
    {
        return GymPackage::query()->create([
            'code' => $code,
            'name' => ucfirst(str_replace('-', ' ', $code)),
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => false,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => false,
                'classes' => false,
                'epos' => false,
                'kiosk' => true,
                'kiosk_pin' => true,
                'kiosk_qr_code' => true,
                'reports' => false,
                'fingerprint' => false,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => $maxGyms,
                'max_classes' => 0,
                'max_trainers' => 0,
                'max_staff_seats' => 0,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
                'max_pos_terminals' => 0,
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $overrides
     * @return array<string, mixed>
     */
    private function gymUpdatePayload(Gym $gym, array $overrides = []): array
    {
        $payload = [
            'slug' => $gym->slug,
            'name' => $gym->name,
            'email' => $gym->email,
            'phone' => $gym->phone,
            'website' => $gym->website,
            'description' => $gym->description,
            'address_line_1' => $gym->address_line_1,
            'address_line_2' => $gym->address_line_2,
            'city' => $gym->city,
            'county' => $gym->county,
            'postcode' => $gym->postcode,
            'country' => $gym->country,
            'timezone' => $gym->timezone,
            'currency' => $gym->currency,
            'subscription_status' => 'active',
            'trial_ends_at' => $gym->trial_ends_at?->toISOString(),
            'is_active' => $gym->is_active ? '1' : '0',
            'tenant_database' => $gym->tenant_database,
            'linked_gym_ids' => [$gym->id],
            'share_dataset' => '0',
            'gym_package_id' => $gym->gym_package_id,
            'gym_network_package_id' => $gym->gymNetwork?->gym_package_id,
        ];

        return array_merge($payload, $overrides);
    }
}
