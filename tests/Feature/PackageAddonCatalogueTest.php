<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\PackageAddon;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PackageAddonCatalogueTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_catalogue_ships_with_the_seven_system_addons_and_custom_website(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertSame([
            'extra_kiosk',
            'pos',
            'qr_access',
            'fingerprint_access',
            'rfid_access',
            'branded_app',
            'custom_website',
            'classes',
            'telephone_app',
        ], $service->keys());

        $customWebsite = $service->definition(PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->assertSame('Your own domain + Pick a design', $customWebsite['label']);
        $this->assertSame(6600, $customWebsite['unit_amount_pence']);
        $this->assertSame('website', $customWebsite['grants_feature']);
        $this->assertFalse($customWebsite['is_system']);
        $this->assertTrue($service->definition('pos')['is_system']);

        $telephoneApp = $service->definition(PackageAddonConfigService::TELEPHONE_APP);

        $this->assertSame('Telephone Management App', $telephoneApp['label']);
        $this->assertSame(33700, $telephoneApp['unit_amount_pence']);
        $this->assertSame(337000, $telephoneApp['annual_unit_amount_pence']);
        $this->assertTrue($telephoneApp['is_system']);
    }

    public function test_custom_website_addon_grants_the_website_feature_to_a_package_without_it(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));

        $this->assertFalse($gym->hasFeature('website'));

        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->assertTrue($gym->fresh()->hasFeature('website'));
    }

    public function test_inactive_custom_website_addon_does_not_grant_the_website_feature(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));

        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);
        GymPackageAddon::query()
            ->where('gym_id', $gym->id)
            ->update(['status' => 'inactive', 'quantity' => 0]);

        $this->assertFalse($gym->fresh()->hasFeature('website'));
    }

    public function test_package_that_already_includes_the_website_cannot_buy_the_addon(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $withWebsite = $this->paidPackage(['website_enabled' => true]);
        $withoutWebsite = $this->paidPackage(['website_enabled' => false]);

        $this->assertFalse($service->packageCanBuy($withWebsite, PackageAddonConfigService::CUSTOM_WEBSITE));
        $this->assertTrue($service->packageIncludes($withWebsite, PackageAddonConfigService::CUSTOM_WEBSITE));

        $this->assertTrue($service->packageCanBuy($withoutWebsite, PackageAddonConfigService::CUSTOM_WEBSITE));
        $this->assertFalse($service->packageIncludes($withoutWebsite, PackageAddonConfigService::CUSTOM_WEBSITE));
    }

    public function test_free_or_inactive_packages_cannot_buy_the_custom_website_addon(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertFalse($service->packageCanBuy(null, PackageAddonConfigService::CUSTOM_WEBSITE));
        $this->assertFalse($service->packageCanBuy(
            $this->paidPackage(['website_enabled' => false], ['price' => 0]),
            PackageAddonConfigService::CUSTOM_WEBSITE
        ));
        $this->assertFalse($service->packageCanBuy(
            $this->paidPackage(['website_enabled' => false], ['is_active' => false]),
            PackageAddonConfigService::CUSTOM_WEBSITE
        ));
    }

    public function test_admin_can_create_an_addon_that_unlocks_a_feature(): void
    {
        $response = $this->actingAs($this->softwareAdmin())->postJson(route('admin.addons.store'), [
            'key' => 'member_app_extras',
            'label' => 'Member App Extras',
            'description' => 'Extra tools inside the member app.',
            'stripe_price_id' => 'price_member_app_extras',
            'unit_amount_pence' => 2500,
            'quantity_mode' => 'fixed',
            'grants_feature' => 'reach',
            'category' => 'Engagement',
            'category_tone' => 'pink',
            'icon' => 'mobile',
            'is_active' => true,
            'sort_order' => 80,
        ]);

        $response->assertOk();
        $response->assertJsonPath('success', true);

        $this->assertDatabaseHas('package_addons', [
            'key' => 'member_app_extras',
            'label' => 'Member App Extras',
            'unit_amount_pence' => 2500,
            'grants_feature' => 'reach',
            'is_system' => false,
        ]);

        $gym = $this->gymForPackage($this->paidPackage(['reach_enabled' => false]));
        $this->activateAddon($gym, 'member_app_extras');

        $this->assertTrue($gym->fresh()->hasFeature('reach'));
    }

    public function test_created_addon_key_is_slugified_and_must_be_unique(): void
    {
        $admin = $this->softwareAdmin();

        $this->actingAs($admin)->postJson(route('admin.addons.store'), [
            'key' => 'Towel Service',
            'label' => 'Towel Service',
            'unit_amount_pence' => 500,
        ])->assertOk();

        $this->assertDatabaseHas('package_addons', ['key' => 'towel_service']);

        $this->actingAs($admin)->postJson(route('admin.addons.store'), [
            'key' => 'towel_service',
            'label' => 'Towel Service Again',
            'unit_amount_pence' => 500,
        ])->assertUnprocessable()->assertJsonValidationErrors(['key']);
    }

    public function test_admin_can_update_an_addon(): void
    {
        $addon = PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->firstOrFail();

        $response = $this->actingAs($this->softwareAdmin())->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'custom_website',
            'label' => 'Custom Website',
            'description' => 'A public website for the gym.',
            'stripe_price_id' => 'price_custom_website_live',
            'unit_amount_pence' => 8900,
            'quantity_mode' => 'fixed',
            'grants_feature' => 'website',
            'is_active' => true,
        ]);

        $response->assertOk()->assertJsonPath('success', true);

        $this->assertDatabaseHas('package_addons', [
            'key' => 'custom_website',
            'stripe_price_id' => 'price_custom_website_live',
            'unit_amount_pence' => 8900,
        ]);
    }

    public function test_system_addons_cannot_be_deleted_or_rekeyed(): void
    {
        $admin = $this->softwareAdmin();
        $pos = PackageAddon::query()->where('key', PackageAddonConfigService::POS)->firstOrFail();

        $this->actingAs($admin)
            ->deleteJson(route('admin.addons.destroy', $pos->id))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('package_addons', ['key' => 'pos']);

        $this->actingAs($admin)->putJson(route('admin.addons.update-addon', $pos->id), [
            'key' => 'pos_renamed',
            'label' => 'POS Terminal',
            'unit_amount_pence' => 9900,
        ])->assertOk();

        // The label saves, but the key a built-in add-on bills under does not move.
        $this->assertDatabaseHas('package_addons', ['id' => $pos->id, 'key' => 'pos']);
        $this->assertDatabaseMissing('package_addons', ['key' => 'pos_renamed']);
    }

    public function test_addon_in_active_use_cannot_be_deleted(): void
    {
        $admin = $this->softwareAdmin();
        $addon = PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->firstOrFail();

        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);

        $this->actingAs($admin)
            ->deleteJson(route('admin.addons.destroy', $addon->id))
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('package_addons', ['key' => 'custom_website']);
    }

    /**
     * Each gym's add-on row and Stripe item are found by the key. Renaming it
     * under a paying gym took the feature away and left the owner unable to
     * switch it off while Stripe kept charging.
     */
    public function test_custom_addon_key_cannot_be_renamed_once_a_gym_has_it(): void
    {
        $admin = $this->softwareAdmin();
        $addon = PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->firstOrFail();

        $gym = $this->gymForPackage($this->paidPackage(['website_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CUSTOM_WEBSITE);

        $form = $this->actingAs($admin)->get(route('admin.addons.edit', $addon->id))
            ->assertOk()
            ->viewData('adminAddonCreatePayload');
        $this->assertFalse($form['features']['canEditKey']);
        $this->assertNotEmpty($form['features']['keyLockedReason']);

        $this->actingAs($admin)->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'custom_site',
            'label' => 'Custom Site',
            'unit_amount_pence' => 8900,
            'grants_feature' => 'website',
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('key');

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'custom_website', 'label' => $addon->label]);
        $this->assertTrue($gym->fresh()->hasFeature('website'));

        // A switched-off row still ties the key: the gym turns it back on through it.
        GymPackageAddon::query()->where('gym_id', $gym->id)->update(['status' => 'inactive', 'quantity' => 0]);

        $this->actingAs($admin)->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'custom_site',
            'label' => 'Custom Site',
            'unit_amount_pence' => 8900,
        ])->assertStatus(422);

        // The name can still change as long as the key stays.
        $this->actingAs($admin)->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'custom_website',
            'label' => 'Custom Site',
            'unit_amount_pence' => 8900,
            'grants_feature' => 'website',
        ])->assertOk();

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'custom_website', 'label' => 'Custom Site']);
    }

    public function test_custom_addon_key_can_be_renamed_while_no_gym_has_it(): void
    {
        $addon = PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->firstOrFail();

        $this->actingAs($this->softwareAdmin())->putJson(route('admin.addons.update-addon', $addon->id), [
            'key' => 'custom_site',
            'label' => 'Custom Site',
            'unit_amount_pence' => 8900,
        ])->assertOk();

        $this->assertDatabaseHas('package_addons', ['id' => $addon->id, 'key' => 'custom_site']);
    }

    public function test_unused_custom_addon_can_be_deleted(): void
    {
        $addon = PackageAddon::query()->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)->firstOrFail();

        $this->actingAs($this->softwareAdmin())
            ->deleteJson(route('admin.addons.destroy', $addon->id))
            ->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseMissing('package_addons', ['key' => 'custom_website']);
    }

    public function test_switched_off_addon_is_not_sellable(): void
    {
        PackageAddon::query()
            ->where('key', PackageAddonConfigService::CUSTOM_WEBSITE)
            ->update(['is_active' => false]);

        $service = $this->app->make(PackageAddonConfigService::class);

        $this->assertNotContains(PackageAddonConfigService::CUSTOM_WEBSITE, $service->activeKeys());
        $this->assertFalse($service->packageCanBuy(
            $this->paidPackage(['website_enabled' => false]),
            PackageAddonConfigService::CUSTOM_WEBSITE
        ));
        // Still a known key, so existing billing rows keep resolving.
        $this->assertContains(PackageAddonConfigService::CUSTOM_WEBSITE, $service->keys());
    }

    public function test_gym_billing_page_lists_a_newly_created_addon(): void
    {
        $this->withoutVite();

        PackageAddon::query()->create([
            'key' => 'towel_service',
            'label' => 'Towel Service',
            'description' => 'Fresh towels for every visit.',
            'stripe_price_id' => 'price_towel_service',
            'unit_amount_pence' => 500,
            'currency' => 'GBP',
            'price_suffix' => '/month',
            'category' => 'Operations',
            'category_tone' => 'blue',
            'icon' => 'addon',
            'eligibility_rule' => 'paid_package',
            'quantity_mode' => 'fixed',
            'is_active' => true,
            'is_system' => false,
            'sort_order' => 90,
        ]);

        $package = $this->paidPackage(['website_enabled' => false]);
        $gym = $this->gymForPackage($package);
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'is_active' => true,
            'approved_at' => now(),
        ]);

        $this->actingAs($owner)
            ->get(route('settings.billing'))
            ->assertOk()
            ->assertSee('Towel Service')
            ->assertSee('£5/month')
            ->assertSee(route('settings.billing.addons.enable', 'towel_service'), false);
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>  $overrides
     */
    private function paidPackage(array $features = [], array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'catalogue-'.uniqid(),
            'name' => 'Catalogue Test',
            'description' => 'Catalogue test package',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => array_merge(['classes_enabled' => true], $features),
            'limits' => [],
        ], $overrides));
    }

    private function gymForPackage(GymPackage $package): Gym
    {
        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
        ]);
    }

    private function activateAddon(Gym $gym, string $key, int $quantity = 1): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => $quantity,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}",
        ]);
    }
}
