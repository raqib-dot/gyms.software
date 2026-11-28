<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPackageAddon;
use App\Services\Offline\OfflineEntitlements;
use App\Services\Offline\OfflineHubClient;
use App\Services\Offline\OfflineMirrorService;
use App\Services\PackageAddonConfigService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The PC in the gym has no package, network or add-on rows, and cannot ask
 * the admin node. Every kiosk screen is gated on a feature, so without the
 * server's word on what the gym pays for, a hub turned the kiosks off exactly
 * when it was the only thing serving them.
 */
class OfflineHubEntitlementsTest extends TestCase
{
    use RefreshDatabase;

    /** What the fake server answers for the gyms table. */
    private ?array $gymsPage = null;

    #[Test]
    public function a_hub_unlocks_kiosk_features_from_what_the_server_sent(): void
    {
        // Classes come from the add-on, not the package, so this only passes
        // if the hub also knows what each add-on unlocks.
        $gym = $this->gymOnPackage(['classes_enabled' => false, 'kiosk' => true]);
        $this->activateAddon($gym, PackageAddonConfigService::CLASSES);
        $this->activateAddon($gym, PackageAddonConfigService::FINGERPRINT_ACCESS);

        $this->assertTrue($gym->fresh()->hasFeature('classes'));

        $served = app(OfflineMirrorService::class)->page((int) $gym->id, 'gyms', $this->start(), 50);
        $this->assertArrayHasKey('entitlements', $served);

        // The PC: the gym row lands with no package id, and there are no
        // package, add-on or catalogue rows for it to read.
        $this->becomeHubFor($gym);

        $this->pullServing($served);

        $hubGym = Gym::query()->findOrFail($gym->id);
        $this->assertTrue($hubGym->hasCurrentPlan());
        $this->assertTrue($hubGym->hasFeature('classes'), 'The classes add-on did not unlock classes on the PC.');
        $this->assertTrue($hubGym->hasFeature('fingerprint'), 'The fingerprint add-on did not reach the PC.');
        $this->assertSame(1, $hubGym->packageAddonQuantity(PackageAddonConfigService::FINGERPRINT_ACCESS));

        // A server that could not work the answer out leaves it off, and the
        // PC keeps the last one.
        unset($served['entitlements']);
        $this->pullServing($served);
        $this->assertTrue(Gym::query()->findOrFail($gym->id)->hasFeature('classes'));

        // A server that says the gym has no package is believed.
        $served['entitlements'] = ['gym_id' => (int) $gym->id, 'package' => null, 'addons' => []];
        $this->pullServing($served);

        $hubGym = Gym::query()->findOrFail($gym->id);
        $this->assertFalse($hubGym->hasCurrentPlan());
        $this->assertFalse($hubGym->hasFeature('classes'));
        $this->assertFalse($hubGym->hasFeature('fingerprint'));
    }

    #[Test]
    public function a_hub_that_has_heard_nothing_keeps_kiosk_features_off(): void
    {
        // The package row is even in this database. The PC must not use a
        // local row the server never vouched for.
        $gym = $this->gymOnPackage(['classes_enabled' => true, 'kiosk' => true]);

        $this->actAsHub($gym);

        $hubGym = Gym::query()->findOrFail($gym->id);
        $this->assertNull($hubGym->effectiveGymPackage());
        $this->assertFalse($hubGym->hasCurrentPlan());
        $this->assertFalse($hubGym->hasFeature('classes'));
    }

    #[Test]
    public function an_answer_for_another_gym_is_not_used(): void
    {
        $gym = $this->gymOnPackage(['classes_enabled' => true, 'kiosk' => true]);
        $snapshot = app(OfflineEntitlements::class)->snapshot((int) $gym->id);
        $snapshot['gym_id'] = (int) $gym->id + 1000;

        $this->actAsHub($gym);
        app(OfflineEntitlements::class)->store((int) $gym->id, $snapshot);

        $this->assertFalse(Gym::query()->findOrFail($gym->id)->hasFeature('classes'));
    }

    #[Test]
    public function a_trial_that_ends_while_the_line_is_down_still_ends(): void
    {
        $gym = $this->gymOnPackage(['classes_enabled' => true, 'kiosk' => true]);
        $snapshot = app(OfflineEntitlements::class)->snapshot((int) $gym->id);

        $this->actAsHub($gym);
        app(OfflineEntitlements::class)->store((int) $gym->id, $snapshot);
        $this->assertTrue(Gym::query()->findOrFail($gym->id)->hasFeature('classes'));

        DB::table('gyms')->where('id', $gym->id)->update([
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->subMinute(),
        ]);

        $this->assertFalse(Gym::query()->findOrFail($gym->id)->hasFeature('classes'));
    }

    // ─────────────────────────────────────────────────────────────────────

    private function gymOnPackage(array $features): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'offline-entitlements',
            'name' => 'Offline entitlements',
            'description' => 'Offline entitlements test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 49.99,
            'billing_period' => 'monthly',
            'features' => $features,
            'limits' => ['non_pos_kiosk_licenses' => 2],
        ]);

        return Gym::factory()->subscribed()->create(['gym_package_id' => $package->id]);
    }

    private function activateAddon(Gym $gym, string $key): void
    {
        GymPackageAddon::query()->create([
            'gym_id' => $gym->id,
            'key' => $key,
            'status' => 'active',
            'quantity' => 1,
            'unit_amount_pence' => 1000,
            'currency' => 'GBP',
            'stripe_price_id' => "price_{$key}",
            'stripe_subscription_item_id' => "si_{$key}",
        ]);
    }

    /** Leave this database looking like a PC: no package, add-on or catalogue rows. */
    private function becomeHubFor(Gym $gym): void
    {
        DB::table('gyms')->where('id', $gym->id)->update(['gym_package_id' => null]);
        DB::table('gym_package_addons')->where('gym_id', $gym->id)->delete();
        DB::table('gym_packages')->delete();
        DB::table('package_addons')->delete();

        $this->actAsHub($gym);
    }

    private function actAsHub(Gym $gym): void
    {
        config([
            'offline.role' => 'hub',
            'offline.hub.gym_id' => (int) $gym->id,
            'offline.hub.uuid' => 'hub-uuid',
            'offline.hub.token' => 'hub-token',
            'offline.hub.cloud_url' => 'https://example.test',
        ]);
    }

    /** Pull once, with the server answering the gyms table with this page and nothing else. */
    private function pullServing(array $gymsPage): void
    {
        // Faked once: a second Http::fake() adds a stub behind the first,
        // which would go on answering.
        $fake = $this->gymsPage === null;
        $this->gymsPage = $gymsPage;

        if ($fake) {
            Http::fake(fn (HttpRequest $request) => $this->answer($request));
        }

        app(OfflineHubClient::class)->pull();
    }

    private function answer(HttpRequest $request)
    {
        parse_str((string) parse_url($request->url(), PHP_URL_QUERY), $query);
        $table = (string) ($query['table'] ?? '');

        if ($table === 'gyms') {
            return Http::response($this->gymsPage);
        }

        return Http::response([
            'table' => $table,
            'rows' => [],
            'cursor' => ['since_at' => null, 'since_id' => 0],
            'has_more' => false,
        ]);
    }

    private function start(): array
    {
        return ['since_at' => null, 'since_id' => 0];
    }
}
