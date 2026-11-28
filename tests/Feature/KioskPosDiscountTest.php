<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The classic POS could take a fixed or percentage discount off a sale and the
 * API has always validated discount_amount/discount_type. The React POS that
 * replaced it sent neither, so staff lost the ability to discount at the desk.
 */
class KioskPosDiscountTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function pos_sale_accepts_a_fixed_discount(): void
    {
        [$link, $product] = $this->posScenario();

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 2,
                'unit_price' => 10.00,
            ]],
            'discount_amount' => 5.00,
            'discount_type' => 'fixed',
            'payment_method' => 'cash',
            'amount_tendered' => 15.00,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $link->gym_id,
            'discount_amount' => 5.00,
        ]);
    }

    #[Test]
    public function pos_sale_accepts_a_percentage_discount(): void
    {
        [$link, $product] = $this->posScenario();

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 1,
                'unit_price' => 20.00,
            ]],
            'discount_amount' => 10,
            'discount_type' => 'percentage',
            'payment_method' => 'card',
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertOk()
            ->assertJson(['success' => true]);

        // discount_amount is the percent, not the money it comes to. The POS
        // screen has to send it that way or the two disagree on the total.
        $this->assertDatabaseHas('transactions', [
            'gym_id' => $link->gym_id,
            'discount_type' => 'percentage',
            'discount_amount' => 1.00,
            'total_amount' => 9.00,
        ]);
    }

    #[Test]
    public function pos_sale_rejects_an_unknown_discount_type(): void
    {
        [$link, $product] = $this->posScenario();

        $this->postJson('/api/kiosk/'.$link->token().'/pos/transactions', [
            'items' => [[
                'product_id' => $product->id,
                'item_type' => 'product',
                'name' => $product->name,
                'quantity' => 1,
                'unit_price' => 20.00,
            ]],
            'discount_amount' => 5,
            'discount_type' => 'buy_one_get_one',
            'payment_method' => 'cash',
            'amount_tendered' => 20.00,
        ], ['X-Kiosk-Secret' => (string) $link->secret()])
            ->assertStatus(422);
    }

    /**
     * @return array{0: KioskLink, 1: Product}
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

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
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
            'created_by' => $staff->id,
        ]);

        return [$link, $product];
    }
}
