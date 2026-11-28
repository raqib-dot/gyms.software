<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Models\User;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassesPackageAddonTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
    }

    public function test_catalogue_ships_the_classes_addon(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);
        $classes = $service->definition(PackageAddonConfigService::CLASSES);

        $this->assertSame('Classes', $classes['label']);
        $this->assertSame('USD', $classes['currency']);
        $this->assertSame(6800, $classes['unit_amount_pence']);
        $this->assertSame(68000, $classes['annual_unit_amount_pence']);
        $this->assertSame(5000, $classes['prices']['GBP']['unit_amount_minor']);
        $this->assertSame('classes', $classes['grants_feature']);
        $this->assertFalse($classes['is_system']);
    }

    public function test_classes_addon_grants_the_classes_feature_to_a_package_without_it(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => false]));

        $this->assertFalse($gym->hasFeature('classes'));

        $this->activateAddon($gym, PackageAddonConfigService::CLASSES);

        $this->assertTrue($gym->fresh()->hasFeature('classes'));
        // The kiosk and middleware ask by the canonical key; the add-on must
        // answer to both spellings or a paid-for feature stays half locked.
        $this->assertTrue($gym->fresh()->hasFeature('classes_enabled'));
    }

    public function test_package_that_already_includes_classes_cannot_buy_the_addon(): void
    {
        $service = $this->app->make(PackageAddonConfigService::class);

        $withClasses = $this->paidPackage(['classes_enabled' => true]);
        $withoutClasses = $this->paidPackage(['classes_enabled' => false]);

        $this->assertFalse($service->packageCanBuy($withClasses, PackageAddonConfigService::CLASSES));
        $this->assertTrue($service->packageIncludes($withClasses, PackageAddonConfigService::CLASSES));

        $this->assertTrue($service->packageCanBuy($withoutClasses, PackageAddonConfigService::CLASSES));
        $this->assertFalse($service->packageIncludes($withoutClasses, PackageAddonConfigService::CLASSES));
    }

    public function test_addon_caps_trainers_at_ten_and_classes_at_thirty_five(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => false], [
            'limits' => ['max_trainers' => null, 'max_classes' => null],
        ]));
        $this->activateAddon($gym, PackageAddonConfigService::CLASSES);

        $gym = $gym->fresh();

        $this->assertSame(10, $gym->packageLimit('max_trainers'));
        $this->assertSame(35, $gym->packageLimit('max_classes'));
    }

    public function test_package_that_includes_classes_keeps_its_own_limits(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => true], [
            'limits' => ['max_trainers' => 50, 'max_classes' => 100],
        ]));

        $this->assertSame(50, $gym->packageLimit('max_trainers'));
        $this->assertSame(100, $gym->packageLimit('max_classes'));
    }

    public function test_class_creation_is_blocked_at_the_addon_cap(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CLASSES);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        GymClass::factory()
            ->count(PackageAddonConfigService::CLASSES_ADDON_MAX_CLASSES)
            ->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('classes.store'), [
                'name' => 'One class over the cap',
            ])
            ->assertStatus(422)
            ->assertJsonPath(
                'message',
                'This gym has reached its limit of 35 classes. Please upgrade your plan.'
            );

        $this->assertSame(35, GymClass::query()->where('gym_id', $gym->id)->count());
    }

    public function test_class_creation_is_allowed_below_the_addon_cap(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => false]));
        $this->activateAddon($gym, PackageAddonConfigService::CLASSES);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('classes.store'), [
                'name' => 'Morning Yoga',
                'duration_minutes' => 60,
                'max_capacity' => 20,
                'color' => '#3b82f6',
            ])
            ->assertSuccessful();

        $this->assertSame(1, GymClass::query()->where('gym_id', $gym->id)->count());
    }

    public function test_class_routes_are_blocked_without_package_classes_or_the_addon(): void
    {
        $gym = $this->gymForPackage($this->paidPackage(['classes_enabled' => false]));
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->get(route('classes.index'))
            ->assertRedirect(route('settings.billing'));
    }

    /**
     * @param  array<string, mixed>  $features
     * @param  array<string, mixed>  $overrides
     */
    private function paidPackage(array $features = [], array $overrides = []): GymPackage
    {
        return GymPackage::query()->create(array_merge([
            'code' => 'classes-addon-'.uniqid(),
            'name' => 'Classes Add-on Test',
            'description' => 'Classes add-on test package',
            'is_active' => true,
            'is_public' => true,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => $features,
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
            'unit_amount_pence' => 4900,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}",
        ]);
    }
}
