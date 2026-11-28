<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Payment;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\Transaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A renewal id only renews when the sale has that membership's plan on it.
 *
 * The till keeps the id on the cart after "renew on the till". When the
 * member changed their mind and the cashier sold them a bottle of water
 * instead, the id still went up with the sale and the water renewed the
 * membership for a full period.
 */
class PosStaleRenewalIdTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosRegister $till;

    private MembershipPlan $plan;

    private Product $water;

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

        $this->staff = User::factory()->create([
            'gym_id' => $this->gym->id,
            'role' => 'gym_owner',
        ]);

        $this->till = PosRegister::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Front desk',
            'code' => 'FD1',
            'is_active' => true,
        ]);

        $this->plan = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Monthly',
            'price' => 30.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);

        $this->water = Product::query()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Water',
            'price' => 1.00,
            'tax_rate' => 0,
            'price_includes_tax' => true,
            'is_active' => true,
            'track_inventory' => false,
        ]);
    }

    #[Test]
    public function a_bottle_of_water_does_not_renew_the_membership_left_on_the_cart(): void
    {
        [$member, $membership] = $this->memberWithTenDaysLeft();

        $this->sellWater($membership, $member)->assertOk()->assertJson(['ok' => true]);

        $this->assertMembershipUntouched($membership);

        $sale = Transaction::query()->withoutGlobalScopes()->where('user_id', $member->id)->sole();
        $this->assertNull($sale->membership_id);
        $this->assertSame(1.0, round((float) $sale->total_amount, 2));
    }

    #[Test]
    public function a_walk_in_sale_does_not_renew_the_membership_left_on_the_cart(): void
    {
        [, $membership] = $this->memberWithTenDaysLeft();

        // The cashier took the member off the sale, so nothing checks whose
        // membership the id names.
        $this->sellWater($membership, null)->assertOk()->assertJson(['ok' => true]);

        $this->assertMembershipUntouched($membership);
    }

    #[Test]
    public function another_plan_on_the_sale_does_not_renew_the_membership_left_on_the_cart(): void
    {
        [$member, $membership] = $this->memberWithTenDaysLeft();

        $other = MembershipPlan::factory()->create([
            'gym_id' => $this->gym->id,
            'name' => 'Annual',
            'price' => 300.00,
            'billing_period' => 'yearly',
            'billing_interval' => 1,
            'renewal_collection' => 'at_gym',
        ]);

        // Without the renewal id this sale is refused, because the member is
        // on a different plan. The id must not turn it into a renewal of the
        // monthly plan at the annual price.
        $this->actingAs($this->staff)->postJson('/pos/register/'.$this->till->id.'/orders/checkout', [
            'cart_id' => 'cart-'.Str::random(10),
            'customer_id' => $member->id,
            'renew_membership_id' => $membership->id,
            'items' => [[
                'membership_plan_id' => $other->id,
                'product_name' => 'Annual',
                'quantity' => 1,
                'unit_price' => 300.00,
                'tax_rate_percent' => 0,
                'price_includes_tax' => false,
            ]],
            'payments' => [['method' => 'cash', 'amount' => 300.00]],
            'total' => 300.00,
        ])->assertJson(['ok' => false]);

        $this->assertMembershipUntouched($membership);
    }

    private function sellWater(Membership $membership, ?User $customer): TestResponse
    {
        return $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            array_filter([
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $customer?->id,
                'renew_membership_id' => $membership->id,
                'items' => [[
                    'product_id' => $this->water->id,
                    'product_name' => 'Water',
                    'quantity' => 1,
                    'unit_price' => 1.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => true,
                ]],
                'payments' => [['method' => 'cash', 'amount' => 1.00]],
                'total' => 1.00,
            ], static fn ($value): bool => $value !== null)
        );
    }

    /**
     * @return array{0: User, 1: Membership}
     */
    private function memberWithTenDaysLeft(): array
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $membership = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'payment_method' => 'card',
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        return [$member, $membership];
    }

    private function assertMembershipUntouched(Membership $membership): void
    {
        $after = $membership->fresh();

        $this->assertSame(
            now()->addDays(10)->toDateString(),
            $after->end_date?->toDateString(),
            'No period was paid for, so none is added.'
        );
        $this->assertSame('card', $after->payment_method);
        $this->assertNull($after->last_payment_date);
        $this->assertFalse(
            Payment::query()->withoutGlobalScopes()->where('membership_id', $membership->id)->exists(),
            'The payment for the water is not a payment for the membership.'
        );
    }
}
