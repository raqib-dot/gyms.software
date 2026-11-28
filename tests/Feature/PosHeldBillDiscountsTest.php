<?php

namespace Tests\Feature;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\PosRegister;
use App\Models\PosRegisterUser;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A held bill tells the till what the cashier had taken off it.
 *
 * Recalling a bill does not put its discounts back, and the till used to say
 * nothing about them, so a customer promised money off paid the full price.
 * The sale detail now carries the discounts as they were typed, not the
 * money-off figures on the lines, which also count a member's own price.
 */
class PosHeldBillDiscountsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private PosRegister $till;

    private User $cashier;

    private Product $bar;

    private Product $shaker;

    protected function setUp(): void
    {
        parent::setUp();

        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Till package',
            'description' => 'Till package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['epos' => true],
            'limits' => [],
        ]);

        $this->gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->cashier = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => User::ROLE_GYM_FRONT_DESK,
        ]);

        PosRegisterUser::query()->create([
            'gym_id' => $this->gym->id,
            'pos_register_id' => $this->till->id,
            'user_id' => $this->cashier->id,
            'can_discount' => true,
            'can_refund' => false,
        ]);

        $this->bar = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Protein bar',
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => false,
        ]);

        $this->shaker = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Shaker bottle',
            'price' => 10.00,
            'is_active' => true,
            'track_inventory' => false,
        ]);
    }

    #[Test]
    public function a_held_bill_says_what_the_cashier_took_off(): void
    {
        $saleId = $this->hold([
            ['product_id' => $this->bar->id, 'product_name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 10.00, 'discount_amount' => 2.00],
            ['product_id' => $this->shaker->id, 'product_name' => 'Shaker bottle', 'quantity' => 1, 'unit_price' => 10.00, 'discount_percent' => 50],
        ], ['type' => 'percent', 'value' => 10]);

        $this->show($saleId)
            ->assertOk()
            ->assertJsonPath('sale.status', 'held')
            ->assertJsonPath('sale.held_discounts', [
                ['scope' => 'cart', 'type' => 'percent', 'value' => 10, 'name' => ''],
                ['scope' => 'line', 'type' => 'amount', 'value' => 2, 'name' => 'Protein bar'],
                ['scope' => 'line', 'type' => 'percent', 'value' => 50, 'name' => 'Shaker bottle'],
            ]);
    }

    #[Test]
    public function a_whole_bill_percentage_over_a_hundred_is_told_as_it_was_priced(): void
    {
        // The till prices anything over 100% off as 100% off, so the note
        // says 100%, not the figure that was typed.
        $saleId = $this->hold([
            ['product_id' => $this->bar->id, 'product_name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 10.00],
        ], ['type' => 'percent', 'value' => 150]);

        $this->show($saleId)
            ->assertOk()
            ->assertJsonPath('sale.held_discounts', [
                ['scope' => 'cart', 'type' => 'percent', 'value' => 100, 'name' => ''],
            ]);
    }

    #[Test]
    public function a_stored_discount_that_does_not_add_up_is_not_passed_on(): void
    {
        $saleId = $this->hold([
            ['product_id' => $this->bar->id, 'product_name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 10.00],
        ]);

        AuditLog::query()->withoutGlobalScopes()
            ->where('event', 'pos.order.held')
            ->update(['new_values' => json_encode(['discounts' => [
                ['scope' => 'cart', 'type' => 'percent', 'value' => 250, 'name' => ''],
                ['scope' => 'line', 'type' => 'amount', 'value' => -3, 'name' => 'Protein bar'],
                ['scope' => 'line', 'type' => 'amount', 'value' => 'nonsense', 'name' => ['not', 'a', 'name']],
            ]])]);

        $this->show($saleId)
            ->assertOk()
            ->assertJsonPath('sale.held_discounts', [
                ['scope' => 'cart', 'type' => 'percent', 'value' => 100, 'name' => ''],
            ]);
    }

    #[Test]
    public function a_bill_held_with_no_discounts_says_so(): void
    {
        $saleId = $this->hold([
            ['product_id' => $this->bar->id, 'product_name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 10.00],
        ]);

        $this->show($saleId)->assertOk()->assertJsonPath('sale.held_discounts', []);
    }

    #[Test]
    public function a_bill_held_before_this_still_says_what_came_off_the_whole_bill(): void
    {
        $saleId = $this->hold([
            ['product_id' => $this->bar->id, 'product_name' => 'Protein bar', 'quantity' => 1, 'unit_price' => 10.00, 'discount_amount' => 2.00],
        ], ['type' => 'amount', 'value' => 1.50]);

        // As a bill parked before the discounts were written down with it.
        AuditLog::query()->withoutGlobalScopes()->where('event', 'pos.order.held')->delete();

        $this->show($saleId)
            ->assertOk()
            ->assertJsonPath('sale.held_discounts', [
                ['scope' => 'cart', 'type' => 'amount', 'value' => 1.5, 'name' => ''],
            ]);
    }

    /**
     * @param  array<int, array<string, mixed>>  $items
     * @param  array<string, mixed>|null  $discount
     */
    private function hold(array $items, ?array $discount = null): int
    {
        $payload = ['cart_id' => 'cart-'.Str::random(10), 'items' => $items];
        if ($discount !== null) {
            $payload['discount'] = $discount;
        }

        $saleId = (int) $this->actingAs($this->cashier)
            ->postJson('/pos/register/'.$this->till->id.'/orders/hold', $payload)
            ->assertOk()
            ->json('sale.id');

        $this->assertGreaterThan(0, $saleId);

        return $saleId;
    }

    private function show(int $saleId): \Illuminate\Testing\TestResponse
    {
        return $this->actingAs($this->cashier)
            ->getJson('/pos/register/'.$this->till->id.'/orders/'.$saleId);
    }
}
