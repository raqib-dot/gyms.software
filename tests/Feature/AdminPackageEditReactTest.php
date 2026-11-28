<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminPackageEditReactTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function edit_page_bootstraps_react_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $this->actingAs($admin)
            ->get(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertSee('admin-package-edit-root', false)
            ->assertSee('data-admin-package-edit-entry="resources/js/admin-package-edit/index.jsx"', false)
            ->assertSee('admin-package-edit-props', false);
    }

    #[Test]
    public function edit_payload_contains_form_state_routes_and_package_identity(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $this->actingAs($admin)
            ->getJson(route('admin.packages.edit', $package))
            ->assertOk()
            ->assertJsonPath('package.id', (string) $package->id)
            ->assertJsonPath('package.code', 'pkg-edit-react')
            ->assertJsonPath('routes.update', route('admin.packages.update', $package, absolute: false))
            ->assertJsonPath('routes.destroy', route('admin.packages.destroy', $package, absolute: false))
            ->assertJsonPath('form.code', 'pkg-edit-react')
            ->assertJsonPath('form.name', 'Edit React')
            ->assertJsonPath('form.price', '49.00')
            ->assertJsonPath('form.billing_period', 'monthly')
            ->assertJsonPath('form.is_active', true)
            ->assertJsonPath('form.is_public', true)
            ->assertJsonPath('form.features.classes_enabled', true)
            ->assertJsonPath('form.limits.max_classes', 3)
            ->assertJsonPath('form.limits.max_members', 100)
            ->assertJsonPath('form.limits.monthly_email_limit', 500)
            ->assertJsonMissingPath('form.prices');
    }

    #[Test]
    public function update_from_a_form_without_a_prices_map_keeps_other_currency_prices(): void
    {
        // The catalogue publishes an explicit price list in every supported
        // currency, so a save from a form that does not manage per-currency
        // prices must leave the stored entries (including annual variants and
        // their Stripe price IDs) untouched.
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();
        $package->forceFill(['prices' => ['USD' => [
            'price' => 59,
            'stripe_price_id' => 'price_usd_monthly',
            'annual_price' => 590,
            'annual_stripe_price_id' => 'price_usd_annual',
        ]]])->save();

        $this->actingAs($admin)
            ->putJson(route('admin.packages.update', $package), $this->validPayload())
            ->assertOk();

        $this->assertSame(
            ['USD' => [
                'price' => 59.0,
                'stripe_price_id' => 'price_usd_monthly',
                'annual_price' => 590.0,
                'annual_stripe_price_id' => 'price_usd_annual',
            ]],
            $package->fresh()->additionalPrices()
        );
    }

    #[Test]
    public function update_persists_admin_entered_per_currency_prices_with_annual_variants(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $this->actingAs($admin)
            ->putJson(route('admin.packages.update', $package), $this->validPayload([
                'prices' => [
                    // The base currency is dropped by normalization.
                    'GBP' => ['price' => 999, 'stripe_price_id' => 'price_base_ignored'],
                    'usd' => [
                        'price' => '59.00',
                        'stripe_price_id' => 'price_usd_monthly',
                        'annual_price' => '590.00',
                        'annual_stripe_price_id' => 'price_usd_annual',
                    ],
                    'INR' => ['price' => 6500, 'annual_price' => 65000],
                    'JPY' => ['price' => 20000, 'stripe_price_id' => 'price_jpy_unsupported'],
                ],
            ]))
            ->assertOk();

        $this->assertSame(
            [
                'INR' => [
                    'price' => 6500.0,
                    'stripe_price_id' => '',
                    'annual_price' => 65000.0,
                    'annual_stripe_price_id' => '',
                ],
                'USD' => [
                    'price' => 59.0,
                    'stripe_price_id' => 'price_usd_monthly',
                    'annual_price' => 590.0,
                    'annual_stripe_price_id' => 'price_usd_annual',
                ],
            ],
            $package->fresh()->additionalPrices()
        );
    }

    #[Test]
    public function update_accepts_json_and_returns_refreshed_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $response = $this->actingAs($admin)
            ->putJson(route('admin.packages.update', $package), $this->validPayload([
                'name' => 'Edit React Renamed',
                'price' => 59.5,
                'limits' => ['max_members' => null],
            ]));

        $response->assertOk()
            ->assertJsonPath('message', 'Package updated successfully.')
            ->assertJsonPath('payload.form.name', 'Edit React Renamed')
            ->assertJsonPath('payload.form.price', '59.50')
            ->assertJsonPath('payload.form.limits.max_members', null);

        $package->refresh();
        $this->assertSame('Edit React Renamed', $package->name);
        $this->assertNull(data_get($package->limits, 'max_members'));
    }

    #[Test]
    public function update_returns_field_errors_as_json_when_validation_fails(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $this->actingAs($admin)
            ->putJson(route('admin.packages.update', $package), $this->validPayload([
                'code' => '',
                'features' => ['classes_enabled' => true],
                'limits' => ['max_classes' => 0],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code', 'limits.max_classes']);
    }

    #[Test]
    public function destroy_accepts_json_and_returns_redirect_url(): void
    {
        $admin = User::factory()->softwareAdmin()->create();
        $package = $this->createPackage();

        $this->actingAs($admin)
            ->deleteJson(route('admin.packages.destroy', $package))
            ->assertOk()
            ->assertJsonPath('message', 'Package deleted successfully.')
            ->assertJsonPath('redirectUrl', route('admin.packages.index', absolute: false));

        $this->assertDatabaseMissing('gym_packages', ['id' => $package->id]);
    }

    #[Test]
    public function non_admin_cannot_load_edit_payload_or_update(): void
    {
        $user = User::factory()->create();
        $package = $this->createPackage();

        $this->actingAs($user)
            ->getJson(route('admin.packages.edit', $package))
            ->assertForbidden();

        $this->actingAs($user)
            ->putJson(route('admin.packages.update', $package), $this->validPayload())
            ->assertForbidden();
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'pkg-edit-react',
            'name' => 'Edit React',
            'description' => 'Edit page test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'reach_enabled' => false,
                'website_enabled' => false,
            ],
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 500,
                'max_gyms' => 1,
                'max_classes' => 3,
                'max_trainers' => 2,
                'kiosk_licenses' => 1,
                'kiosk_pos_licenses' => 0,
            ],
        ]);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'code' => 'pkg-edit-react',
            'name' => 'Edit React',
            'description' => 'Edit page test package',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => false,
                'reports_enabled' => true,
                'reach_enabled' => false,
                'website_enabled' => false,
                'kiosk_qr_code' => false,
                'fingerprint' => false,
                'kiosk_rfid' => false,
            ],
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 500,
                'max_gyms' => 1,
                'max_classes' => 3,
                'max_trainers' => 2,
                'kiosk_licenses' => 1,
                'kiosk_pos_licenses' => 0,
            ],
        ], $overrides);
    }
}
