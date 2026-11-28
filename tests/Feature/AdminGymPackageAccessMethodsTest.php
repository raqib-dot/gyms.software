<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminGymPackageAccessMethodsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function pin_is_stored_true_when_any_non_pos_kiosk_terminal_family_is_enabled(): void
    {
        $package = $this->createPackage();

        foreach ([
            ['feature' => 'kiosk_signin_register_enabled', 'limit' => 'kiosk_signin_register_licenses'],
            ['feature' => 'kiosk_signout_enabled', 'limit' => 'kiosk_signout_licenses'],
            ['feature' => 'kiosk_register_enabled', 'limit' => 'kiosk_register_licenses'],
        ] as $family) {
            $this->updatePackage($package, [
                'features' => [
                    $family['feature'] => 1,
                    'kiosk_pin' => 0,
                    'kiosk_qr_code' => 0,
                    'fingerprint' => 0,
                    'kiosk_rfid' => 0,
                ],
                'limits' => [
                    $family['limit'] => 1,
                ],
            ]);

            $package->refresh();

            $this->assertTrue(
                (bool) data_get($package->features, 'kiosk_pin'),
                "PIN should be included when {$family['feature']} is enabled."
            );
        }
    }

    #[Test]
    public function qr_code_can_be_included_independently_of_kiosk_terminal_access(): void
    {
        $package = $this->createPackage();

        $this->updatePackage($package, [
            'features' => [
                'kiosk_qr_code' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
            ],
        ]);

        $package->refresh();
        $this->assertTrue((bool) data_get($package->features, 'kiosk_qr_code'));

        $this->updatePackage($package, [
            'features' => [
                'kiosk_qr_code' => 0,
                'kiosk_signin_register_enabled' => 1,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
            ],
        ]);

        $package->refresh();
        $this->assertFalse((bool) data_get($package->features, 'kiosk_qr_code'));
        $this->assertTrue((bool) data_get($package->features, 'kiosk_pin'));
    }

    #[Test]
    public function fingerprint_can_be_included_independently_and_stays_included_for_plus_terminal_slots(): void
    {
        $package = $this->createPackage();

        $this->updatePackage($package, [
            'features' => [
                'fingerprint' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
            ],
        ]);

        $package->refresh();
        $this->assertTrue((bool) data_get($package->features, 'fingerprint'));

        $this->updatePackage($package, [
            'features' => [
                'fingerprint' => 0,
                'kiosk_signin_register_enabled' => 1,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
            ],
            'terminal_modes' => [
                'signin_register' => [
                    1 => 'standard',
                ],
            ],
        ]);

        $package->refresh();
        $this->assertFalse((bool) data_get($package->features, 'fingerprint'));

        $this->updatePackage($package, [
            'features' => [
                'fingerprint' => 0,
                'kiosk_signin_register_enabled' => 1,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
            ],
            'terminal_modes' => [
                'signin_register' => [
                    1 => 'plus',
                ],
            ],
        ]);

        $package->refresh();
        $this->assertTrue((bool) data_get($package->features, 'fingerprint'));
    }

    #[Test]
    public function rfid_can_be_included_or_excluded_independently(): void
    {
        $package = $this->createPackage();

        $this->updatePackage($package, [
            'features' => [
                'kiosk_rfid' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
            ],
        ]);

        $package->refresh();
        $this->assertTrue((bool) data_get($package->features, 'kiosk_rfid'));

        $this->updatePackage($package, [
            'features' => [
                'kiosk_rfid' => 0,
                'kiosk_signin_register_enabled' => 1,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 1,
            ],
        ]);

        $package->refresh();
        $this->assertFalse((bool) data_get($package->features, 'kiosk_rfid'));
    }

    #[Test]
    public function pos_can_still_be_included_directly_for_growth_plus_packages(): void
    {
        $package = $this->createPackage([
            'code' => 'growth-plus-access',
            'name' => 'Growth Plus',
        ]);

        $this->updatePackage($package, [
            'features' => [
                'kiosk_pos_enabled' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
            ],
            'limits' => [
                'kiosk_pos_licenses' => 2,
            ],
        ]);

        $package->refresh();

        $this->assertTrue((bool) data_get($package->features, 'kiosk_pos_enabled'));
        $this->assertTrue((bool) data_get($package->features, 'epos'));
        $this->assertFalse((bool) data_get($package->features, 'kiosk_pin'));
        $this->assertSame(2, (int) data_get($package->limits, 'kiosk_pos_licenses'));
    }

    #[Test]
    public function total_kiosk_license_limit_can_be_stored_on_package_backend(): void
    {
        $package = $this->createPackage();

        $this->updatePackage($package, [
            'features' => [
                'kiosk_signin_register_enabled' => 1,
                'kiosk_signout_enabled' => 1,
                'kiosk_register_enabled' => 1,
            ],
            'limits' => [
                'kiosk_licenses' => 8,
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signout_licenses' => 99,
                'kiosk_register_licenses' => 99,
            ],
        ]);

        $package->refresh();

        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_licenses'));
    }

    #[Test]
    public function package_index_shows_included_kiosk_limit_in_plan_limits(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage([
            'name' => 'Scale',
            'code' => 'scale',
            'limits' => [
                'max_members' => 1500,
                'monthly_email_limit' => 5500,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 8,
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 99,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 99,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.packages.index'));

        $response->assertOk();

        $payload = $response->viewData('adminPackagesPayload');
        $row = collect($payload['packages'])->firstWhere('id', (string) $package->id);

        $this->assertNotNull($row);
        $this->assertSame($package->name, $row['name']);

        $limits = collect($row['limits'])->pluck('value', 'label');
        $this->assertSame(['Members', 'Email sends', 'Kiosks'], $limits->keys()->all());
        $this->assertSame('1,500', $limits['Members']);
        $this->assertSame('5,500', $limits['Email sends']);
        $this->assertSame('8', $limits['Kiosks']);
    }

    #[Test]
    public function package_index_prefers_saved_terminal_license_count_over_plan_code_default(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage([
            'name' => 'Basic',
            'code' => 'basic',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'reach_enabled' => false,
                'website_enabled' => false,
                'kiosk_pin' => true,
                'kiosk_qr_code' => false,
                'fingerprint' => false,
                'kiosk_rfid' => false,
                'epos' => false,
            ],
            'limits' => [
                'max_members' => 100,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_signin_register_licenses' => 2,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $response = $this->actingAs($admin)
            ->get(route('admin.packages.index'));

        $response->assertOk();

        $payload = $response->viewData('adminPackagesPayload');
        $row = collect($payload['packages'])->firstWhere('id', (string) $package->id);

        $this->assertNotNull($row);
        $this->assertSame($package->name, $row['name']);
        $this->assertSame(
            '2',
            collect($row['limits'])->firstWhere('label', 'Kiosks')['value']
        );
    }

    #[Test]
    public function package_form_uses_one_shared_kiosk_limit_for_non_pos_terminals(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage([
            'limits' => [
                'max_members' => null,
                'monthly_email_limit' => 3000,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 8,
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signout_licenses' => 99,
                'kiosk_register_licenses' => 99,
                'kiosk_pos_licenses' => 1,
            ],
        ]);

        $this->actingAs($admin)
            ->get(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertSee('admin-package-edit-root', false)
            ->assertSee('admin-package-edit-props', false);

        $this->actingAs($admin)
            ->getJson(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertJsonPath('form.limits.kiosk_licenses', 8)
            ->assertJsonPath('form.limits.monthly_email_limit', 3000)
            ->assertJsonPath('form.limits.kiosk_pos_licenses', 0)
            ->assertJsonMissingPath('form.limits.monthly_transactional_email_limit')
            ->assertJsonMissingPath('form.limits.email_sends_monthly')
            ->assertJsonMissingPath('form.limits.kiosk_signin_register_licenses')
            ->assertJsonMissingPath('form.limits.kiosk_signout_licenses')
            ->assertJsonMissingPath('form.limits.kiosk_register_licenses')
            ->assertJsonMissingPath('form.terminal_modes');
    }

    #[Test]
    public function non_pos_terminal_types_fan_out_from_the_shared_kiosk_limit_when_saved(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();
        $payload = array_replace_recursive($this->validPayload($package), [
            'features' => [
                'kiosk_signin_register_enabled' => 1,
                'kiosk_signout_enabled' => 1,
                'kiosk_register_enabled' => 1,
                'fingerprint' => 1,
            ],
            'limits' => [
                'kiosk_licenses' => 8,
                'monthly_email_limit' => 5500,
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), $payload)
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();

        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_licenses'));
        $this->assertSame(5500, (int) data_get($package->limits, 'monthly_email_limit'));
        $this->assertArrayNotHasKey('monthly_transactional_email_limit', $package->limits);
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_signin_register_licenses'));
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_signout_licenses'));
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_register_licenses'));
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_signin_register_plus_licenses'));
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_signout_plus_licenses'));
        $this->assertSame(8, (int) data_get($package->limits, 'kiosk_register_plus_licenses'));
        $this->assertTrue((bool) data_get($package->features, 'fingerprint'));
        $this->assertTrue((bool) data_get($package->features, 'kiosk_signin_register_plus_enabled'));
        $this->assertTrue((bool) data_get($package->features, 'kiosk_signout_plus_enabled'));
        $this->assertTrue((bool) data_get($package->features, 'kiosk_register_plus_enabled'));
    }

    #[Test]
    public function legacy_access_method_aliases_render_checked_and_migrate_to_canonical_keys_on_save(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage([
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'access_qr' => true,
                'access_fingerprint' => true,
                'access_rfid' => true,
                'rfid_access' => true,
            ],
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertJsonPath('form.features.kiosk_qr_code', true)
            ->assertJsonPath('form.features.fingerprint', true)
            ->assertJsonPath('form.features.kiosk_rfid', true);

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), array_replace_recursive($this->validPayload($package), [
                'features' => [
                    'kiosk_qr_code' => 1,
                    'fingerprint' => 1,
                    'kiosk_rfid' => 1,
                ],
            ]))
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();

        $this->assertTrue((bool) data_get($package->features, 'kiosk_qr_code'));
        $this->assertTrue((bool) data_get($package->features, 'fingerprint'));
        $this->assertTrue((bool) data_get($package->features, 'kiosk_rfid'));
    }

    #[Test]
    public function legacy_plus_derived_fingerprint_renders_as_package_fingerprint_inclusion_on_next_edit(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage([
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'fingerprint' => true,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 1,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ]);

        $this->actingAs($admin)
            ->getJson(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertJsonPath('form.features.fingerprint', true)
            ->assertJsonMissingPath('form.features.fingerprint_plus_derived');

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), array_replace_recursive($this->validPayload($package), [
                'features' => [
                    'fingerprint' => 0,
                    'fingerprint_plus_derived' => 1,
                    'kiosk_signin_register_enabled' => 1,
                ],
                'limits' => [
                    'kiosk_signin_register_licenses' => 1,
                ],
                'terminal_modes' => [
                    'signin_register' => [
                        1 => 'standard',
                    ],
                ],
            ]))
            ->assertRedirect(route('admin.packages.edit', $package));

        $package->refresh();

        $this->assertFalse((bool) data_get($package->features, 'fingerprint'));
        $this->assertFalse((bool) data_get($package->features, 'kiosk_signin_register_plus_enabled'));
    }

    private function createPackage(array $overrides = []): GymPackage
    {
        $attributes = array_merge([
            'code' => 'pkg-access-methods',
            'name' => 'Access Methods',
            'description' => 'Test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => false,
                'kiosk_signin_register_plus_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_signout_plus_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_register_plus_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'reach_enabled' => false,
                'website_enabled' => false,
                'kiosk_pin' => false,
                'kiosk_qr_code' => false,
                'fingerprint' => false,
                'kiosk_rfid' => false,
                'epos' => false,
            ],
            'limits' => [
                'max_members' => null,
                'monthly_email_limit' => 3000,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 0,
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ], $overrides);

        // The 2026_09_16 catalogue reprice migration seeds the basic/scale/pro
        // rows at migrate time; make room when a test uses one of those codes.
        GymPackage::query()->where('code', $attributes['code'])->delete();

        return GymPackage::query()->create($attributes);
    }

    private function updatePackage(GymPackage $package, array $overrides = []): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $payload = array_replace_recursive($this->validPayload($package), $overrides);

        $this->actingAs($admin)
            ->put(route('admin.packages.update', $package), $payload)
            ->assertRedirect(route('admin.packages.edit', $package));
    }

    private function validPayload(GymPackage $package): array
    {
        return [
            'code' => $package->code,
            'name' => $package->name,
            'description' => $package->description,
            'display_order' => $package->display_order,
            'is_active' => 1,
            'is_public' => 1,
            'currency' => $package->currency,
            'price' => $package->price,
            'billing_period' => $package->billing_period,
            'features' => [
                'classes_enabled' => 1,
                'kiosk_signin_register_enabled' => 0,
                'kiosk_signout_enabled' => 0,
                'kiosk_register_enabled' => 0,
                'kiosk_pos_enabled' => 0,
                'reports_enabled' => 1,
                'reach_enabled' => 0,
                'website_enabled' => 0,
                'kiosk_qr_code' => 0,
                'fingerprint' => 0,
                'kiosk_rfid' => 0,
            ],
            'limits' => [
                'max_members' => '',
                'monthly_email_limit' => 3000,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_licenses' => 1,
                'kiosk_signin_register_licenses' => 0,
                'kiosk_signout_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_pos_licenses' => 0,
            ],
        ];
    }
}
