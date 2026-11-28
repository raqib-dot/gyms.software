<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class OwnerOnboardingPlansStepTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_plans_step_creates_real_membership_plans(): void
    {
        [$gym, $owner] = $this->onboardingGym();

        $this->actingAs($owner)
            ->post(route('owner.onboarding.step', ['step' => 'plans']), [
                'plans' => [
                    ['name' => 'Weekly', 'price' => '12.50', 'billing_period' => 'weekly'],
                    ['name' => 'Monthly', 'price' => '39', 'billing_period' => 'monthly'],
                    ['name' => 'Day Pass', 'price' => '8', 'billing_period' => 'per_session'],
                ],
            ])
            ->assertRedirect(route('owner.onboarding.show'))
            ->assertSessionHas('success');

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Weekly',
            'price' => 12.50,
            'billing_period' => 'weekly',
            'is_active' => 1,
            'is_visible' => 1,
        ]);

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Monthly',
            'billing_period' => 'monthly',
            'display_order' => 1,
        ]);

        // A day pass is a single visit, so it must not renew.
        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Day Pass',
            'billing_period' => 'per_session',
            'auto_renew' => 0,
            'commitment_type' => MembershipPlan::COMMITMENT_ONE_OFF,
        ]);

        $gym->refresh();
        $this->assertTrue((bool) data_get($gym->settings, 'owner_onboarding_wizard.plans.completed'));
        $this->assertSame(3, (int) data_get($gym->settings, 'owner_onboarding_wizard.plans.count'));
    }

    #[Test]
    public function saving_the_step_again_edits_the_plans_instead_of_duplicating_them(): void
    {
        [$gym, $owner] = $this->onboardingGym();

        $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'plans']), [
            'plans' => [['name' => 'Monthly', 'price' => '30', 'billing_period' => 'monthly']],
        ]);

        $plan = MembershipPlan::query()->where('gym_id', $gym->id)->firstOrFail();

        $this->actingAs($owner)->post(route('owner.onboarding.step', ['step' => 'plans']), [
            'plans' => [
                ['id' => $plan->id, 'name' => 'Monthly', 'price' => '35', 'billing_period' => 'monthly'],
                ['name' => 'Yearly', 'price' => '350', 'billing_period' => 'yearly'],
            ],
        ]);

        $this->assertSame(2, MembershipPlan::query()->where('gym_id', $gym->id)->count());

        $plan->refresh();
        $this->assertSame('35.00', (string) $plan->price);
    }

    #[Test]
    public function a_plan_without_a_price_is_rejected(): void
    {
        [$gym, $owner] = $this->onboardingGym();

        $this->actingAs($owner)
            ->post(route('owner.onboarding.step', ['step' => 'plans']), [
                'plans' => [['name' => 'Monthly', 'billing_period' => 'monthly']],
            ])
            ->assertSessionHasErrors('plans.0.price');

        $this->assertSame(0, MembershipPlan::query()->where('gym_id', $gym->id)->count());

        $gym->refresh();
        $this->assertFalse((bool) data_get($gym->settings, 'owner_onboarding_wizard.plans.completed'));
    }

    #[Test]
    public function the_step_shows_the_plans_the_gym_already_has(): void
    {
        [$gym, $owner] = $this->onboardingGym();

        MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Off Peak',
            'price' => 24.00,
            'billing_period' => 'monthly',
        ]);

        $this->actingAs($owner)
            ->get(route('owner.onboarding.show'))
            ->assertOk()
            ->assertSee('4. Add Your Membership Plans')
            ->assertSee('value="Off Peak"', false)
            ->assertSee('value="24.00"', false)
            ->assertSee('name="plans[0][name]"', false);
    }

    #[Test]
    public function plan_names_typed_into_the_old_summary_box_come_back_as_rows(): void
    {
        [, $owner] = $this->onboardingGym([
            'owner_onboarding_wizard' => [
                'plans' => [
                    'completed' => true,
                    'summary' => 'Weekly, Monthly, 3 Months',
                ],
            ],
        ]);

        $response = $this->actingAs($owner)->get(route('owner.onboarding.show'))->assertOk();

        $response->assertSee('value="Weekly"', false);
        $response->assertSee('value="Monthly"', false);
        $response->assertSee('value="3 Months"', false);
        $response->assertDontSee('name="plans_summary"', false);
    }

    /**
     * @param  array<string, mixed>|null  $settings
     * @return array{0: Gym, 1: User}
     */
    private function onboardingGym(?array $settings = null): array
    {
        $gym = Gym::factory()->create([
            'settings' => $settings ?? ['owner_onboarding_wizard' => []],
        ]);

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'account_status' => User::ACCOUNT_STATUS_ONBOARDING,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        return [$gym, $owner];
    }
}
