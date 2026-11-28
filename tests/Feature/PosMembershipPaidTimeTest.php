<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A membership paid for on the till gives the member the time they paid for:
 * every period on the sale, starting today for one never paid before, and on
 * top of what is left for one that is running.
 */
class PosMembershipPaidTimeTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosRegister $till;

    private MembershipPlan $plan;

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
    }

    #[Test]
    public function three_months_rung_up_as_quantity_three_gives_three_months(): void
    {
        $member = $this->member();

        $this->sell($member, quantity: 3);

        $membership = $this->memberships($member)->sole();

        $this->assertSame(Membership::STATUS_ACTIVE, $membership->status);
        $this->assertGreaterThanOrEqual(
            now()->addDays(85)->toDateString(),
            $membership->end_date?->toDateString(),
            'Three paid months must not end after one.'
        );
    }

    #[Test]
    public function paying_for_a_membership_that_was_never_paid_starts_it_today_instead_of_adding_a_second(): void
    {
        $member = $this->member();

        $pending = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_PENDING,
            'activated_at' => null,
            'auto_renew' => false,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->sell($member);

        $this->assertSame(1, $this->memberships($member)->count(), 'The payment must activate the pending membership, not start another.');

        $pending->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $pending->status);
        $this->assertSame(now()->toDateString(), $pending->start_date?->toDateString());
        $this->assertSame(now()->addDays(30)->toDateString(), $pending->end_date?->toDateString());
    }

    #[Test]
    public function renewing_a_running_membership_adds_the_period_on_top_of_what_is_left(): void
    {
        $member = $this->member();

        $running = Membership::factory()->create([
            'gym_id' => $this->gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $this->plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'start_date' => now()->subDays(20)->toDateString(),
            'end_date' => now()->addDays(10)->toDateString(),
        ]);

        $this->sell($member, renewMembershipId: $running->id);

        $running->refresh();
        $this->assertSame(Membership::STATUS_ACTIVE, $running->status);
        $this->assertGreaterThanOrEqual(
            now()->addDays(38)->toDateString(),
            $running->end_date?->toDateString(),
            'The ten days left must be kept and the paid month added after them.'
        );
    }

    private function sell(User $member, int $quantity = 1, ?int $renewMembershipId = null): void
    {
        $total = round(30.00 * $quantity, 2);

        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            array_filter([
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'renew_membership_id' => $renewMembershipId,
                'items' => [[
                    'membership_plan_id' => $this->plan->id,
                    'product_name' => $this->plan->name,
                    'quantity' => $quantity,
                    'unit_price' => 30.00,
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                ]],
                'payments' => [['method' => 'cash', 'amount' => $total]],
                'total' => $total,
            ], static fn ($value): bool => $value !== null)
        )->assertOk()->assertJson(['ok' => true]);
    }

    private function member(): User
    {
        return User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);
    }

    private function memberships(User $member)
    {
        return Membership::query()->withoutGlobalScopes()->where('user_id', $member->id);
    }
}
