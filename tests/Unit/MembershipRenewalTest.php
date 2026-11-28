<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use Tests\TestCase;

class MembershipRenewalTest extends TestCase
{
    #[Test]
    public function it_allows_renewing_an_overdue_auto_renew_membership(): void
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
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
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->subDay()->toDateString(),
            'auto_renew' => true,
        ]);

        $membership->refresh();

        $this->assertTrue($membership->isOverdue());
        $this->assertFalse($membership->canAccessNow());

        /** @var MembershipService $service */
        $service = app(MembershipService::class);
        $service->renewMembership($membership);

        $membership->refresh();

        $this->assertFalse($membership->isOverdue());
        $this->assertTrue($membership->canAccessNow());
        $this->assertNotNull($membership->next_billing_date);
        $this->assertGreaterThanOrEqual(0, $membership->renewal_days_left);
    }
}
