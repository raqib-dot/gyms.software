<?php

namespace Tests\Feature;

use App\Exceptions\MembershipException;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipPlansPayload;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A gym that only takes cash has no way to charge a contract, so it cannot
 * make one, and a contract it already has is kept off every sale list until
 * Stripe or GoCardless is connected.
 */
class CashOnlyGymContractsTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);
    }

    #[Test]
    public function a_cash_only_gym_cannot_make_a_contract_plan_until_a_provider_is_connected(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['commitment_type' => 'contract', 'minimum_contract_months' => 12]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commitment_type']);

        $this->assertDatabaseMissing('membership_plans', ['gym_id' => $gym->id, 'name' => 'Twelve months']);

        $this->connectGoCardless($gym);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['commitment_type' => 'contract', 'minimum_contract_months' => 12]))
            ->assertSuccessful();

        $this->assertDatabaseHas('membership_plans', ['gym_id' => $gym->id, 'name' => 'Twelve months', 'commitment_type' => 'contract']);
    }

    #[Test]
    public function a_cash_only_gym_cannot_make_an_always_automatic_rolling_plan(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['commitment_type' => 'rolling', 'renewal_collection' => 'automatic']))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['renewal_collection']);

        // Paid at the gym, or the member's own choice, is fine without a provider.
        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), $this->planInput(['commitment_type' => 'rolling', 'renewal_collection' => 'member_choice']))
            ->assertSuccessful();
    }

    #[Test]
    public function a_cash_only_gym_cannot_switch_a_plan_to_contract_but_can_still_edit_a_contract_it_has(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $rolling = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Monthly', 'commitment_type' => 'rolling']);
        $contract = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Old contract', 'commitment_type' => 'contract', 'minimum_contract_months' => 6]);

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $rolling), $this->planInput(['name' => 'Monthly', 'commitment_type' => 'contract', 'minimum_contract_months' => 12]))
            ->assertStatus(422)
            ->assertJsonValidationErrors(['commitment_type']);

        $this->assertSame('rolling', $rolling->fresh()->commitment_type);

        $this->actingAs($owner)
            ->putJson(route('memberships.plans.update', $contract), $this->planInput(['name' => 'Renamed contract', 'commitment_type' => 'contract', 'minimum_contract_months' => 6]))
            ->assertSuccessful();

        $this->assertSame('Renamed contract', $contract->fresh()->name);
        $this->assertSame('contract', $contract->fresh()->commitment_type);
    }

    #[Test]
    public function a_contract_at_a_cash_only_gym_is_flagged_on_the_board_and_kept_off_the_sale_lists(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $contract = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Twelve months', 'commitment_type' => 'contract', 'minimum_contract_months' => 12]);
        $automatic = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Auto monthly', 'commitment_type' => 'rolling', 'renewal_collection' => 'automatic']);
        $monthly = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Monthly', 'commitment_type' => 'rolling', 'renewal_collection' => 'member_choice']);

        $sellable = MembershipPlan::query()->where('gym_id', $gym->id)->sellableBy($gym)->pluck('id')->all();
        $this->assertSame([$monthly->id], $sellable);

        $rows = collect(app(MembershipPlansPayload::class)->board($owner)['plans'])->keyBy('id');
        $this->assertTrue($rows[$contract->id]['sale']['blocked']);
        $this->assertSame('Needs card or Direct Debit', $rows[$contract->id]['sale']['label']);
        $this->assertTrue($rows[$automatic->id]['sale']['blocked']);
        $this->assertFalse($rows[$monthly->id]['sale']['blocked']);

        $this->connectGoCardless($gym);
        $gym = $gym->fresh();

        $this->assertCount(3, MembershipPlan::query()->where('gym_id', $gym->id)->sellableBy($gym)->get());
        $rows = collect(app(MembershipPlansPayload::class)->board($owner)['plans'])->keyBy('id');
        $this->assertFalse($rows[$contract->id]['sale']['blocked']);
    }

    #[Test]
    public function staff_cannot_sell_a_contract_at_a_cash_only_gym_by_any_method(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $contract = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Twelve months', 'price' => 39.99, 'commitment_type' => 'contract', 'minimum_contract_months' => 12]);

        $this->actingAs($owner)
            ->postJson(route('memberships.store'), [
                'user_id' => $member->id,
                'membership_plan_id' => $contract->id,
                'payment_method' => 'card',
            ])
            ->assertStatus(422)
            ->assertJsonFragment(['message' => MembershipException::planNeedsCardOrDirectDebit()->getMessage()]);

        $this->assertDatabaseMissing('memberships', ['user_id' => $member->id, 'membership_plan_id' => $contract->id]);

        try {
            app(MembershipService::class)->createMembership($member, $contract, ['payment_method' => 'card']);
            $this->fail('A cash-only gym must not be able to start a contract.');
        } catch (MembershipException $e) {
            $this->assertSame(422, $e->getCode());
        }
    }

    #[Test]
    public function with_a_provider_connected_a_contract_is_sold_as_before(): void
    {
        $gym = $this->gym();
        $this->connectGoCardless($gym);
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id, 'approved_at' => now()]);
        $contract = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Twelve months', 'price' => 39.99, 'commitment_type' => 'contract', 'minimum_contract_months' => 12]);

        $this->actingAs($owner)
            ->postJson(route('memberships.store'), [
                'user_id' => $member->id,
                'membership_plan_id' => $contract->id,
                'payment_method' => 'card',
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('memberships', [
            'user_id' => $member->id,
            'membership_plan_id' => $contract->id,
            'status' => Membership::STATUS_ACTIVE,
        ]);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function planInput(array $overrides = []): array
    {
        return array_merge([
            'name' => 'Twelve months',
            'price' => 39.99,
            'billing_period' => 'monthly',
            'commitment_type' => 'rolling',
            'auto_renew' => true,
            'is_active' => true,
            'is_visible' => true,
        ], $overrides);
    }

    private function connectGoCardless(Gym $gym): void
    {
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
    }

    private function gym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'cash-only-'.uniqid(),
            'name' => 'Cash-only test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'kiosk_pin' => true, 'epos' => true, 'classes_enabled' => false],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'name' => 'Cash Corner Gym',
            'subdomain' => 'cashcorner',
            'currency' => 'GBP',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
