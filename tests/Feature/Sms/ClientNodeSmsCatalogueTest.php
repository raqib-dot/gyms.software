<?php

namespace Tests\Feature\Sms;

use App\Http\Middleware\ValidateInternalApiRequest;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\SmsDestinationRate;
use App\Models\SmsNumberChargeConfig;
use App\Models\SmsTopupProduct;
use App\Models\User;
use App\Services\ServerConnector;
use App\Services\SmsAddonService;
use App\Services\SmsCatalogueService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Mockery;
use Tests\TestCase;

/**
 * SMS rates, top-up products and number prices are edited on the admin node
 * only. A gym on a client node reads its own node's tables, so that node has
 * to copy them from the admin node or the gym cannot buy credit or send.
 */
class ClientNodeSmsCatalogueTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_admin_node_serves_its_sms_catalogue(): void
    {
        config()->set('cluster.node_role', 'admin');

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => '0.046300',
            'is_active' => true,
        ]);
        $product = SmsTopupProduct::query()->create([
            'name' => 'GBP 10 SMS Credits',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_sms_topup_1000',
            'is_active' => true,
            'display_order' => 1,
        ]);
        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'GB',
            'number_type' => 'mobile',
            'monthly_charge_pence' => 300,
            'stripe_price_id' => 'price_sms_number_gb_mobile',
            'is_visible' => true,
        ]);

        $catalogue = $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/sms-catalogue')
            ->assertOk()
            ->assertJsonPath('success', true)
            ->json('sms_catalogue');

        $this->assertSame('GB', $catalogue['destination_rates'][0]['iso_code']);
        $this->assertSame(5, $catalogue['destination_rates'][0]['rate_pence_per_segment']);
        $this->assertSame($product->id, $catalogue['topup_products'][0]['id']);
        $this->assertSame('price_sms_topup_1000', $catalogue['topup_products'][0]['stripe_price_id']);
        $this->assertSame('mobile', $catalogue['number_charge_configs'][0]['number_type']);
        $this->assertSame(300, $catalogue['number_charge_configs'][0]['monthly_charge_pence']);
    }

    public function test_a_client_node_does_not_serve_the_sms_catalogue(): void
    {
        config()->set('cluster.node_role', 'client');

        $this->withoutMiddleware(ValidateInternalApiRequest::class)
            ->getJson('/api/internal/config/sms-catalogue')
            ->assertStatus(403);
    }

    public function test_a_client_node_copies_the_catalogue_before_it_looks_up_a_rate(): void
    {
        config()->set('cluster.node_role', 'client');
        $this->fakeAdmin($this->adminCatalogue());

        $sms = app(SmsAddonService::class);

        // Nothing has been copied to this node yet.
        $rate = $sms->getDestinationRate('+447700900123');

        $this->assertInstanceOf(SmsDestinationRate::class, $rate);
        $this->assertSame(5, (int) $rate->rate_pence_per_segment);

        // The product keeps the admin node's id, so the id in a top-up
        // session means the same product on every node.
        $product = SmsTopupProduct::query()->findOrFail(7);
        $this->assertSame('GBP 10 SMS Credits', $product->name);
        $this->assertSame(1000, (int) $product->credit_amount_pence);
        $this->assertSame('price_sms_topup_1000', $product->stripe_price_id);
        $this->assertTrue($product->is_active);

        $number = SmsNumberChargeConfig::query()
            ->where('country_iso', 'GB')
            ->where('number_type', 'mobile')
            ->firstOrFail();
        $this->assertSame(300, (int) $number->monthly_charge_pence);
        $this->assertSame('price_sms_number_gb_mobile', $number->stripe_price_id);
        $this->assertTrue($number->is_visible);

        // A bulk send looks up a rate per text. The admin node is asked once.
        $sms->getDestinationRate('+447700900124');
        Http::assertSentCount(1);
    }

    public function test_a_client_node_follows_changes_made_on_the_admin_node(): void
    {
        config()->set('cluster.node_role', 'client');

        // An older copy on this node.
        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 4,
            'source_price_gbp' => '0.040000',
            'is_active' => true,
        ]);
        SmsDestinationRate::query()->create([
            'iso_code' => 'FR',
            'country_name' => 'France',
            'rate_pence_per_segment' => 7,
            'source_price_gbp' => '0.070000',
            'is_active' => true,
        ]);
        SmsTopupProduct::query()->forceCreate([
            'id' => 7,
            'name' => 'Old name',
            'credit_amount_pence' => 500,
            'price_pence' => 500,
            'stripe_price_id' => 'price_old',
            'is_active' => true,
            'display_order' => 1,
        ]);
        SmsTopupProduct::query()->forceCreate([
            'id' => 9,
            'name' => 'Deleted on the admin node',
            'credit_amount_pence' => 2000,
            'price_pence' => 2000,
            'stripe_price_id' => 'price_deleted',
            'is_active' => true,
            'display_order' => 2,
        ]);
        SmsNumberChargeConfig::query()->create([
            'country_iso' => 'US',
            'number_type' => 'local',
            'monthly_charge_pence' => 150,
            'stripe_price_id' => 'price_us_local',
            'is_visible' => true,
        ]);

        $this->fakeAdmin($this->adminCatalogue());
        app(SmsCatalogueService::class)->refreshFromAdminNode();

        $this->assertSame(5, (int) SmsDestinationRate::query()->where('iso_code', 'GB')->value('rate_pence_per_segment'));
        // France is no longer in the admin's list: no texts are sold to it.
        $this->assertFalse((bool) SmsDestinationRate::query()->where('iso_code', 'FR')->value('is_active'));
        $this->assertSame(1, SmsDestinationRate::query()->where('iso_code', 'GB')->count());

        $this->assertSame('GBP 10 SMS Credits', SmsTopupProduct::query()->findOrFail(7)->name);
        // Kept, switched off: a session already paid for can still find it.
        $this->assertFalse(SmsTopupProduct::query()->findOrFail(9)->is_active);

        $this->assertFalse(
            SmsNumberChargeConfig::query()->where('country_iso', 'US')->where('number_type', 'local')->firstOrFail()->is_visible
        );
    }

    public function test_an_admin_node_that_does_not_answer_leaves_the_copy_alone(): void
    {
        config()->set('cluster.node_role', 'client');

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 4,
            'source_price_gbp' => '0.040000',
            'is_active' => true,
        ]);

        Http::fake([
            'https://admin.test/api/internal/config/sms-catalogue' => Http::response(['success' => false], 500),
        ]);
        $this->mockAdminConnector();

        $rate = app(SmsAddonService::class)->getDestinationRate('+447700900123');

        $this->assertSame(4, (int) $rate?->rate_pence_per_segment);
        // Asked again within the minute, not on every text and not in five.
        $this->assertTrue(Cache::has(SmsCatalogueService::REFRESHED_MARKER_KEY));
        app(SmsAddonService::class)->getDestinationRate('+447700900123');
        Http::assertSentCount(1);
    }

    public function test_an_empty_list_from_the_admin_node_switches_nothing_off(): void
    {
        config()->set('cluster.node_role', 'client');

        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 4,
            'source_price_gbp' => '0.040000',
            'is_active' => true,
        ]);

        $this->fakeAdmin([
            'destination_rates' => [],
            'topup_products' => [],
            'number_charge_configs' => [],
        ]);
        app(SmsCatalogueService::class)->refreshFromAdminNode();

        $this->assertTrue((bool) SmsDestinationRate::query()->where('iso_code', 'GB')->value('is_active'));
    }

    public function test_the_admin_node_reads_its_own_tables_and_asks_nobody(): void
    {
        config()->set('cluster.node_role', 'admin');
        Http::preventStrayRequests();
        Http::fake();

        $this->assertNull(app(SmsAddonService::class)->getDestinationRate('+447700900123'));

        Http::assertNothingSent();
    }

    public function test_a_gym_on_a_client_node_is_shown_the_top_up_products(): void
    {
        config()->set('cluster.node_role', 'client');

        $package = GymPackage::query()->create([
            'code' => 'sms-client-node',
            'name' => 'SMS Client Node',
            'description' => 'SMS client node package',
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
            'billing_currency' => 'GBP',
        ]);
        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        Http::fake([
            'https://admin.test/api/internal/config/sms-catalogue' => Http::response([
                'success' => true,
                'sms_catalogue' => $this->adminCatalogue(),
            ]),
            '*' => Http::response(['success' => false], 500),
        ]);
        $this->mockAdminConnector();

        $this->actingAs($owner)
            ->get(route('addons.sms.topup.show'))
            ->assertOk()
            ->assertViewHas('topupProducts', fn ($products): bool => $products->pluck('id')->all() === [7]);
    }

    /**
     * @return array<string, array<int, array<string, mixed>>>
     */
    private function adminCatalogue(): array
    {
        return [
            'destination_rates' => [[
                'iso_code' => 'GB',
                'country_name' => 'United Kingdom',
                'rate_pence_per_segment' => 5,
                'source_price_gbp' => '0.046300',
                'is_active' => true,
                'imported_at' => '2026-09-01T10:00:00.000000Z',
            ]],
            'topup_products' => [[
                'id' => 7,
                'name' => 'GBP 10 SMS Credits',
                'credit_amount_pence' => 1000,
                'price_pence' => 1000,
                'stripe_price_id' => 'price_sms_topup_1000',
                'is_active' => true,
                'display_order' => 1,
            ]],
            'number_charge_configs' => [[
                'country_iso' => 'GB',
                'number_type' => 'mobile',
                'monthly_charge_pence' => 300,
                'stripe_price_id' => 'price_sms_number_gb_mobile',
                'is_visible' => true,
            ]],
        ];
    }

    /**
     * @param  array<string, array<int, array<string, mixed>>>  $catalogue
     */
    private function fakeAdmin(array $catalogue): void
    {
        Http::preventStrayRequests();
        Http::fake([
            'https://admin.test/api/internal/config/sms-catalogue' => Http::response([
                'success' => true,
                'sms_catalogue' => $catalogue,
            ]),
        ]);

        $this->mockAdminConnector();
    }

    private function mockAdminConnector(): void
    {
        $connector = Mockery::mock(ServerConnector::class);
        $connector->shouldReceive('toAdmin')->andReturnUsing(fn () => Http::baseUrl('https://admin.test'));
        $this->app->instance(ServerConnector::class, $connector);
    }
}
