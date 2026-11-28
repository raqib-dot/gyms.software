<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Concerns\ReadsMembersPayload;
use Tests\TestCase;

class MemberImportExportSettingTest extends TestCase
{
    use RefreshDatabase, ReadsMembersPayload;

    public function test_members_import_export_buttons_are_hidden_and_routes_are_blocked_when_setting_is_disabled(): void
    {
        [, $owner] = $this->createGymAndOwnerWithMemberImportEnabled(false);

        $response = $this->actingAs($owner)->get(route('members.index'))->assertOk();
        $payload = $this->membersPayload($response);

        $this->assertFalse($payload['permissions']['import_export']);
        $this->assertArrayNotHasKey('import', $payload['routes']);
        $this->assertArrayNotHasKey('export', $payload['routes']);

        $this->actingAs($owner)
            ->get(route('members.import.form'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->get(route('members.export'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->get(route('members.import.template'))
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error');

        $this->actingAs($owner)
            ->post(route('members.import'), [])
            ->assertRedirect(route('dashboard'))
            ->assertSessionHas('error');
    }

    public function test_members_import_export_buttons_are_visible_and_routes_are_accessible_when_setting_is_enabled(): void
    {
        [, $owner] = $this->createGymAndOwnerWithMemberImportEnabled(true);

        $response = $this->actingAs($owner)->get(route('members.index'))->assertOk();
        $payload = $this->membersPayload($response);

        $this->assertTrue($payload['permissions']['import_export']);
        $this->assertSame(route('members.import.form'), $payload['routes']['import']);
        $this->assertSame(route('members.export'), $payload['routes']['export']);

        $this->actingAs($owner)
            ->get(route('members.import.form'))
            ->assertOk()
            ->assertSee('Import Members');

        $this->actingAs($owner)
            ->get(route('members.export'))
            ->assertOk();

        $this->actingAs($owner)
            ->get(route('members.import.template'))
            ->assertOk();

        $this->actingAs($owner)
            ->from(route('members.import.form'))
            ->post(route('members.import'), [])
            ->assertRedirect(route('members.import.form'))
            ->assertSessionHasErrors('csv_file');
    }

    /**
     * @return array{0:Gym,1:User}
     */
    private function createGymAndOwnerWithMemberImportEnabled(bool $enabled): array
    {
        $package = GymPackage::query()->create([
            'code' => 'MEMBER-IMPORT-' . Str::upper(Str::random(8)),
            'name' => 'Member Import Access Package',
            'description' => 'Package used for member import/export setting tests',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'features' => [
                    'member_import_enabled' => $enabled,
                ],
            ],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }
}
