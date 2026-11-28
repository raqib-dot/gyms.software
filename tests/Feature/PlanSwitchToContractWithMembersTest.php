<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\Gym;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A membership with no contract end date of its own takes its term from the
 * plan. Turning a rolling plan into a contract therefore put a minimum term on
 * members who joined to cancel any time, and ended the long-standing ones at
 * their next due date. A plan with members on it cannot be made a contract.
 */
class PlanSwitchToContractWithMembersTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class]);
    }

    #[Test]
    public function a_rolling_plan_with_members_on_it_cannot_be_made_a_contract(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $plan = $this->rollingPlan($gym);
        $membership = $this->membershipOn($plan, Membership::STATUS_ACTIVE, now()->subMonths(3));

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $plan), $this->contractInput())
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commitment_type']);

        $plan->refresh();
        $this->assertSame(MembershipPlan::COMMITMENT_ROLLING, $plan->commitment_type);
        $this->assertNull($plan->minimum_contract_months);
        $this->assertTrue($membership->fresh()->canCancel());
    }

    #[Test]
    public function members_waiting_to_start_or_on_a_pause_block_the_switch_too(): void
    {
        [$gym, $owner] = $this->gymWithOwner();

        foreach ([
            Membership::STATUS_PENDING,
            Membership::STATUS_PAUSED,
            Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
        ] as $status) {
            $plan = $this->rollingPlan($gym);
            $this->membershipOn($plan, $status, now()->subMonths(2));

            $this->actingAs($owner)
                ->putJson(route('memberships.plans.update', $plan), $this->contractInput())
                ->assertStatus(422)
                ->assertJsonValidationErrors(['commitment_type']);

            $this->assertSame(MembershipPlan::COMMITMENT_ROLLING, $plan->fresh()->commitment_type, $status);
        }
    }

    #[Test]
    public function a_rolling_plan_nobody_is_on_can_still_be_made_a_contract(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $plan = $this->rollingPlan($gym);
        $this->membershipOn($plan, Membership::STATUS_EXPIRED, now()->subYears(2));
        $this->membershipOn($plan, Membership::STATUS_CANCELLED, now()->subYear());

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $plan), $this->contractInput())
            ->assertSuccessful();

        $plan->refresh();
        $this->assertSame(MembershipPlan::COMMITMENT_CONTRACT, $plan->commitment_type);
        $this->assertSame(12, (int) $plan->minimum_contract_months);
    }

    #[Test]
    public function a_contract_plan_with_members_on_it_can_still_be_edited(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Twelve months',
            'commitment_type' => MembershipPlan::COMMITMENT_CONTRACT,
            'minimum_contract_months' => 12,
        ]);
        $this->membershipOn($plan, Membership::STATUS_ACTIVE, now()->subMonths(3));

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $plan), $this->contractInput(['name' => 'Twelve months saver']))
            ->assertSuccessful();

        $plan->refresh();
        $this->assertSame('Twelve months saver', $plan->name);
        $this->assertSame(MembershipPlan::COMMITMENT_CONTRACT, $plan->commitment_type);
    }

    #[Test]
    public function the_plan_api_refuses_the_same_switch(): void
    {
        [$gym, $owner] = $this->gymWithOwner();
        $plan = $this->rollingPlan($gym);
        $this->membershipOn($plan, Membership::STATUS_ACTIVE, now()->subMonths(3));

        $this->actingAs($owner)
            ->putJson('/api/membership-plans/'.$plan->id, [
                'commitment_type' => 'contract',
                'minimum_contract_months' => 12,
            ])
            ->assertStatus(422)
            ->assertJsonPath('success', false);

        $this->assertSame(MembershipPlan::COMMITMENT_ROLLING, $plan->fresh()->commitment_type);

        $empty = $this->rollingPlan($gym);

        $this->actingAs($owner)
            ->putJson('/api/membership-plans/'.$empty->id, [
                'commitment_type' => 'contract',
                'minimum_contract_months' => 12,
            ])
            ->assertSuccessful();

        $this->assertSame(MembershipPlan::COMMITMENT_CONTRACT, $empty->fresh()->commitment_type);
    }

    /**
     * @return array{0: Gym, 1: User}
     */
    private function gymWithOwner(): array
    {
        $gym = Gym::factory()->create(['currency' => 'GBP']);

        // Contracts need a way to take payments, so the gym has Direct Debit.
        GymPaymentConnection::query()->create([
            'gym_id' => $gym->id,
            'provider' => 'gocardless',
            'environment' => 'live',
            'status' => 'connected',
            'provider_account_id' => 'acc_'.$gym->id,
            'provider_organisation_id' => 'org_'.$gym->id,
            'provider_creditor_id' => 'cr_'.$gym->id,
            'access_token' => 'token_'.$gym->id,
            'connected_at' => now()->subDay(),
            'last_verified_at' => now()->subHour(),
        ]);

        return [$gym, User::factory()->gymOwner()->create(['gym_id' => $gym->id])];
    }

    private function rollingPlan(Gym $gym): MembershipPlan
    {
        return MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'commitment_type' => MembershipPlan::COMMITMENT_ROLLING,
            'minimum_contract_months' => null,
        ]);
    }

    private function membershipOn(MembershipPlan $plan, string $status, \DateTimeInterface $startedOn): Membership
    {
        return Membership::factory()->create([
            'gym_id' => $plan->gym_id,
            'membership_plan_id' => $plan->id,
            'status' => $status,
            'start_date' => $startedOn->format('Y-m-d'),
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function contractInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Monthly',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'commitment_type' => 'contract',
            'minimum_contract_months' => 12,
            'contract_end_behaviour' => 'end',
            'auto_renew' => true,
            'is_active' => true,
            'is_visible' => true,
        ], $overrides);
    }
}
