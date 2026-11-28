<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A sale on the POS kiosk is recorded against whoever issued its licence.
 *
 * When that account was deleted (support replacing an owner, say), every sale
 * on the tablet came back 403 until someone worked out the licence had to be
 * issued again. The gym's active owner now takes the sale instead.
 */
class KioskPosLicenceIssuerGoneTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_till_keeps_selling_after_the_account_that_issued_its_licence_is_deleted(): void
    {
        [$gym, $owner, $issuer, $link, $product] = $this->posScenario();

        $issuer->delete();

        $this->sell($link, $product)
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'staff_id' => $owner->id,
        ]);
        $this->assertDatabaseMissing('transactions', ['staff_id' => $issuer->id]);
    }

    #[Test]
    public function a_switched_off_issuer_hands_the_sale_to_an_active_owner(): void
    {
        [$gym, $owner, $issuer, $link, $product] = $this->posScenario();

        $issuer->forceFill(['is_active' => false])->save();

        $this->sell($link, $product)->assertOk();

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'staff_id' => $owner->id,
        ]);
    }

    #[Test]
    public function a_live_issuer_still_takes_the_sale(): void
    {
        [$gym, , $issuer, $link, $product] = $this->posScenario();

        $this->sell($link, $product)->assertOk();

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'staff_id' => $issuer->id,
        ]);
    }

    #[Test]
    public function with_nobody_left_to_record_it_against_the_sale_is_refused_and_nothing_is_written(): void
    {
        [$gym, $owner, $issuer, $link, $product] = $this->posScenario();

        $issuer->delete();
        $owner->delete();

        $this->sell($link, $product)->assertStatus(403);

        $this->assertDatabaseMissing('transactions', ['gym_id' => $gym->id]);
    }

    private function sell(KioskLink $link, Product $product): TestResponse
    {
        return $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 1,
                'unit_price' => 10.00,
            ]],
            'payment_method' => 'cash',
            'amount_tendered' => 10.00,
        ], ['X-Kiosk-Secret' => (string) $link->secret()]);
    }

    /**
     * A gym owner, and a manager who issued the POS licence.
     *
     * @return array{0: Gym, 1: User, 2: User, 3: KioskLink, 4: Product}
     */
    private function posScenario(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'POS package',
            'description' => 'POS package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_OWNER,
            'is_active' => true,
        ]);

        $issuer = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => User::ROLE_GYM_MANAGER,
            'is_active' => true,
        ]);

        $product = Product::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Protein Bar',
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => false,
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $issuer->id,
        ]);

        return [$gym, $owner, $issuer, $link, $product];
    }
}
