<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\PosRegister;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Memberships on the staff till at /pos.
 *
 * Two promises. The till's catalogue carries the plans the desk can sell, and
 * only those. And the stamp the till polls moves whenever that list would come
 * back different, which is what gets an edit on to a till that is already open.
 */
class PosTillSellsMembershipsTest extends TestCase
{
    use RefreshDatabase;

    private Gym $gym;

    private User $staff;

    private PosRegister $till;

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
    }

    #[Test]
    public function the_till_catalogue_carries_the_plans_the_desk_can_sell(): void
    {
        $monthly = $this->plan(['name' => 'Monthly', 'price' => 35.00, 'display_order' => 1]);
        $ladies = $this->plan(['name' => 'Ladies only', 'price' => 30.00, 'audience' => 'women', 'display_order' => 2]);

        $this->plan(['name' => 'Switched off', 'is_active' => false]);
        $this->plan(['name' => 'Hidden', 'is_visible' => false]);
        $this->plan(['name' => 'Not on sale yet', 'available_from' => now()->addWeek()]);
        $this->plan(['name' => 'No longer on sale', 'available_until' => now()->subDay()]);
        $this->plan(['name' => 'Full', 'max_members' => 10, 'current_member_count' => 10]);
        $this->plan(['name' => 'Deleted'])->delete();
        MembershipPlan::factory()->create(['name' => 'Another gym']);

        $plans = $this->bootstrap()['membership_plans'];

        $this->assertSame(['Monthly', 'Ladies only'], array_column($plans, 'name'));

        $this->assertSame($monthly->id, $plans[0]['id']);
        $this->assertSame(35.0, (float) $plans[0]['price']);
        $this->assertSame(35.0, (float) $plans[0]['unit_price']);
        $this->assertSame('monthly', $plans[0]['billing_description']);
        $this->assertSame('', $plans[0]['audience_label']);

        $this->assertSame($ladies->id, $plans[1]['id']);
        $this->assertSame('Women only', $plans[1]['audience_label']);
    }

    #[Test]
    public function a_gym_that_cannot_charge_automatically_is_not_offered_a_contract(): void
    {
        $this->plan(['name' => 'Pay at the desk', 'renewal_collection' => 'at_gym']);
        $this->plan(['name' => 'Twelve month contract', 'commitment_type' => 'contract', 'minimum_contract_months' => 12]);

        $this->assertFalse($this->gym->takesAutomaticPayments());

        $this->assertSame(
            ['Pay at the desk'],
            array_column($this->bootstrap()['membership_plans'], 'name')
        );
    }

    #[Test]
    public function the_stamp_the_till_polls_matches_the_snapshot_until_something_changes(): void
    {
        $plan = $this->plan(['name' => 'Monthly', 'price' => 35.00]);

        $held = $this->bootstrap()['catalog_version'];

        $this->assertNotSame('', $held);
        $this->assertSame($held, $this->polledVersion(), 'An unchanged catalogue must not send the till back for a snapshot.');

        // The owner puts the price up.
        $this->travel(5)->seconds();
        $plan->update(['price' => 39.00]);

        $afterPrice = $this->polledVersion();
        $this->assertNotSame($held, $afterPrice);
        $this->assertSame($afterPrice, $this->bootstrap()['catalog_version']);
        $this->assertSame(39.0, (float) $this->bootstrap()['membership_plans'][0]['price']);

        // A second plan goes on sale.
        $this->plan(['name' => 'Annual', 'price' => 350.00]);
        $afterNew = $this->polledVersion();
        $this->assertNotSame($afterPrice, $afterNew);

        // The first one comes off sale.
        $plan->update(['is_visible' => false]);
        $afterHidden = $this->polledVersion();
        $this->assertNotSame($afterNew, $afterHidden);
        $this->assertSame(['Annual'], array_column($this->bootstrap()['membership_plans'], 'name'));
    }

    #[Test]
    public function the_stamp_moves_when_a_plan_comes_on_sale_by_date_alone(): void
    {
        $this->plan(['name' => 'January offer', 'available_from' => now()->addDay()]);

        $before = $this->polledVersion();

        // Nobody edits anything; the date simply arrives.
        $this->travel(2)->days();

        $this->assertNotSame($before, $this->polledVersion());
        $this->assertSame(['January offer'], array_column($this->bootstrap()['membership_plans'], 'name'));
    }

    #[Test]
    public function the_stamp_moves_when_a_product_changes(): void
    {
        $product = Product::factory()->create([
            'gym_id' => $this->gym->id,
            'price' => 2.50,
            'is_active' => true,
            'show_on_pos' => true,
        ]);

        $before = $this->polledVersion();

        $this->travel(5)->seconds();
        $product->update(['price' => 2.75]);

        $this->assertNotSame($before, $this->polledVersion());
    }

    #[Test]
    public function someone_who_cannot_use_the_till_cannot_read_its_stamp(): void
    {
        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        $this->actingAs($member)
            ->getJson('/pos/register/'.$this->till->id.'/catalog-version')
            ->assertForbidden();
    }

    #[Test]
    public function a_plan_sold_from_its_tile_puts_the_member_on_that_plan(): void
    {
        $plan = $this->plan(['name' => 'Monthly', 'price' => 35.00, 'renewal_collection' => 'at_gym']);
        $row = $this->bootstrap()['membership_plans'][0];

        $member = User::factory()->create(['gym_id' => $this->gym->id, 'role' => 'member']);

        // Exactly what the till posts for a plan tile: the row's id and price,
        // one of it, no tax, and the member the cashier attached.
        $this->actingAs($this->staff)->postJson(
            '/pos/register/'.$this->till->id.'/orders/checkout',
            [
                'cart_id' => 'cart-'.Str::random(10),
                'customer_id' => $member->id,
                'items' => [[
                    'membership_plan_id' => $row['id'],
                    'product_name' => $row['name'],
                    'quantity' => 1,
                    'unit_price' => $row['unit_price'],
                    'tax_rate_percent' => 0,
                    'price_includes_tax' => false,
                ]],
                'payments' => [[
                    'method' => 'cash',
                    'amount' => 35.00,
                    'tendered' => 40.00,
                ]],
                'total' => 35.00,
            ]
        )->assertOk()->assertJson(['ok' => true]);

        $membership = Membership::query()
            ->withoutGlobalScopes()
            ->where('user_id', $member->id)
            ->first();

        $this->assertNotNull($membership, 'The sale went through but nobody was put on the plan.');
        $this->assertSame($plan->id, (int) $membership->membership_plan_id);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function plan(array $attributes = []): MembershipPlan
    {
        return MembershipPlan::factory()->create(['gym_id' => $this->gym->id] + $attributes);
    }

    /**
     * The snapshot the till boots with.
     *
     * @return array<string, mixed>
     */
    private function bootstrap(): array
    {
        $response = $this->actingAs($this->staff)
            ->postJson('/pos/register/'.$this->till->id.'/bootstrap', ['client' => 'test-till', 'device_id' => 'test-till'])
            ->assertOk();

        return (array) $response->json('snapshot');
    }

    private function polledVersion(): string
    {
        return (string) $this->actingAs($this->staff)
            ->getJson('/pos/register/'.$this->till->id.'/catalog-version')
            ->assertOk()
            ->json('catalog_version');
    }
}
