<?php

namespace Tests\Feature\Admin;

use App\Models\SmsDestinationRate;
use App\Models\SmsTopupProduct;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class AdminSmsPackagesReactTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.node_role', 'admin');
        Cache::flush();
    }

    private function softwareAdmin(): User
    {
        return User::factory()->softwareAdmin()->create([
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function makeProduct(array $attributes = []): SmsTopupProduct
    {
        return SmsTopupProduct::query()->create(array_merge([
            'name' => 'Starter '.str()->random(5),
            'credit_amount_pence' => 2500,
            'price_pence' => 2000,
            'stripe_price_id' => 'price_'.str()->random(8),
            'is_active' => true,
            'display_order' => 0,
        ], $attributes));
    }

    #[Test]
    public function index_ships_the_payload_the_island_needs(): void
    {
        $this->makeProduct(['name' => 'Starter Credit']);

        $response = $this->actingAs($this->softwareAdmin())
            ->get(route('admin.sms-packages.index'));

        $response->assertOk();
        $payload = $response->viewData('smsPackagesPayload');

        $this->assertSame('SMS Packages', $payload['meta']['title']);
        $this->assertSame(1, $payload['metrics']['packages']['total']);
        $this->assertSame(1, $payload['metrics']['packages']['active']);
        $this->assertSame('Starter Credit', $payload['list']['rows'][0]['name']);
        $this->assertStringContainsString('__ID__', $payload['routes']['update']);

        // Every bottom-card link must point at a page that exists.
        foreach (['charges', 'rates', 'provisioning', 'alphaCountries', 'alphaRegistrations', 'smsSettings'] as $key) {
            $this->assertNotEmpty($payload['routes'][$key], "Missing route: {$key}");
        }
    }

    #[Test]
    public function estimated_uk_sends_use_the_imported_gb_rate(): void
    {
        SmsDestinationRate::query()->create([
            'iso_code' => 'GB',
            'country_name' => 'United Kingdom',
            'rate_pence_per_segment' => 5,
            'source_price_gbp' => 0.05,
            'is_active' => true,
        ]);
        $this->makeProduct(['credit_amount_pence' => 5000]);

        $response = $this->actingAs($this->softwareAdmin())
            ->getJson(route('admin.sms-packages.data'));

        $response->assertOk();
        $this->assertSame(5, $response->json('list.ukRatePence'));
        $this->assertSame(1000, $response->json('list.rows.0.estimatedUkSends'));
    }

    #[Test]
    public function estimated_sends_are_null_when_no_gb_rate_is_imported(): void
    {
        $this->makeProduct();

        $response = $this->actingAs($this->softwareAdmin())
            ->getJson(route('admin.sms-packages.data'));

        $response->assertOk();
        $this->assertNull($response->json('list.rows.0.estimatedUkSends'));
        $this->assertNull($response->json('list.ukRatePence'));
    }

    #[Test]
    public function the_list_filters_by_status_and_search(): void
    {
        $this->makeProduct(['name' => 'Bronze Bundle', 'is_active' => true]);
        $this->makeProduct(['name' => 'Silver Bundle', 'is_active' => false]);

        $admin = $this->softwareAdmin();

        $active = $this->actingAs($admin)->getJson(route('admin.sms-packages.data', ['status' => 'active']));
        $active->assertOk();
        $this->assertCount(1, $active->json('list.rows'));
        $this->assertSame('Bronze Bundle', $active->json('list.rows.0.name'));

        $search = $this->actingAs($admin)->getJson(route('admin.sms-packages.data', ['search' => 'Silver']));
        $search->assertOk();
        $this->assertCount(1, $search->json('list.rows'));
        $this->assertSame('Silver Bundle', $search->json('list.rows.0.name'));

        $this->assertSame(2, $search->json('list.statusCounts.all'));
    }

    #[Test]
    public function a_package_can_be_created_updated_and_deleted(): void
    {
        $admin = $this->softwareAdmin();

        $created = $this->actingAs($admin)->postJson(route('admin.sms-packages.products.store'), [
            'name' => 'Growth Credit',
            'credit_amount_pence' => 6000,
            'price_pence' => 5000,
            'stripe_price_id' => 'price_growth',
            'display_order' => 2,
            'is_active' => true,
        ]);

        $created->assertCreated();
        $id = $created->json('product.id');
        $this->assertDatabaseHas('sms_topup_products', ['name' => 'Growth Credit', 'credit_amount_pence' => 6000]);

        $this->actingAs($admin)->putJson(route('admin.sms-packages.products.update', ['product' => $id]), [
            'name' => 'Growth Credit',
            'credit_amount_pence' => 7000,
            'price_pence' => 5000,
            'stripe_price_id' => 'price_growth',
            'display_order' => 2,
            'is_active' => true,
        ])->assertOk();

        $this->assertDatabaseHas('sms_topup_products', ['id' => $id, 'credit_amount_pence' => 7000]);

        // An active package cannot be deleted.
        $this->actingAs($admin)
            ->deleteJson(route('admin.sms-packages.products.destroy', ['product' => $id]), ['confirm_name' => 'Growth Credit'])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->postJson(route('admin.sms-packages.products.status', ['product' => $id]), ['action' => 'deactivate'])
            ->assertOk();

        // The typed name must match.
        $this->actingAs($admin)
            ->deleteJson(route('admin.sms-packages.products.destroy', ['product' => $id]), ['confirm_name' => 'Wrong Name'])
            ->assertStatus(422);

        $this->actingAs($admin)
            ->deleteJson(route('admin.sms-packages.products.destroy', ['product' => $id]), ['confirm_name' => 'Growth Credit'])
            ->assertOk();

        $this->assertDatabaseMissing('sms_topup_products', ['id' => $id]);
    }

    #[Test]
    public function a_package_without_a_stripe_price_cannot_be_activated(): void
    {
        $admin = $this->softwareAdmin();
        $product = $this->makeProduct(['stripe_price_id' => null, 'is_active' => false]);

        $this->actingAs($admin)
            ->postJson(route('admin.sms-packages.products.status', ['product' => $product->id]), ['action' => 'activate'])
            ->assertStatus(422)
            ->assertJsonValidationErrors('stripe_price_id');

        $this->assertFalse($product->fresh()->is_active);

        $this->actingAs($admin)->postJson(route('admin.sms-packages.products.store'), [
            'name' => 'No Stripe',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => '',
            'is_active' => true,
        ])->assertStatus(422)->assertJsonValidationErrors('stripe_price_id');
    }

    #[Test]
    public function package_names_must_be_unique(): void
    {
        $admin = $this->softwareAdmin();
        $this->makeProduct(['name' => 'Duplicate Me']);

        $this->actingAs($admin)->postJson(route('admin.sms-packages.products.store'), [
            'name' => 'Duplicate Me',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_dupe',
            'is_active' => false,
        ])->assertStatus(422)->assertJsonValidationErrors('name');
    }

    #[Test]
    public function mutations_bust_the_cached_metrics(): void
    {
        $admin = $this->softwareAdmin();

        $this->actingAs($admin)->getJson(route('admin.sms-packages.state'))
            ->assertOk()
            ->assertJsonPath('metrics.packages.total', 0);

        $this->actingAs($admin)->postJson(route('admin.sms-packages.products.store'), [
            'name' => 'Fresh Package',
            'credit_amount_pence' => 1000,
            'price_pence' => 1000,
            'stripe_price_id' => 'price_fresh',
            'is_active' => true,
        ])->assertCreated();

        $this->actingAs($admin)->getJson(route('admin.sms-packages.state'))
            ->assertOk()
            ->assertJsonPath('metrics.packages.total', 1)
            ->assertJsonPath('metrics.packages.active', 1);
    }

    #[Test]
    public function the_export_returns_a_csv_of_every_package(): void
    {
        $this->makeProduct(['name' => 'Exported Pack', 'credit_amount_pence' => 2500]);

        $response = $this->actingAs($this->softwareAdmin())
            ->get(route('admin.sms-packages.export'));

        $response->assertOk();
        $this->assertStringStartsWith('text/csv', $response->headers->get('content-type'));
        $body = $response->streamedContent();
        $this->assertStringContainsString('Exported Pack', $body);
        $this->assertStringContainsString('25.00', $body);
    }

    #[Test]
    public function non_admins_are_blocked_from_every_endpoint(): void
    {
        $user = User::factory()->create(['approved_at' => now(), 'is_active' => true]);
        $product = $this->makeProduct();

        $this->actingAs($user)->get(route('admin.sms-packages.index'))->assertForbidden();
        $this->actingAs($user)->getJson(route('admin.sms-packages.data'))->assertForbidden();
        $this->actingAs($user)->getJson(route('admin.sms-packages.state'))->assertForbidden();
        $this->actingAs($user)
            ->postJson(route('admin.sms-packages.products.status', ['product' => $product->id]), ['action' => 'deactivate'])
            ->assertForbidden();
    }
}
