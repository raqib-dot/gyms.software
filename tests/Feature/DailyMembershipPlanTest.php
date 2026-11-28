<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A plan billed every day that renews by itself, unlike a Day Pass, which is
 * a one-off. Everything that works out a period has to read "daily" as a day,
 * not fall back to a month.
 */
class DailyMembershipPlanTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([\App\Http\Middleware\EnsureGymHasCurrentPlan::class]);
    }

    #[Test]
    public function an_owner_can_save_a_daily_plan_that_renews_automatically(): void
    {
        $gym = $this->gym();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);

        $this->actingAs($owner)
            ->postJson(route('memberships.plans.store'), [
                'name' => 'Daily Rolling',
                'price' => 1,
                'billing_period' => 'daily',
                'commitment_type' => 'rolling',
                'renewal_collection' => 'member_choice',
                'auto_renew' => true,
                'is_active' => true,
                'is_visible' => true,
            ])
            ->assertSuccessful();

        $this->assertDatabaseHas('membership_plans', [
            'gym_id' => $gym->id,
            'name' => 'Daily Rolling',
            'billing_period' => 'daily',
            'commitment_type' => 'rolling',
        ]);
    }

    #[Test]
    public function a_daily_plan_falls_due_the_next_day(): void
    {
        $plan = MembershipPlan::factory()->make(['billing_period' => 'daily', 'billing_interval' => 1]);
        $today = Carbon::parse('2026-09-22');

        [$periodStart, $periodEnd] = $plan->billingPeriodWindow($today);
        $this->assertSame('2026-09-22', $periodStart->toDateString());
        $this->assertTrue($periodEnd->lt(Carbon::parse('2026-09-23')->endOfDay()));

        $nextBilling = (new \ReflectionMethod(MembershipService::class, 'calculateNextBillingDate'))
            ->invoke(app(MembershipService::class), $plan, $today);
        $this->assertSame('2026-09-23', $nextBilling->toDateString());
    }

    #[Test]
    public function the_kiosk_offers_automatic_renewal_on_daily_and_weekly_plans_but_not_a_day_pass(): void
    {
        $worthAsking = new \ReflectionMethod(\App\Http\Controllers\KioskController::class, 'kioskPlanRenewalIsWorthAsking');
        $kiosk = app(\App\Http\Controllers\KioskController::class);

        foreach (['daily', 'weekly', 'monthly', 'yearly'] as $period) {
            $plan = MembershipPlan::factory()->make(['billing_period' => $period]);
            $this->assertTrue($worthAsking->invoke($kiosk, $plan), "A {$period} plan should offer automatic renewal.");
        }

        $dayPass = MembershipPlan::factory()->make(['billing_period' => 'per_session']);
        $this->assertFalse($worthAsking->invoke($kiosk, $dayPass));
    }

    private function gym(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'daily-'.strtolower(Str::random(8)),
            'name' => 'Daily plan test package',
            'description' => 'Test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true],
            'limits' => [],
        ]);

        return Gym::factory()->create([
            'subdomain' => 'daily-'.strtolower(Str::random(5)),
            'currency' => 'GBP',
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
            'is_active' => true,
        ]);
    }
}
