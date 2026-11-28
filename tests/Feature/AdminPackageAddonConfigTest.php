<?php

namespace Tests\Feature;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\GymPackage;
use App\Models\PackageAddon;
use App\Models\Setting;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use App\Services\ServerConnector;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Mockery;
use Tests\TestCase;

class AdminPackageAddonConfigTest extends TestCase
{
    use RefreshDatabase;

    public function test_software_admin_addons_page_shows_recurring_package_addon_price_fields(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->withoutVite();

        $response = $this->actingAs($admin)->get(route('admin.addons.index'));

        $response->assertOk();
        $response->assertSee('id="admin-addons-root"', false);
        $response->assertSee('id="admin-addons-props"', false);
        $response->assertSee('data-admin-addons-entry="resources/js/admin/addons/index.jsx"', false);
        $response->assertSee('"title":"Package Add-ons"', false);
        $response->assertSee('"updateUrl":"'.route('admin.addons.update', absolute: false).'"', false);
        $response->assertSee('"createUrl":"'.route('admin.addons.create', absolute: false).'"', false);
        $response->assertSee('"canCreateDynamicAddons":true', false);
        $response->assertSee('"canEditEligibilityRules":false', false);
        $response->assertSee('"canSyncStripe":false', false);
        $response->assertSee('"hasStripeEvents":false', false);
        $response->assertSee('Package Add-ons');
        $response->assertSee('Extra Kiosks');
        $response->assertSee('extra_kiosk_stripe_price_id', false);
        $response->assertSee('extra_kiosk_unit_amount_pence', false);
        $response->assertSee('extra_kiosk_annual_stripe_price_id', false);
        $response->assertSee('extra_kiosk_annual_unit_amount_pence', false);
        $response->assertSee('POS Terminal');
        $response->assertSee('pos_stripe_price_id', false);
        $response->assertSee('QR Access');
        $response->assertSee('qr_access_stripe_price_id', false);
        $response->assertSee('Fingerprint Access');
        $response->assertSee('fingerprint_access_stripe_price_id', false);
        $response->assertSee('RFID Access');
        $response->assertSee('rfid_access_stripe_price_id', false);
        $response->assertSee('Custom App (Android + iOS + Web)');
        $response->assertSee('branded_app_stripe_price_id', false);
        $response->assertSee('branded_app_unit_amount_pence', false);
        $response->assertDontSee('Legacy bundled access methods');
        $response->assertDontSee('Starter Suite');
        $response->assertDontSee('Subscription created - Custom App (Android + iOS + Web)');
    }

    public function test_admin_addons_page_react_source_matches_live_wiring_structure(): void
    {
        $jsx = file_get_contents(resource_path('js/admin/addons/index.jsx'));
        $page = file_get_contents(resource_path('js/admin/addons/pages/AddonsIndexPage.jsx'));
        $table = file_get_contents(resource_path('js/admin/addons/components/AddonTable.jsx'));
        $payload = file_get_contents(resource_path('js/admin/addons/lib/addonPayload.js'));
        $css = file_get_contents(resource_path('css/admin-addons.css'));

        $this->assertStringContainsString('mountAdminAddons', $jsx);
        $this->assertStringContainsString('function AddonsIndexPage', $page);
        $this->assertStringContainsString('AddonSummaryCards', $page);
        $this->assertStringContainsString('AddonStripeStatusPanel', $page);
        $this->assertStringContainsString('AddonCheckoutPreview', $page);
        $this->assertStringContainsString('AddonEligibilityPanel', $page);
        $this->assertStringContainsString('AddonRecentStripeEvents', $page);
        $this->assertStringContainsString('AddonStickySaveBar', $page);
        $this->assertStringContainsString('buildAddonUpdatePayload', $payload);
        $this->assertStringContainsString('normalizeServerAddons', $payload);
        $this->assertStringContainsString('penceToGbpInput', $payload);
        $this->assertStringContainsString('gbpInputToPence', $payload);
        $this->assertStringContainsString('adm-addons-table', $table);
        $this->assertStringContainsString('admin-addons-react', $css);
        $this->assertStringContainsString('html.dark .admin-addons-react', $css);
        $this->assertStringContainsString('.adm-addons-table', $css);
        $this->assertStringContainsString('.adm-addons-savebar', $css);
    }

