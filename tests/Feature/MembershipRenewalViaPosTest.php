<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\KioskLink;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessClientFactory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class MembershipRenewalViaPosTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function overdue_membership_can_be_renewed_via_pos_cash_payment(): void
    {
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

        $membership = Membership::create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'auto_renew' => true,
        ]);

        $membership->refresh();
        $this->assertTrue($membership->isOverdue());
        $posLink = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_POS,
            'created_by' => $staff->id,
        ]);

        $this->actingAs($staff);

        $response = $this->postJson('/api/kiosk/' . (string) $posLink->token() . '/pos/transactions', [
            'customer_id' => $member->id,
            'renew_membership_id' => $membership->id,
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
        $this->assertFalse($membership->isOverdue());
        $this->assertNotNull($membership->last_payment_date);
        $this->assertSame('cash', $membership->payment_method);
        $this->assertFalse((bool) $membership->auto_renew);
        $this->assertSame(now()->addDays(30)->toDateString(), $membership->end_date?->toDateString());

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
    }

    #[Test]
    public function direct_debit_membership_renewal_uses_gocardless_hosted_flow_when_connected(): void
    {
        $gym = Gym::factory()->create([
            'name' => 'Flex Fitness',
            'subdomain' => 'flexfitness',
            'gym_package_id' => $this->createPackage()->id,
            'subscription_status' => 'active',
        ]);

        $staff = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Flex Monthly',
            'price' => 55.00,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'auto_renew' => true,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_EXPIRED,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
            'next_billing_date' => now()->subDay()->toDateString(),
            'end_date' => now()->subDay()->toDateString(),
            'expired_at' => now()->subDay(),
        ]);

        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'sandbox',
            'status' => 'connected',
            'access_token' => 'connected_token',
            'provider_creditor_id' => 'CR_TEST_1',
            'connected_at' => now(),
            'last_verified_at' => now(),
        ]);

        $this->app->instance(GoCardlessClientFactory::class, new FakeMembershipRenewalGoCardlessClientFactory);

        $response = $this->actingAs($staff)
            ->post('https://flexfitness.gyms.software/gym/memberships/' . $membership->id . '/renew');

        $response->assertRedirect('https://pay-sandbox.gocardless.com/flow/staff-renewal-1');
        $this->assertDatabaseHas('billing_intents', [
            'membership_id' => $membership->id,
            'provider' => 'gocardless',
            'flow_type' => 'renewal_payment_and_mandate',
        ]);
    }

    private function createPackage(): GymPackage
    {
        return GymPackage::query()->create([
            'code' => 'membership-renew-pos-' . uniqid(),
            'name' => 'Membership renew POS package',
            'description' => 'Membership renew POS package',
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

class FakeMembershipRenewalGoCardlessClientFactory extends GoCardlessClientFactory
{
    public function makeForConnection(GymPaymentConnection $connection): object
    {
        return new class {
            public function billingRequests(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRQ_STAFF_RENEWAL_1',
                        ];
                    }
                };
            }

            public function billingRequestFlows(): object
            {
                return new class {
                    public function create(array $payload): object
                    {
                        return (object) [
                            'id' => 'BRF_STAFF_RENEWAL_1',
                            'authorisation_url' => 'https://pay-sandbox.gocardless.com/flow/staff-renewal-1',
                            'expires_at' => now()->addDays(7)->toIso8601String(),
                        ];
                    }
                };
            }
        };
    }
}
