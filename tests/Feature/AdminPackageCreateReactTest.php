<?php

namespace Tests\Feature;

use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminPackageCreateReactTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function create_page_bootstraps_react_payload(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->get(route('admin.packages.create'))
            ->assertOk()
            ->assertSee('admin-package-create-root', false)
            ->assertSee('data-admin-package-create-entry="resources/js/admin-package-create/index.jsx"', false)
            ->assertSee('admin-package-create-props', false)
            ->assertDontSee('partials.form', false);
    }

    #[Test]
    public function create_payload_contains_form_defaults_routes_and_stats(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->getJson(route('admin.packages.create'))
            ->assertOk()
            ->assertJsonPath('routes.store', route('admin.packages.store', absolute: false))
            ->assertJsonPath('routes.index', route('admin.packages.index', absolute: false))
            ->assertJsonPath('form.code', '')
            ->assertJsonPath('form.currency', \App\Support\Billing\PlatformCurrency::DEFAULT)
            ->assertJsonPath('form.price', '0.00')
            ->assertJsonPath('form.billing_period', 'monthly')
            ->assertJsonPath('form.is_active', true)
            ->assertJsonPath('form.is_public', true)
            ->assertJsonPath('form.features.classes_enabled', true)
            ->assertJsonPath('form.features.reach_enabled', false)
            ->assertJsonPath('form.limits.max_classes', 1)
            ->assertJsonPath('form.limits.kiosk_licenses', 3)
            ->assertJsonPath('form.limits.monthly_email_limit', 500)
            ->assertJsonPath('form.limits.max_members', null)
            ->assertJsonMissingPath('form.prices')
            ->assertJsonStructure(['stats' => ['totalGyms', 'billableGyms']]);
    }

    #[Test]
    public function store_accepts_json_and_returns_redirect_url(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $response = $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->validPayload());

        $response->assertCreated()
            ->assertJsonPath('message', 'Package created successfully.')
            ->assertJsonPath('redirectUrl', route('admin.packages.index', absolute: false));

        $package = GymPackage::query()->where('code', 'pkg-create-react')->first();
        $this->assertNotNull($package);
        $this->assertSame('Create React', $package->name);
        $this->assertTrue((bool) $package->is_active);
        $this->assertSame(100, data_get($package->limits, 'max_members'));
    }

    #[Test]
    public function store_creates_draft_when_is_active_is_false(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->validPayload(['is_active' => false]))
            ->assertCreated();

        $package = GymPackage::query()->where('code', 'pkg-create-react')->first();
        $this->assertNotNull($package);
        $this->assertFalse((bool) $package->is_active);
    }

    #[Test]
    public function store_returns_field_errors_as_json_when_validation_fails(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->validPayload([
                'code' => '',
                'features' => ['classes_enabled' => true],
                'limits' => ['max_classes' => 0],
            ]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code', 'limits.max_classes']);

        $this->assertDatabaseMissing('gym_packages', ['code' => 'pkg-create-react']);
    }

    #[Test]
    public function store_rejects_duplicate_codes(): void
    {
        $admin = User::factory()->softwareAdmin()->create();

        $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->validPayload())
            ->assertCreated();

        $this->actingAs($admin)
            ->postJson(route('admin.packages.store'), $this->validPayload(['name' => 'Duplicate Code']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['code']);
    }

    #[Test]
    public function non_admin_cannot_load_create_payload_or_store(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)
            ->getJson(route('admin.packages.create'))
            ->assertForbidden();

        $this->actingAs($user)
            ->postJson(route('admin.packages.store'), $this->validPayload())
            ->assertForbidden();

        $this->assertDatabaseMissing('gym_packages', ['code' => 'pkg-create-react']);
    }

    private function validPayload(array $overrides = []): array
    {
        return array_replace_recursive([
            'code' => 'pkg-create-react',
            'name' => 'Create React',
            'description' => 'Create page test package',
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
