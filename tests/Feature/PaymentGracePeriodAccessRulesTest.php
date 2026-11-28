<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Inside the payment grace period a member with a late payment is still let
 * in, but the grace period used to return "allowed" before any other rule
 * ran: an off-peak member got in at any hour and a single-site member at any
 * linked gym while their payment was late.
 */
class PaymentGracePeriodAccessRulesTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        // A Wednesday.
        Carbon::setTestNow('2026-10-07 20:00:00');
    }

    #[Test]
    public function inside_the_grace_period_the_member_is_let_in_with_a_warning(): void
    {
        $membership = $this->pastDueMembership(accessHours: null);

        $result = $this->validate($membership);

        $this->assertTrue($result['allowed']);
        $this->assertSame('payment_failed', $result['warning'] ?? null);
    }

    #[Test]
    public function an_off_peak_member_inside_the_grace_period_is_still_held_to_off_peak_hours(): void
    {
        $offPeak = ['wed' => ['enabled' => true, 'from' => '09:00', 'to' => '16:00']];
        $membership = $this->pastDueMembership(accessHours: $offPeak);

        $result = $this->validate($membership);

        $this->assertFalse($result['allowed']);
        $this->assertSame('access_restricted', $result['reason']);
    }

    #[Test]
    public function outside_the_grace_period_the_member_is_stopped(): void
    {
        $membership = $this->pastDueMembership(accessHours: null, pastDueDaysAgo: 10);

        $result = $this->validate($membership);

        $this->assertFalse($result['allowed']);
        $this->assertSame('payment_failed', $result['reason']);
    }

    #[Test]
    public function a_single_site_member_inside_the_grace_period_cannot_use_another_gym(): void
    {
        $membership = $this->pastDueMembership(accessHours: null);
        $otherGym = Gym::factory()->create();

        $method = new \ReflectionMethod(CheckInService::class, 'validateMembership');
        $result = $method->invoke(app(CheckInService::class), $membership->user, (int) $otherGym->id);

        $this->assertFalse($result['allowed']);
        $this->assertSame('linked_gym_not_allowed', $result['reason']);
    }

    /**
     * @param  array<string, mixed>|null  $accessHours
     */
    private function pastDueMembership(?array $accessHours, int $pastDueDaysAgo = 1): Membership
    {
        $gym = Gym::factory()->create(['timezone' => 'UTC']);
        $gym->setSetting('payments.direct_debit.grace_period_days', 3);

        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'price' => 30,
            'billing_period' => 'monthly',
            'has_24_7_access' => false,
            'access_hours' => $accessHours,
            'allows_linked_gym_access' => false,
        ]);

        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'billing_state' => Membership::BILLING_PAST_DUE,
            'past_due_since' => now()->subDays($pastDueDaysAgo),
            'next_billing_date' => now()->subDays($pastDueDaysAgo)->toDateString(),
            'end_date' => null,
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function validate(Membership $membership): array
    {
        $method = new \ReflectionMethod(CheckInService::class, 'validateMembership');

        return $method->invoke(app(CheckInService::class), $membership->user);
    }
}
