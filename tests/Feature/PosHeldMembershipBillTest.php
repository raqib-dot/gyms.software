<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A cashier parks a bill with a membership on it and takes payment later.
 *
 * The till used to park every line without its plan or its tax flag. The
 * membership came back from the Order Hub as a custom amount, so the member
 * paid and got no membership, and a price with the tax inside it came back
 * with the tax added again.
 */
class PosHeldMembershipBillTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_parked_membership_comes_back_as_a_membership_and_is_sold_as_one(): void
    {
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

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);

        // What CartActions sends when the cashier presses Hold.
        $held = $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/hold', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'discount' => ['type' => 'none', 'value' => ''],
            'items' => [
                [
                    'product_id' => null,
                    'membership_plan_id' => $plan->id,
                    'product_name' => 'Monthly',
                    'unit_price' => 30.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                    'quantity' => 1,
                ],
                [
                    'product_id' => null,
                    'membership_plan_id' => null,
                    'product_name' => 'Towel hire',
                    'unit_price' => 3.00,
                    'tax_rate_percent' => 20,
                    'price_includes_tax' => true,
                    'quantity' => 1,
                ],
            ],
        ])->assertOk();

        $saleId = (int) $held->json('sale.id');
        $this->assertGreaterThan(0, $saleId);

        // What the Order Hub reads back when the cashier recalls it.
        $detail = $this->actingAs($staff)
            ->getJson('/pos/register/'.$till->id.'/orders/'.$saleId)
            ->assertOk();

        $lines = collect($detail->json('sale.items'))->keyBy('name');
        $this->assertSame($plan->id, $lines['Monthly']['membership_plan_id']);
        $this->assertTrue($lines['Towel hire']['price_includes_tax']);
        $this->assertEquals(3.00, $lines['Towel hire']['line_total']);
        $this->assertSame($member->id, $detail->json('sale.customer.id'));
        $this->assertEquals(33.00, $detail->json('sale.total'));

        // And what the till posts when it is paid for.
        $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'hold_sale_id' => $saleId,
            'items' => [
                [
                    'product_id' => null,
                    'membership_plan_id' => $plan->id,
                    'product_name' => 'Monthly',
                    'unit_price' => 30.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                    'quantity' => 1,
                ],
                [
                    'product_id' => null,
                    'membership_plan_id' => null,
                    'product_name' => 'Towel hire',
                    'unit_price' => 3.00,
                    'tax_rate_percent' => 20,
                    'price_includes_tax' => true,
                    'quantity' => 1,
                ],
            ],
            'payments' => [['method' => 'cash', 'amount' => 33.00, 'tendered' => 33.00]],
            'total' => 33.00,
        ])->assertOk()->assertJson(['ok' => true]);

        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->sole();
        $this->assertSame((int) $plan->id, (int) $membership->membership_plan_id);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);

        // The parked bill was replaced by the sale, not left beside it.
        $sale = Transaction::query()->withoutGlobalScopes()->where('gym_id', $gym->id)->whereNull('deleted_at')->sole();
        $this->assertSame('paid', $sale->payment_status);
        $this->assertEquals(33.00, (float) $sale->total_amount);
        $this->assertDatabaseHas('transaction_items', [
            'transaction_id' => $sale->id,
            'membership_plan_id' => $plan->id,
            'item_type' => 'membership',
        ]);
    }

    /**
     * "Renew on the till" for a membership that has run out, parked while the
     * member fetches their card. The parked bill dropped which membership it
     * renewed, so paying it sold the member a second membership and left the
     * one they came in about expired.
     */
    #[Test]
    public function a_parked_renewal_still_renews_the_same_membership_when_it_is_paid(): void
    {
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

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);

        $expired = Membership::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subWeek()->toDateString(),
            'next_billing_date' => now()->subWeek()->toDateString(),
            'auto_renew' => false,
        ]);

        $line = [
            'product_id' => null,
            'membership_plan_id' => $plan->id,
            'product_name' => 'Monthly',
            'unit_price' => 30.00,
            'tax_rate_percent' => 0,
            'price_includes_tax' => false,
            'quantity' => 1,
        ];

        $held = $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/hold', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'renew_membership_id' => $expired->id,
            'discount' => ['type' => 'none', 'value' => ''],
            'items' => [$line],
        ])->assertOk();

        $saleId = (int) $held->json('sale.id');

        $detail = $this->actingAs($staff)
            ->getJson('/pos/register/'.$till->id.'/orders/'.$saleId)
            ->assertOk();

        $this->assertSame($expired->id, $detail->json('sale.renew_membership_id'));

        // The till posts back the renewal the recalled bill told it about.
        $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'renew_membership_id' => $detail->json('sale.renew_membership_id'),
            'hold_sale_id' => $saleId,
            'items' => [$line],
            'payments' => [['method' => 'cash', 'amount' => 30.00, 'tendered' => 30.00]],
            'total' => 30.00,
        ])->assertOk()->assertJson(['ok' => true, 'membership_renewed' => true]);

        $membership = Membership::query()->withoutGlobalScopes()->where('user_id', $member->id)->sole();
        $this->assertSame((int) $expired->id, (int) $membership->id);
        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
    }

    /**
     * A bill parked with a membership id from another gym keeps nothing of it.
     */
    #[Test]
    public function a_parked_bill_does_not_keep_a_membership_from_another_gym(): void
    {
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

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'currency' => 'GBP',
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);
        $otherGym = Gym::factory()->create(['currency' => 'GBP']);

        $staff = User::factory()->create(['gym_id' => $gym->id, 'role' => 'gym_owner']);
        $member = User::factory()->create(['gym_id' => $gym->id, 'role' => 'member']);
        $otherMember = User::factory()->create(['gym_id' => $otherGym->id, 'role' => 'member']);

        $till = PosRegister::query()->create([
            'gym_id' => $gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);
        $otherPlan = MembershipPlan::factory()->create(['gym_id' => $otherGym->id]);

        $otherGymsMembership = Membership::query()->create([
            'gym_id' => $otherGym->id,
            'user_id' => $otherMember->id,
            'membership_plan_id' => $otherPlan->id,
            'status' => Membership::STATUS_EXPIRED,
            'start_date' => now()->subMonths(2)->toDateString(),
            'end_date' => now()->subWeek()->toDateString(),
            'auto_renew' => false,
        ]);

        $held = $this->actingAs($staff)->postJson('/pos/register/'.$till->id.'/orders/hold', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'renew_membership_id' => $otherGymsMembership->id,
            'discount' => ['type' => 'none', 'value' => ''],
            'items' => [[
                'product_id' => null,
                'membership_plan_id' => $plan->id,
                'product_name' => 'Monthly',
                'unit_price' => 30.00,
                'tax_rate_percent' => 0,
                'price_includes_tax' => false,
                'quantity' => 1,
            ]],
        ])->assertOk();

        $saleId = (int) $held->json('sale.id');

        $this->assertNull(Transaction::query()->withoutGlobalScopes()->findOrFail($saleId)->membership_id);
        $this->actingAs($staff)
            ->getJson('/pos/register/'.$till->id.'/orders/'.$saleId)
            ->assertOk()
            ->assertJsonPath('sale.renew_membership_id', null);
    }
}
