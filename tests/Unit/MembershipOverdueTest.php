<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Tests\TestCase;

class MembershipOverdueTest extends TestCase
{
    #[Test]
    public function it_flags_memberships_as_overdue_and_blocks_access(): void
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::create([
            'gym_id' => $gym->id,
            'name' => 'Test Plan',
            'price' => 50,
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
        $this->assertFalse($membership->canBookClass());
    }

    #[Test]
    public function it_does_not_mark_memberships_overdue_when_renewal_is_in_future(): void
    {
        $gym = Gym::factory()->create();
        $user = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::create([
            'gym_id' => $gym->id,
            'name' => 'Future Plan',
            'price' => 50,
            'has_class_access' => true,
        ]);

        $membership = Membership::create([
            'gym_id' => $gym->id,
            'user_id' => $user->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subMonth()->toDateString(),
            'next_billing_date' => now()->addDay()->toDateString(),
            'auto_renew' => true,
        ]);

        $membership->refresh();

        $this->assertFalse($membership->isOverdue());
        $this->assertTrue($membership->canAccessNow());
        $this->assertTrue($membership->canBookClass());
    }
}
