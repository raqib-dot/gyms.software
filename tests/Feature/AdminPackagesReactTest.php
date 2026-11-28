<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AdminPackagesReactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // The 2026_09_16 reprice migration seeds the basic/scale/pro catalogue
        // rows at migrate time; these tests build their own package rows.
        GymPackage::query()->whereIn('code', ['basic', 'scale', 'pro'])->delete();
    }

    public function test_gym_packages_page_bootstraps_react_payload(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $basic = GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Essential tools for small gyms.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 29.00,
            'billing_period' => 'monthly',
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 5000,
                'kiosk_licenses' => 1,
            ],
        ]);

        GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Unlimited power. Maximum control.',
            'display_order' => 6,
            'is_active' => false,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 399.00,
            'billing_period' => 'monthly',
            'limits' => [
                'max_members' => null,
                'monthly_email_limit' => null,
                'kiosk_licenses' => 10,
            ],
        ]);

        Gym::factory()->count(2)->create([
            'gym_package_id' => $basic->id,
            'subscription_status' => 'active',
        ]);

        $response = $this->actingAs($admin)->get(route('admin.packages.index'));

        $response->assertOk();
        $response->assertSee('id="admin-packages-root"', false);
        $response->assertSee('id="admin-packages-props"', false);
        $response->assertSee('data-admin-packages-entry="resources/js/admin-packages/index.jsx"', false);
        $response->assertSee('"title":"Gym Packages"', false);
        $response->assertSee('"code":"basic"', false);
        $response->assertSee('"assignedGyms":2', false);
        $response->assertSee('"status":{"label":"Active"', false);
        $response->assertSee('"visibility":{"label":"Public"', false);
        $response->assertSee('"stats"', false);
        $response->assertSee('"label":"Total packages"', false);
        $response->assertSee('"label":"Assigned gyms"', false);
        $response->assertSee(route('admin.packages.create', absolute: false));
        $response->assertSee(route('admin.packages.edit', $basic, absolute: false));
        $response->assertDontSee('<table class="table', false);
    }

    public function test_packages_react_source_uses_one_theme_agnostic_page(): void
    {
        $jsx = file_get_contents(resource_path('js/admin-packages/index.jsx'));
        $css = file_get_contents(resource_path('css/admin-packages.css'));

        $this->assertStringContainsString('function AdminPackagesPage', $jsx);
        $this->assertStringContainsString('function PackageStats', $jsx);
        $this->assertStringContainsString('function PackagesTable', $jsx);
        $this->assertStringContainsString('html.dark .admin-packages-react', $css);
        $this->assertStringNotContainsString('useDarkTheme', $jsx);
        $this->assertStringNotContainsString('isDark ?', $jsx);
        $this->assertDoesNotMatchRegularExpression('/function\s+Dark[A-Z]/', $jsx);
        $this->assertStringNotContainsString('apkg-dark-', $css);
    }

    public function test_packages_react_source_uses_premium_table_management_layout(): void
    {
        $jsx = file_get_contents(resource_path('js/admin-packages/index.jsx'));
        $css = file_get_contents(resource_path('css/admin-packages.css'));

        $this->assertStringContainsString('function TableSettingsPanel', $jsx);
        $this->assertStringContainsString('function HelpTipsDrawer', $jsx);
        $this->assertStringContainsString('function SelectedPackagesBar', $jsx);
        $this->assertStringContainsString('selectedIds', $jsx);
        $this->assertStringContainsString('sortConfig', $jsx);
        $this->assertStringContainsString('apk-actions-col', $jsx);
        $this->assertStringContainsString('apk-limit-list', $jsx);
        $this->assertStringNotContainsString('function SupportPanel', $jsx);

        $this->assertStringContainsString('grid-template-columns: repeat(4', $css);
        $this->assertStringContainsString('.apk-actions-col', $css);
        $this->assertStringContainsString('position: sticky', $css);
        $this->assertStringContainsString('white-space: nowrap', $css);
        $this->assertStringContainsString('.apk-selected-bar', $css);
        $this->assertStringContainsString('.apk-table-settings-panel', $css);
        $this->assertStringContainsString('.apk-help-drawer', $css);
        $this->assertStringContainsString('.apk-limit-list', $css);
        $this->assertStringNotContainsString('apk-side-panel', $css);
    }

    public function test_packages_payload_polishes_generic_package_copy_without_overwriting_custom_descriptions(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Flexible tools for your gym.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'limits' => [
                'max_members' => 100,
                'monthly_email_limit' => 500,
                'kiosk_licenses' => 1,
            ],
        ]);

        GymPackage::query()->create([
            'code' => 'custom',
            'name' => 'Custom',
            'description' => 'A bespoke enterprise contract.',
            'display_order' => 2,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 999.00,
            'billing_period' => 'monthly',
            'limits' => [
                'max_members' => 2000,
                'monthly_email_limit' => 15000,
                'kiosk_licenses' => 4,
            ],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.packages.index'));

        $response->assertOk();
        $response->assertSee('"description":"Essential tools for small gyms."', false);
        $response->assertSee('"description":"A bespoke enterprise contract."', false);
        $response->assertSee('"label":"Email sends","value":"500"', false);
        $response->assertSee('"label":"Kiosks","value":"1"', false);
        $response->assertSee('"helper":"Available to gyms"', false);
        $response->assertSee('"helper":"Gyms currently using packages"', false);
    }

    public function test_packages_export_returns_current_filtered_rows_as_csv(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        GymPackage::query()->create([
            'code' => 'basic',
            'name' => 'Basic',
            'description' => 'Essential tools for small gyms.',
            'display_order' => 1,
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'limits' => ['max_members' => 100, 'monthly_email_limit' => 500, 'kiosk_licenses' => 1],
        ]);

        GymPackage::query()->create([
            'code' => 'pro',
            'name' => 'Pro',
            'description' => 'Maximum capacity for serious operators.',
            'display_order' => 2,
            'is_active' => false,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 1099.00,
            'billing_period' => 'monthly',
            'limits' => ['max_members' => 10000, 'monthly_email_limit' => 30000, 'kiosk_licenses' => 20],
        ]);

        $response = $this->actingAs($admin)->get(route('admin.packages.index', [
            'export' => 'csv',
            'status' => 'active',
        ]));

        $this->assertStringContainsString('attachment; filename="gym-packages', (string) $response->headers->get('content-disposition'));
        $content = method_exists($response, 'streamedContent') ? $response->streamedContent() : (string) $response->getContent();

        $this->assertStringContainsString('Code,Package,Price,Billing,Members,"Email sends",Kiosks,Status,Visibility,"Assigned gyms","Last updated"', $content);
        $this->assertStringContainsString('basic,Basic,49.00,Monthly,100,500,1,Active,Public,0', $content);
        $this->assertStringNotContainsString('pro,Pro', $content);
    }

    public function test_packages_react_source_contains_final_table_polish_behaviour(): void
    {
        $jsx = file_get_contents(resource_path('js/admin-packages/index.jsx'));
        $css = file_get_contents(resource_path('css/admin-packages.css'));

        $this->assertStringContainsString('function formatPrice', $jsx);
        $this->assertStringContainsString('function formatPeriod', $jsx);
        $this->assertStringContainsString('function RowActionMenu', $jsx);
        $this->assertStringContainsString('indeterminate', $jsx);
        $this->assertStringContainsString('hasActiveFilters', $jsx);
        $this->assertStringContainsString("export=csv", $jsx);
        $this->assertStringContainsString('apk-checkbox', $jsx);
        $this->assertStringNotContainsString('onClearFilters', $jsx);

        $this->assertStringContainsString('.apk-checkbox', $css);
        $this->assertStringContainsString('appearance: none', $css);
        $this->assertStringContainsString('.apk-clear-filters', $css);
        $this->assertStringContainsString('.apk-row-menu', $css);
        $this->assertStringContainsString('--apk-sticky-shadow: -1px 0 0', $css);
        $this->assertStringContainsString('background-image: none', $css);
    }

    public function test_package_list_actions_change_status_and_visibility(): void
    {
        config()->set('cluster.node_role', 'admin');

        $admin = User::factory()->softwareAdmin()->create([
            'gym_id' => null,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $retired = $this->listedPackage('retired', ['is_active' => true, 'is_public' => true]);
        $draft = $this->listedPackage('draft', ['is_active' => false, 'is_public' => true]);
        $untouched = $this->listedPackage('untouched', ['is_active' => true, 'is_public' => true]);

        $this->actingAs($admin)
            ->get(route('admin.packages.index'))
            ->assertOk()
            ->assertSee('"status":"'.route('admin.packages.status', absolute: false).'"', false);

        // Archive: the package stops being offered to new gyms.
        $this->actingAs($admin)
            ->patchJson(route('admin.packages.status'), [
                'ids' => [$retired->id],
                'is_active' => false,
                'is_public' => false,
            ])
            ->assertOk()
            ->assertJsonPath('message', '1 package updated.');

        $this->assertFalse($retired->refresh()->is_active);
        $this->assertFalse($retired->is_public);

        // Publish leaves visibility alone; Set Private leaves status alone.
        $this->actingAs($admin)
            ->patchJson(route('admin.packages.status'), ['ids' => [$draft->id, $retired->id], 'is_active' => true])
            ->assertOk()
            ->assertJsonPath('message', '2 packages updated.');

        $this->assertTrue($draft->refresh()->is_active);
        $this->assertTrue($draft->is_public);
        $this->assertTrue($retired->refresh()->is_active);
        $this->assertFalse($retired->is_public);

        $this->assertTrue($untouched->refresh()->is_active);
        $this->assertTrue($untouched->is_public);

        $this->actingAs($admin)
            ->patchJson(route('admin.packages.status'), ['ids' => [$draft->id]])
            ->assertStatus(422);
    }

    public function test_package_list_status_change_is_admin_only(): void
    {
        config()->set('cluster.node_role', 'admin');

        $package = $this->listedPackage('retired', ['is_active' => true, 'is_public' => true]);
        $owner = User::factory()->create(['approved_at' => now(), 'is_active' => true]);

        $this->actingAs($owner)
            ->patchJson(route('admin.packages.status'), ['ids' => [$package->id], 'is_active' => false])
            ->assertForbidden();

        $this->assertTrue($package->refresh()->is_active);
    }

    public function test_package_list_has_no_buttons_without_a_working_action(): void
    {
        $jsx = file_get_contents(resource_path('js/admin-packages/index.jsx'));

        $this->assertStringNotContainsString('todo-action', $jsx);
        $this->assertStringNotContainsString('onTodoAction', $jsx);
        $this->assertStringNotContainsString('Duplicate', $jsx);
        $this->assertStringNotContainsString('Save view', $jsx);
        $this->assertStringContainsString('routes.status', $jsx);
    }

    private function listedPackage(string $code, array $attributes): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => $code,
            'name' => ucfirst($code),
            'display_order' => 1,
            'currency' => 'GBP',
            'price' => 49.00,
            'billing_period' => 'monthly',
            'limits' => ['max_members' => 100, 'monthly_email_limit' => 500, 'kiosk_licenses' => 1],
        ], $attributes));
    }
}
