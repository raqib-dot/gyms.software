<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\KioskLink;
use App\Models\Terminal;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PackageAddonEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    public function test_extra_kiosk_can_be_used_for_pos_without_buying_a_separate_pos_addon(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 1);

        $this->assertTrue($gym->hasFeature('epos'));
        $this->assertSame(1, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        KioskLink::factory()->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_POS]);
        $this->assertSame(1, $gym->fresh()->effectiveNonPosKioskLicenseLimit());
        $this->assertFalse($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_extra_kiosk_used_for_checkin_cannot_also_create_a_pos_terminal(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 1);
        KioskLink::factory()->count(2)->create(['gym_id' => $gym->id, 'type' => KioskLink::TYPE_CHECK_IN]);

        $this->assertSame(0, $gym->fresh()->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertFalse($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_basic_without_pos_addon_cannot_use_pos(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));

        $this->assertFalse($gym->hasFeature('epos'));
        $this->assertFalse($gym->hasFeature('kiosk_pos_enabled'));
        $this->assertSame(0, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertFalse($gym->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_starter_with_legacy_pos_flags_without_pos_addon_cannot_use_pos(): void
    {
        $gym = $this->gymForPackage($this->package('starter', [
            'features' => ['kiosk_pos_enabled' => true],
            'limits' => ['kiosk_pos_licenses' => 1],
        ]));

        $this->assertFalse($gym->hasFeature('epos'));
        $this->assertFalse($gym->hasFeature('kiosk_pos_enabled'));
        $this->assertSame(0, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertFalse($gym->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_basic_with_active_pos_addon_can_use_one_pos_license(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $this->activateAddon($gym, PackageAddonConfigService::POS);

        $gym = $gym->fresh();

        $this->assertTrue($gym->hasFeature('epos'));
        $this->assertTrue($gym->hasFeature('kiosk_pos_enabled'));
        $this->assertSame(1, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_pos_addon_allows_one_card_reader_terminal_on_basic_package(): void
    {
        $gym = $this->gymForPackage($this->package('basic', [
            'limits' => [
                'max_pos_terminals' => 0,
            ],
        ]));
        $this->activateAddon($gym, PackageAddonConfigService::POS);

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);

        $this->assertSame(1, Terminal::query()
            ->where('gym_id', $gym->id)
            ->where('device_type', 'card_reader')
            ->count());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('This package allows up to 1 POS terminal(s) (card readers).');

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Cafe card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);
    }

    public function test_pos_addon_counts_pos_kiosk_link_against_card_reader_capacity(): void
    {
        $gym = $this->gymForPackage($this->package('basic', [
            'limits' => [
                'max_pos_terminals' => 0,
            ],
        ]));
        $this->activateAddon($gym, PackageAddonConfigService::POS);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
        ]);

        $this->assertFalse($gym->fresh()->canIssueKioskLink(KioskLink::TYPE_POS));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('This package allows up to 1 POS terminal(s) (card readers).');

        Terminal::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Reception card reader',
            'device_type' => 'card_reader',
            'status' => 'online',
        ]);
    }

    public function test_growth_can_use_pos_without_pos_addon(): void
    {
        $gym = $this->gymForPackage($this->package('growth'));

        $this->assertTrue($gym->hasFeature('epos'));
        $this->assertTrue($gym->hasFeature('kiosk_pos_enabled'));
        $this->assertSame(1, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_extra_kiosk_addon_increases_total_non_pos_kiosk_capacity(): void
    {
        $gym = $this->gymForPackage($this->package('starter'));
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);

        $gym = $gym->fresh();

        $this->assertSame(1, $gym->extraKioskAddonQuantity());
        $this->assertSame(2, $gym->includedNonPosKioskLicenseLimit());
        $this->assertSame(3, $gym->effectiveNonPosKioskLicenseLimit());
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_CHECK_IN));
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_REGISTRATION));

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_REGISTRATION,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);

        $gym = $gym->fresh();

        $this->assertSame(3, $gym->activeNonPosKioskLinksCount());
        $this->assertFalse($gym->canIssueKioskLink(KioskLink::TYPE_REGISTRATION));
    }

    public function test_classes_terminal_counts_against_shared_non_pos_kiosk_capacity(): void
    {
        $gym = $this->gymForPackage($this->package('starter'));

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);

        $gym = $gym->fresh();

        $this->assertSame(2, $gym->activeNonPosKioskLinksCount());
        $this->assertSame(2, $gym->effectiveNonPosKioskLicenseLimit());
        $this->assertFalse($gym->canIssueKioskLink(KioskLink::TYPE_CLASSES));
    }

    public function test_issuing_kiosk_link_is_blocked_when_shared_non_pos_capacity_is_exhausted(): void
    {
        $gym = $this->gymForPackage($this->package('starter'));

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('No terminal licenses are available for this type.');

        KioskLink::issueForGym((int) $gym->id, KioskLink::TYPE_CLASSES);
    }

    public function test_extra_kiosk_quantity_extends_shared_non_pos_capacity_including_classes(): void
    {
        $gym = $this->gymForPackage($this->package('starter'));
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 2);

        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_IN,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CHECK_OUT,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);
        KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CLASSES,
            'license_tier' => KioskLink::TIER_STANDARD,
        ]);

        $gym = $gym->fresh();

        $this->assertSame(2, $gym->extraKioskAddonQuantity());
        $this->assertSame(2, $gym->includedNonPosKioskLicenseLimit());
        $this->assertSame(4, $gym->effectiveNonPosKioskLicenseLimit());
        $this->assertSame(3, $gym->activeNonPosKioskLinksCount());
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_CHECK_IN));
    }

    public function test_backend_package_code_sets_shared_non_pos_kiosk_capacity(): void
    {
        $gym = $this->gymForPackage($this->package('scale', [
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => true,
                'kiosk_register_enabled' => true,
                'kiosk_pos_enabled' => true,
            ],
            'limits' => [
                'kiosk_signin_register_licenses' => 99,
                'kiosk_signout_licenses' => 99,
                'kiosk_register_licenses' => 99,
                'kiosk_pos_licenses' => 2,
            ],
        ]));

        foreach ([
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
            KioskLink::TYPE_CHECK_IN,
            KioskLink::TYPE_CHECK_OUT,
            KioskLink::TYPE_REGISTRATION,
            KioskLink::TYPE_CLASSES,
        ] as $type) {
            KioskLink::factory()->create([
                'gym_id' => $gym->id,
                'type' => $type,
                'license_tier' => KioskLink::TIER_STANDARD,
            ]);
        }

        $gym = $gym->fresh();

        $this->assertSame(8, $gym->includedNonPosKioskLicenseLimit());
        $this->assertSame(8, $gym->effectiveNonPosKioskLicenseLimit());
        $this->assertSame(8, $gym->activeNonPosKioskLinksCount());
        $this->assertFalse($gym->canIssueKioskLink(KioskLink::TYPE_CHECK_IN));
    }

    public function test_extra_kiosk_addon_includes_pos_on_basic_package(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $this->activateAddon($gym, PackageAddonConfigService::EXTRA_KIOSK, 5);

        $gym = $gym->fresh();

        $this->assertSame(6, $gym->effectiveNonPosKioskLicenseLimit());
        $this->assertTrue($gym->hasFeature('epos'));
        $this->assertSame(5, $gym->kioskLicenseLimit(KioskLink::TYPE_POS));
        $this->assertTrue($gym->canIssueKioskLink(KioskLink::TYPE_POS));
    }

    public function test_pin_is_enabled_whenever_kiosk_access_exists(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));

        $this->assertTrue($gym->hasFeature('kiosk_pin'));
    }

    public function test_basic_plan_defaults_to_pin_and_requires_addons_for_advanced_access_methods(): void
    {
        $package = $this->package('basic', [
            'features' => [
                'kiosk_signin_register_enabled' => false,
                'kiosk_signout_enabled' => false,
                'kiosk_register_enabled' => false,
                'kiosk_pin' => false,
                'kiosk_qr_code' => true,
                'access_qr' => true,
                'fingerprint' => true,
                'fingerprint_explicit' => true,
                'access_fingerprint' => true,
                'kiosk_rfid' => true,
                'access_rfid' => true,
                'rfid_access' => true,
            ],
        ]);
        $gym = $this->gymForPackage($package);
        $config = app(PackageAddonConfigService::class);

        $this->assertTrue($gym->hasFeature('kiosk_pin'));
        $this->assertFalse($package->hasFeature('kiosk_qr_code'));
        $this->assertFalse($package->hasFeature('fingerprint'));
        $this->assertFalse($package->hasFeature('kiosk_rfid'));
        $this->assertFalse($gym->hasFeature('kiosk_qr_code'));
        $this->assertFalse($gym->hasFeature('fingerprint'));
        $this->assertFalse($gym->hasFeature('kiosk_rfid'));
        $this->assertTrue($config->packageCanBuyAccessMethod($package, 'qr'));
        $this->assertTrue($config->packageCanBuyAccessMethod($package, 'fingerprint'));
        $this->assertTrue($config->packageCanBuyAccessMethod($package, 'rfid'));

        $this->activateAddon($gym, PackageAddonConfigService::QR_ACCESS);
        $this->activateAddon($gym, PackageAddonConfigService::FINGERPRINT_ACCESS);
        $this->activateAddon($gym, PackageAddonConfigService::RFID_ACCESS);
        $gym = $gym->fresh();

        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertTrue($gym->hasFeature('fingerprint'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_access_method_entitlements_follow_the_public_pricing_matrix(): void
    {
        $config = app(PackageAddonConfigService::class);

        $basic = $this->package('basic', [
            'features' => [
                'kiosk_qr_code' => true,
                'access_qr' => true,
                'fingerprint' => true,
                'access_fingerprint' => true,
                'kiosk_rfid' => true,
                'access_rfid' => true,
            ],
        ]);
        $starter = $this->package('starter');
        $growth = $this->package('growth');
        $scale = $this->package('scale');

        $this->assertFalse($config->packageIncludesAccessMethod($basic, 'qr'));
        $this->assertFalse($config->packageIncludesAccessMethod($basic, 'fingerprint'));
        $this->assertFalse($config->packageIncludesAccessMethod($basic, 'rfid'));
        $this->assertTrue($config->packageCanBuyAccessMethod($basic, 'qr'));
        $this->assertTrue($config->packageCanBuyAccessMethod($basic, 'fingerprint'));
        $this->assertTrue($config->packageCanBuyAccessMethod($basic, 'rfid'));

        $this->assertTrue($config->packageIncludesAccessMethod($starter, 'qr'));
        $this->assertFalse($config->packageCanBuyAccessMethod($starter, 'qr'));
        $this->assertFalse($config->packageIncludesAccessMethod($starter, 'fingerprint'));
        $this->assertFalse($config->packageIncludesAccessMethod($starter, 'rfid'));
        $this->assertTrue($config->packageCanBuyAccessMethod($starter, 'fingerprint'));
        $this->assertTrue($config->packageCanBuyAccessMethod($starter, 'rfid'));

        $this->assertTrue($config->packageIncludesAccessMethod($growth, 'qr'));
        $this->assertTrue($config->packageIncludesAccessMethod($growth, 'fingerprint'));
        $this->assertFalse($config->packageIncludesAccessMethod($growth, 'rfid'));
        $this->assertFalse($config->packageCanBuyAccessMethod($growth, 'qr'));
        $this->assertFalse($config->packageCanBuyAccessMethod($growth, 'fingerprint'));
        $this->assertTrue($config->packageCanBuyAccessMethod($growth, 'rfid'));

        $this->assertTrue($config->packageIncludesAccessMethod($scale, 'qr'));
        $this->assertTrue($config->packageIncludesAccessMethod($scale, 'fingerprint'));
        $this->assertTrue($config->packageIncludesAccessMethod($scale, 'rfid'));
        $this->assertFalse($config->packageCanBuyAccessMethod($scale, 'qr'));
        $this->assertFalse($config->packageCanBuyAccessMethod($scale, 'fingerprint'));
        $this->assertFalse($config->packageCanBuyAccessMethod($scale, 'rfid'));
    }

    public function test_individual_access_method_addons_enable_only_their_method(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));

        $this->activateAddon($gym, 'qr_access');
        $gym = $gym->fresh();

        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertFalse($gym->hasFeature('fingerprint'));
        $this->assertFalse($gym->hasFeature('kiosk_rfid'));

        $this->activateAddon($gym, 'fingerprint_access');
        $gym = $gym->fresh();

        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertTrue($gym->hasFeature('fingerprint'));
        $this->assertFalse($gym->hasFeature('kiosk_rfid'));

        $this->activateAddon($gym, 'rfid_access');
        $gym = $gym->fresh();

        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertTrue($gym->hasFeature('fingerprint'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_package_access_method_aliases_are_runtime_entitlements(): void
    {
        $package = $this->package('legacy-starter', [
            'features' => [
                'access_qr' => true,
                'access_fingerprint' => true,
                'access_rfid' => true,
            ],
        ]);
        $gym = $this->gymForPackage($package);

        $this->assertTrue($package->hasFeature('kiosk_qr_code'));
        $this->assertTrue($package->hasFeature('fingerprint'));
        $this->assertTrue($package->hasFeature('kiosk_rfid'));
        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertTrue($gym->hasFeature('fingerprint'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_rfid_access_alias_is_a_runtime_rfid_entitlement(): void
    {
        $package = $this->package('legacy-starter', [
            'features' => [
                'rfid_access' => true,
            ],
        ]);
        $gym = $this->gymForPackage($package);

        $this->assertTrue($package->hasFeature('kiosk_rfid'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_access_method_aliases_grant_entitlement_when_canonical_keys_are_false(): void
    {
        $package = $this->package('legacy-starter', [
            'features' => [
                'kiosk_qr_code' => false,
                'access_qr' => true,
                'fingerprint' => false,
                'access_fingerprint' => true,
                'kiosk_rfid' => false,
                'access_rfid' => true,
            ],
        ]);
        $gym = $this->gymForPackage($package);

        $this->assertTrue($package->hasFeature('kiosk_qr_code'));
        $this->assertTrue($package->hasFeature('fingerprint'));
        $this->assertTrue($package->hasFeature('kiosk_rfid'));
        $this->assertTrue($gym->hasFeature('kiosk_qr_code'));
        $this->assertTrue($gym->hasFeature('fingerprint'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_rfid_access_alias_grants_entitlement_when_canonical_rfid_key_is_false(): void
    {
        $package = $this->package('legacy-starter', [
            'features' => [
                'kiosk_rfid' => false,
                'rfid_access' => true,
            ],
        ]);
        $gym = $this->gymForPackage($package);

        $this->assertTrue($package->hasFeature('kiosk_rfid'));
        $this->assertTrue($gym->hasFeature('kiosk_rfid'));
    }

    public function test_update_kiosk_persists_rfid_when_entitled(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $this->activateAddon($gym, PackageAddonConfigService::RFID_ACCESS);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.kiosk'))
            ->put(route('settings.kiosk.update'), [
                'check_in_methods' => ['rfid'],
            ])
            ->assertRedirect(route('settings.kiosk'));

        $this->assertSame(['rfid'], $gym->fresh()->kiosk_settings['check_in_methods'] ?? null);
    }

    public function test_update_kiosk_strips_rfid_when_not_entitled(): void
    {
        $gym = $this->gymForPackage($this->package('basic'));
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $this->actingAs($owner)
            ->from(route('settings.kiosk'))
            ->put(route('settings.kiosk.update'), [
                'check_in_methods' => ['rfid'],
            ])
            ->assertRedirect(route('settings.kiosk'));

        $this->assertSame([], $gym->fresh()->kiosk_settings['check_in_methods'] ?? null);
    }

    private function gymForPackage(GymPackage $package): Gym
    {
        return Gym::factory()
            ->subscribed()
            ->create([
                'gym_package_id' => $package->id,
            ]);
    }

    private function package(string $code, array $overrides = []): GymPackage
    {
        $attributes = [
            'code' => $code,
            'name' => ucfirst($code),
            'description' => "{$code} package",
            'display_order' => match ($code) {
                'basic' => 1,
                'starter' => 2,
                'growth' => 3,
                default => 99,
            },
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => match ($code) {
                'basic' => 29.99,
                'starter' => 49.99,
                'growth' => 99.99,
                default => 19.99,
            },
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk_signin_register_enabled' => true,
                'kiosk_signout_enabled' => $code !== 'basic',
                'kiosk_register_enabled' => false,
                'kiosk_pos_enabled' => $code === 'growth',
                'reports_enabled' => true,
            ],
            'limits' => [
                'max_members' => null,
                'max_gyms' => 1,
                'max_classes' => 1,
                'max_trainers' => 1,
                'kiosk_signin_register_licenses' => 1,
                'kiosk_signin_register_plus_licenses' => 0,
                'kiosk_signout_licenses' => $code !== 'basic' ? 1 : 0,
                'kiosk_signout_plus_licenses' => 0,
                'kiosk_register_licenses' => 0,
                'kiosk_register_plus_licenses' => 0,
                'kiosk_pos_licenses' => $code === 'growth' ? 1 : 0,
            ],
        ];

        foreach (['features', 'limits'] as $key) {
            if (isset($overrides[$key]) && is_array($overrides[$key])) {
                $attributes[$key] = array_merge($attributes[$key], $overrides[$key]);
                unset($overrides[$key]);
            }
        }

        // The platform catalogue migration seeds basic, starter and growth on
        // every fresh database, so a fixture with one of those codes takes the
        // seeded row's place instead of colliding with it.
        GymPackage::query()->where('code', $code)->delete();

        return GymPackage::query()->create(array_merge($attributes, $overrides));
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
