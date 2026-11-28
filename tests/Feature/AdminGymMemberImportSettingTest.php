<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminGymMemberImportSettingTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_gym_create_and_edit_forms_show_member_import_setting(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create();
        $importEnabledGym = Gym::factory()->create([
            'settings' => [
                'features' => [
                    'member_import_enabled' => true,
                ],
            ],
        ]);

        // The create form is a React island whose member import toggle posts
        // member_import_enabled to the store route shipped in the payload.
        $createResponse = $this->actingAs($admin)->get(route('admin.gyms.create'));

        $createResponse->assertOk();
        $createResponse->assertSee('admin-gym-create-root', false);
        $this->assertSame(
            route('admin.gyms.store', absolute: false),
            $createResponse->viewData('adminGymCreatePayload')['routes']['store']
        );

        // The edit payload carries the gym's current member import setting.
        $editResponse = $this->actingAs($admin)->get(route('admin.gyms.edit', $gym));

        $editResponse->assertOk();
        $this->assertFalse($editResponse->viewData('adminGymEditPayload')['settings']['memberImportEnabled']);

        $enabledResponse = $this->actingAs($admin)->get(route('admin.gyms.edit', $importEnabledGym));

        $enabledResponse->assertOk();
        $this->assertTrue($enabledResponse->viewData('adminGymEditPayload')['settings']['memberImportEnabled']);
    }

    public function test_software_admin_can_set_member_import_setting_when_creating_gym(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->post(route('admin.gyms.store'), [
                'name' => 'Import Flag Gym',
                'owner_name' => 'Owner One',
                'owner_email' => 'import-flag-owner@example.test',
                'owner_password' => 'Password123!',
                'transactional_consent' => '1',
                'member_import_enabled' => '1',
            ])
            ->assertRedirect(route('admin.gyms.index'));

        $gym = Gym::query()->where('name', 'Import Flag Gym')->firstOrFail();

        $this->assertTrue((bool) $gym->getSetting('features.member_import_enabled', false));
    }

    public function test_software_admin_can_toggle_member_import_setting_when_editing_gym(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $gym = Gym::factory()->create([
            'settings' => [
                'features' => [
                    'member_import_enabled' => false,
                ],
            ],
        ]);

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym), $this->gymUpdatePayload($gym, [
                'member_import_enabled' => '1',
            ]))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertTrue((bool) $gym->fresh()->getSetting('features.member_import_enabled', false));

        $this->actingAs($admin)
            ->put(route('admin.gyms.update', $gym->fresh()), $this->gymUpdatePayload($gym->fresh()))
            ->assertRedirect(route('admin.gyms.show', $gym->fresh()));

        $this->assertFalse((bool) $gym->fresh()->getSetting('features.member_import_enabled', false));
    }

    /**
     * @param array<string,mixed> $overrides
     * @return array<string,mixed>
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
            'subscription_status' => $gym->subscription_status,
            'trial_ends_at' => $gym->trial_ends_at?->toISOString(),
            'is_active' => $gym->is_active ? 1 : 0,
            'tenant_database' => $gym->tenant_database,
        ];

        return array_merge($payload, $overrides);
    }
}
