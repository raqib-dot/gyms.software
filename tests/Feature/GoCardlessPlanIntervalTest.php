<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\GoCardlessBillingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A quarterly plan had no GoCardless interval, so it was treated as a
 * one-off: the member paid once, got no end date and kept access for ever.
 * Monthly dates also overflowed, so a 31 January start was next due 3 March
 * and every later collection moved to the 3rd.
 */
class GoCardlessPlanIntervalTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function a_quarterly_plan_collects_every_three_months(): void
    {
        Carbon::setTestNow('2026-10-05 10:00:00');
        [$membership, $plan, $profile] = $this->scenario('quarterly');

        $this->assertTrue($this->invokePrivate('planSupportsRecurringCollection', $plan));

        $payload = $this->invokePrivate('buildSubscriptionPayload', $membership, $plan, $profile);

        $this->assertSame('monthly', $payload['interval_unit']);
        $this->assertSame(3, $payload['interval']);
        $this->assertSame('2027-01-05', $payload['start_date']);
    }

    #[Test]
    public function a_monthly_plan_started_on_the_31st_is_next_due_at_the_end_of_february(): void
    {
        [, $plan] = $this->scenario('monthly');

        $next = $this->invokePrivate('resolveNextBillingDate', $plan, Carbon::parse('2027-01-31'));

        $this->assertSame('2027-02-28', $next->toDateString());
    }

    #[Test]
    public function a_yearly_plan_started_on_29_february_renews_on_28_february(): void
    {
        [, $plan] = $this->scenario('yearly');

        $next = $this->invokePrivate('resolveNextBillingDate', $plan, Carbon::parse('2028-02-29'));

        $this->assertSame('2029-02-28', $next->toDateString());
    }

    /**
     * @return array{0: Membership, 1: MembershipPlan, 2: MemberBillingProfile}
     */
    private function scenario(string $period): array
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 90,
            'billing_period' => $period,
            'billing_interval' => 1,
            'auto_renew' => true,
            'duration_days' => null,
        ]);
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'payment_method' => 'direct_debit',
            'auto_renew' => true,
        ]);
        $profile = MemberBillingProfile::query()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'provider' => 'gocardless',
            'payment_mode' => 'direct_debit',
            'provider_mandate_id' => 'MD_INTERVAL_1',
            'mandate_status' => 'active',
        ]);

        return [$membership, $plan, $profile];
    }

    private function invokePrivate(string $method, mixed ...$arguments): mixed
    {
        $reflection = new \ReflectionMethod(GoCardlessBillingService::class, $method);

        return $reflection->invoke(app(GoCardlessBillingService::class), ...$arguments);
    }
}
