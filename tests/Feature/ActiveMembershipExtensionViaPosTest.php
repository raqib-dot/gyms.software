<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ActiveMembershipExtensionViaPosTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function active_membership_is_extended_when_membership_is_sold_again_via_pos(): void
    {
        Carbon::setTestNow(Carbon::create(2026, 1, 10, 12, 0, 0));

        $gym = Gym::factory()->create([
            'gym_package_id' => $this->createPackage()->id,
        ]);
        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'price' => 50,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'has_class_access' => true,
        ]);

        $originalNextBilling = now()->addDays(10)->toDateString();

        $membership = Membership::create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => $originalNextBilling,
            'auto_renew' => true,
            'payment_method' => 'direct_debit',
        ]);
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff);

        $response = $this->postJson('/api/kiosk/' . (string) $posLink->token() . '/pos/transactions', [
            'customer_id' => $member->id,
            'items' => [
                [
                    'name' => 'Membership renewal - Monthly',
                    'item_type' => 'membership',
                    'membership_plan_id' => $plan->id,
                    'quantity' => 1,
                    'unit_price' => 50.00,
                    'tax_rate' => 0,
                ],
            ],
            'payment_method' => 'cash',
            'amount_tendered' => 50.00,
        ], [
            'X-Kiosk-Secret' => (string) $posLink->secret(),
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
                'membership_renewed' => true,
            ]);

        $membership->refresh();

        $expectedEndDate = Carbon::parse($originalNextBilling)->addDays(30)->toDateString();

        $this->assertSame('cash', $membership->payment_method);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame($expectedEndDate, $membership->end_date?->toDateString());
        $this->assertNotNull($membership->last_payment_date);

        $this->assertDatabaseHas('transactions', [
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'staff_id' => $staff->id,
            'membership_id' => $membership->id,
            'status' => 'completed',
            'payment_status' => 'paid',
        ]);

        $this->assertDatabaseHas('payments', [
            'gym_id' => $gym->id,
            'membership_id' => $membership->id,
            'payment_method' => 'cash',
            'status' => 'succeeded',
        ]);

        Carbon::setTestNow();
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'active-renew-pos-' . uniqid(),
            'name' => 'Active renew POS package',
            'description' => 'Active renew POS package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'epos' => true,
            ],
            'limits' => [],
        ]);
    }
}