    public function test_software_admin_addons_update_supports_json_save_with_existing_field_names(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->putJson(route('admin.addons.update'), [
            'extra_kiosk_stripe_price_id' => 'price_extra_kiosk_json',
            'extra_kiosk_unit_amount_pence' => 3100,
            'extra_kiosk_annual_stripe_price_id' => 'price_extra_kiosk_annual_json',
            'extra_kiosk_annual_unit_amount_pence' => 31000,
            'pos_stripe_price_id' => 'price_pos_json',
            'pos_unit_amount_pence' => 9900,
            'qr_access_stripe_price_id' => 'price_qr_json',
            'qr_access_unit_amount_pence' => 3900,
            'fingerprint_access_stripe_price_id' => 'price_fingerprint_json',
            'fingerprint_access_unit_amount_pence' => 4900,
            'rfid_access_stripe_price_id' => 'price_rfid_json',
            'rfid_access_unit_amount_pence' => 4900,
            'branded_app_stripe_price_id' => 'price_branded_json',
            'branded_app_unit_amount_pence' => 14900,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);
        $response->assertJsonPath('addons.0.key', 'extra_kiosk');
        $response->assertJsonPath('addons.0.stripe_price_id', 'price_extra_kiosk_json');
        $response->assertJsonPath('addons.0.unit_amount_pence', 3100);
        $response->assertJsonPath('addons.0.annual_stripe_price_id', 'price_extra_kiosk_annual_json');
        $response->assertJsonPath('addons.0.annual_unit_amount_pence', 31000);

        $this->assertSame('price_extra_kiosk_json', Setting::get('services.package_addons.extra_kiosk.stripe_price_id'));
        $this->assertSame(3100, Setting::get('services.package_addons.extra_kiosk.unit_amount_pence'));
        $this->assertSame('price_extra_kiosk_annual_json', Setting::get('services.package_addons.extra_kiosk.annual_stripe_price_id'));
        $this->assertSame(31000, Setting::get('services.package_addons.extra_kiosk.annual_unit_amount_pence'));

        $this->assertDatabaseHas('package_addons', [
            'key' => 'extra_kiosk',
            'annual_stripe_price_id' => 'price_extra_kiosk_annual_json',
            'annual_unit_amount_pence' => 31000,
        ]);
    }

    public function test_software_admin_addons_json_validation_errors_use_existing_field_names(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->putJson(route('admin.addons.update'), [
            'extra_kiosk_stripe_price_id' => 'price_extra_kiosk_json',
            'extra_kiosk_unit_amount_pence' => -1,
        ]);

        $response->assertUnprocessable();
        $response->assertJsonValidationErrors(['extra_kiosk_unit_amount_pence']);
    }

    public function test_software_admin_create_addon_page_renders_a_working_form(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->withoutVite();

        $response = $this->actingAs($admin)->get(route('admin.addons.create'));

        $response->assertOk();
        $response->assertSee('id="admin-addon-create-root"', false);
        $response->assertSee('data-admin-addon-create-entry="resources/js/admin/addons/create.jsx"', false);
        $response->assertSee('"canCreateDynamicAddons":true', false);
        $response->assertSee('"submit":"'.route('admin.addons.store', absolute: false).'"', false);
        $response->assertDontSee('Dynamic add-on creation is not enabled yet.');
        $response->assertDontSee('admin-addons-drawer');
        $response->assertDontSee('admin-addons-modal');
    }

    public function test_legacy_create_addon_path_redirects_to_the_new_route(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get('/admin/billing/addons/create');

        $response->assertRedirect('/admin/addons/create');
    }

    public function test_software_admin_addons_page_saves_recurring_package_addon_price_settings(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->put(route('admin.addons.update'), [
            'extra_kiosk_stripe_price_id' => 'price_extra_kiosk_new',
            'extra_kiosk_unit_amount_pence' => '2900',
            'pos_stripe_price_id' => 'price_pos_new',
            'pos_unit_amount_pence' => '9900',
            'qr_access_stripe_price_id' => 'price_qr_access_new',
            'qr_access_unit_amount_pence' => '3900',
            'fingerprint_access_stripe_price_id' => 'price_fingerprint_access_new',
            'fingerprint_access_unit_amount_pence' => '4900',
            'rfid_access_stripe_price_id' => 'price_rfid_access_new',
            'rfid_access_unit_amount_pence' => '4900',
            'branded_app_stripe_price_id' => 'price_branded_app_new',
            'branded_app_unit_amount_pence' => '14900',
            'branded_app_annual_stripe_price_id' => 'price_branded_app_annual_new',
            'branded_app_annual_unit_amount_pence' => '149000',
        ]);

        $response->assertRedirect(route('admin.addons.index'));
        $response->assertSessionHas('success');

        $this->assertSame('price_extra_kiosk_new', Setting::get('services.package_addons.extra_kiosk.stripe_price_id'));
        $this->assertSame(2900, Setting::get('services.package_addons.extra_kiosk.unit_amount_pence'));
        $this->assertSame('price_pos_new', Setting::get('services.package_addons.pos.stripe_price_id'));
        $this->assertSame(9900, Setting::get('services.package_addons.pos.unit_amount_pence'));
        $this->assertSame('price_qr_access_new', Setting::get('services.package_addons.qr_access.stripe_price_id'));
        $this->assertSame(3900, Setting::get('services.package_addons.qr_access.unit_amount_pence'));
        $this->assertSame('price_fingerprint_access_new', Setting::get('services.package_addons.fingerprint_access.stripe_price_id'));
        $this->assertSame(4900, Setting::get('services.package_addons.fingerprint_access.unit_amount_pence'));
        $this->assertSame('price_rfid_access_new', Setting::get('services.package_addons.rfid_access.stripe_price_id'));
        $this->assertSame(4900, Setting::get('services.package_addons.rfid_access.unit_amount_pence'));
        $this->assertSame('price_branded_app_new', Setting::get('services.package_addons.branded_app.stripe_price_id'));
        $this->assertSame(14900, Setting::get('services.package_addons.branded_app.unit_amount_pence'));
        $this->assertSame('price_branded_app_annual_new', Setting::get('services.package_addons.branded_app.annual_stripe_price_id'));
        $this->assertSame(149000, Setting::get('services.package_addons.branded_app.annual_unit_amount_pence'));
    }

    public function test_retired_admin_billing_index_redirects_to_platform_billing(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $response = $this->actingAs($admin)->get(route('admin.billing.index'));

        $response->assertRedirect(route('admin.billing.payments'));
    }

    public function test_admin_node_internal_endpoint_serves_the_full_addon_catalogue(): void
    {
        config()->set('cluster.node_role', 'admin');

        PackageAddon::query()->where('key', 'extra_kiosk')->update([
            'stripe_price_id' => 'price_extra_kiosk',
            'unit_amount_pence' => 3000,
        ]);
        PackageAddon::query()->where('key', 'pos')->update([
            'stripe_price_id' => 'price_pos',
            'unit_amount_pence' => 10000,
        ]);

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/package-addons');

        $response->assertOk()->assertJson([
            'success' => true,
            'package_addons' => [
                'extra_kiosk' => [
                    'stripe_price_id' => 'price_extra_kiosk',
                    'unit_amount_pence' => 3000,
                    'quantity_mode' => 'variable',
                ],
                'pos' => [
                    'stripe_price_id' => 'price_pos',
                    'unit_amount_pence' => 10000,
                ],
            ],
        ]);

        // Client nodes need the presentation and entitlement fields, not just prices.
        $response->assertJsonPath('package_addons.custom_website.grants_feature', 'website');
        $response->assertJsonPath('package_addons.custom_website.unit_amount_pence', 6600);
        $response->assertJsonPath('package_addons.custom_website.label', 'Your own domain + Pick a design');
    }

    public function test_client_node_cannot_serve_package_addon_config_endpoint(): void
    {
        config()->set('cluster.node_role', 'client');

        $response = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/package-addons');

        $response->assertStatus(403);
    }

    public function test_child_node_fetches_package_addon_config_from_admin_and_caches_it_in_settings(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/config/package-addons')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('package_addons')->andReturn([
            'extra_kiosk' => [
                'stripe_price_id' => 'price_remote_extra_kiosk',
                'unit_amount_pence' => 3100,
            ],
            'pos' => [
                'stripe_price_id' => 'price_remote_pos',
                'unit_amount_pence' => 10100,
            ],
            'branded_app' => [
                'stripe_price_id' => 'price_remote_branded_app',
                'unit_amount_pence' => 15000,
            ],
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $resolved = $this->app->make(PackageAddonConfigService::class)->resolveConfig();

        $this->assertSame('price_remote_extra_kiosk', $resolved['extra_kiosk']['stripe_price_id']);
        $this->assertSame(3100, $resolved['extra_kiosk']['unit_amount_pence']);
        $this->assertSame('price_remote_pos', $resolved['pos']['stripe_price_id']);
        $this->assertSame(10100, $resolved['pos']['unit_amount_pence']);
        $this->assertSame('price_remote_branded_app', $resolved['branded_app']['stripe_price_id']);
        $this->assertSame(15000, $resolved['branded_app']['unit_amount_pence']);
        $this->assertSame('price_remote_extra_kiosk', Setting::get('services.package_addons.extra_kiosk.stripe_price_id'));
        $this->assertSame(3100, Setting::get('services.package_addons.extra_kiosk.unit_amount_pence'));
        $this->assertSame('price_remote_pos', Setting::get('services.package_addons.pos.stripe_price_id'));
        $this->assertSame(10100, Setting::get('services.package_addons.pos.unit_amount_pence'));
        $this->assertSame('price_remote_branded_app', Setting::get('services.package_addons.branded_app.stripe_price_id'));
        $this->assertSame(15000, Setting::get('services.package_addons.branded_app.unit_amount_pence'));
    }

    public function test_child_node_reuses_resolved_package_addon_config_for_multiple_accessor_calls(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/config/package-addons')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('package_addons')->andReturn([
            'extra_kiosk' => [
                'stripe_price_id' => 'price_once_extra_kiosk',
                'unit_amount_pence' => 3200,
            ],
            'pos' => [
                'stripe_price_id' => 'price_once_pos',
                'unit_amount_pence' => 10200,
            ],
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame('price_once_extra_kiosk', $service->configuredStripePriceId(PackageAddonConfigService::EXTRA_KIOSK));
        $this->assertSame(3200, $service->unitAmountPence(PackageAddonConfigService::EXTRA_KIOSK));
        $this->assertSame('price_once_pos', $service->configuredStripePriceId(PackageAddonConfigService::POS));
        $this->assertSame(10200, $service->addon(PackageAddonConfigService::POS)['unit_amount_pence']);
    }

    public function test_child_node_reuses_scoped_package_addon_config_across_container_resolutions(): void
    {
        config()->set('cluster.node_role', 'client');

        $pending = Mockery::mock(PendingRequest::class);
        $response = Mockery::mock(Response::class);

        $pending->shouldReceive('timeout')->once()->with(15)->andReturnSelf();
        $pending->shouldReceive('get')->once()->with('/api/internal/config/package-addons')->andReturn($response);

        $response->shouldReceive('successful')->once()->andReturn(true);
        $response->shouldReceive('json')->once()->with('success')->andReturn(true);
        $response->shouldReceive('json')->once()->with('package_addons')->andReturn([
            'extra_kiosk' => [
                'stripe_price_id' => 'price_scoped_extra_kiosk',
                'unit_amount_pence' => 3300,
            ],
            'pos' => [
                'stripe_price_id' => 'price_scoped_pos',
                'unit_amount_pence' => 10300,
            ],
            'branded_app' => [
                'stripe_price_id' => 'price_scoped_branded_app',
                'unit_amount_pence' => 15100,
            ],
        ]);

        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->once()->andReturn($pending);
        $this->app->instance(ServerConnector::class, $connector);

        $first = $this->app->make(PackageAddonConfigService::class);
        $second = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame('price_scoped_extra_kiosk', $first->configuredStripePriceId(PackageAddonConfigService::EXTRA_KIOSK));
        $this->assertSame(15100, $second->unitAmountPence(PackageAddonConfigService::BRANDED_APP));
        $this->assertSame($first, $second);
    }

    public function test_package_addon_service_exposes_defaults_and_pos_package_rules(): void
    {
        config()->set('cluster.node_role', 'admin');

        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame(2600, $service->unitAmountPence(PackageAddonConfigService::EXTRA_KIOSK));
        $this->assertSame(9900, $service->unitAmountPence(PackageAddonConfigService::POS));
        $this->assertSame(2200, $service->unitAmountPence(PackageAddonConfigService::QR_ACCESS));
        $this->assertSame(2200, $service->unitAmountPence(PackageAddonConfigService::FINGERPRINT_ACCESS));
        $this->assertSame(2200, $service->unitAmountPence(PackageAddonConfigService::RFID_ACCESS));
        $this->assertSame('branded_app', PackageAddonConfigService::BRANDED_APP);
        $this->assertSame(33700, $service->unitAmountPence(PackageAddonConfigService::BRANDED_APP));
        $this->assertSame('', $service->configuredStripePriceId(PackageAddonConfigService::EXTRA_KIOSK));
        $this->assertSame('', $service->configuredStripePriceId(PackageAddonConfigService::BRANDED_APP));
        $this->assertTrue($service->packageCodeCanBuyPos('basic'));
        $this->assertTrue($service->packageCodeCanBuyPos('starter'));
        $this->assertFalse($service->packageCodeCanBuyPos('growth'));
        $this->assertTrue($service->packageCodeIncludesPos('growth'));
        $this->assertTrue($service->packageCodeIncludesPos('scale'));
        $this->assertTrue($service->packageCodeIncludesPos('business'));
        $this->assertTrue($service->packageCodeIncludesPos('pro'));
        $this->assertFalse($service->packageCodeIncludesPos('starter'));

        $starterWithLegacyPos = $this->packageForAddonRules([
            'code' => 'starter',
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]);
        $growthByTier = $this->packageForAddonRules([
            'code' => 'growth',
            'features' => [],
            'limits' => [],
        ]);
        $growthPlusWithPos = $this->packageForAddonRules([
            'code' => 'growth-plus',
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]);
        $customWithoutPos = $this->packageForAddonRules([
            'code' => 'custom',
            'features' => ['kiosk_pos_enabled' => false],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]);

        $this->assertTrue($service->packageCanBuyPos($starterWithLegacyPos));
        $this->assertFalse($service->packageIncludesPos($starterWithLegacyPos));
        $this->assertFalse($service->packageCanBuyPos($growthByTier));
        $this->assertTrue($service->packageIncludesPos($growthByTier));
        $this->assertFalse($service->packageCanBuyPos($growthPlusWithPos));
        $this->assertTrue($service->packageIncludesPos($growthPlusWithPos));
        $this->assertFalse($service->packageCanBuyPos($customWithoutPos));
        $this->assertFalse($service->packageIncludesPos($customWithoutPos));
    }

    public function test_extra_kiosk_addon_is_only_available_for_active_paid_packages_with_kiosk_access(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertFalse($service->packageCanBuyExtraKiosk(null));
        $this->assertFalse($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'is_active' => false,
            'price' => 49,
            'features' => ['kiosk_signin_register_enabled' => true],
        ])));
        $this->assertFalse($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'is_active' => true,
            'price' => 0,
            'features' => ['kiosk_signin_register_enabled' => true],
        ])));
        $this->assertFalse($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'is_active' => true,
            'price' => 49,
            'features' => ['kiosk_signin_register_enabled' => false],
        ])));
        $this->assertTrue($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'is_active' => true,
            'price' => 49,
            'features' => ['kiosk_signin_register_enabled' => true],
        ])));
        // Each extra kiosk adds a POS terminal, so a plan that includes POS or
        // can buy it may buy extra kiosks without the kiosk feature.
        $this->assertTrue($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'is_active' => true,
            'price' => 49,
            'features' => ['kiosk_pos_enabled' => true],
        ])));
        $this->assertTrue($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'code' => 'basic',
            'is_active' => true,
            'price' => 49,
            'features' => [],
        ])));
        $this->assertFalse($service->packageCanBuyExtraKiosk($this->packageForAddonRules([
            'code' => 'basic',
            'is_active' => true,
            'price' => 0,
            'features' => [],
        ])));
    }

    public function test_package_includes_all_access_methods_only_when_qr_fingerprint_and_rfid_are_included(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertFalse($service->packageIncludesAllAccessMethods(null));
        $this->assertTrue($service->packageIncludesAllAccessMethods($this->packageForAddonRules([
            'features' => [
                'kiosk_qr_code' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'access_rfid' => true,
            ],
        ])));
        $this->assertFalse($service->packageIncludesAllAccessMethods($this->packageForAddonRules([
            'features' => [
                'kiosk_qr_code' => false,
                'kiosk_signin_register_plus_enabled' => true,
                'access_rfid' => true,
            ],
        ])));
        $this->assertFalse($service->packageIncludesAllAccessMethods($this->packageForAddonRules([
            'features' => [
                'kiosk_qr_code' => true,
                'kiosk_signin_register_plus_enabled' => false,
                'access_rfid' => true,
            ],
        ])));
        $this->assertFalse($service->packageIncludesAllAccessMethods($this->packageForAddonRules([
            'features' => [
                'kiosk_qr_code' => true,
                'kiosk_signin_register_plus_enabled' => true,
                'access_rfid' => false,
            ],
        ])));
    }

    public function test_branded_app_addon_is_available_for_active_paid_packages(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertFalse($service->packageCanBuyBrandedApp(null));
        $this->assertFalse($service->packageCanBuyBrandedApp($this->packageForAddonRules([
            'is_active' => false,
            'price' => 49,
        ])));
        $this->assertFalse($service->packageCanBuyBrandedApp($this->packageForAddonRules([
            'is_active' => true,
            'price' => 0,
        ])));
        $this->assertTrue($service->packageCanBuyBrandedApp($this->packageForAddonRules([
            'is_active' => true,
            'price' => 49,
        ])));
    }

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function packageForAddonRules(array $overrides = []): GymPackage
    {
        return new GymPackage(array_merge([
            'code' => 'addon-test',
            'name' => 'Addon Test',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49,
            'billing_period' => 'monthly',
            'features' => [],
            'limits' => [],
        ], $overrides));
    }
}
