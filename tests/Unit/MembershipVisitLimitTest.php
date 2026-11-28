<?php

namespace Tests\Unit;

use PHPUnit\Framework\Attributes\Test;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class MembershipVisitLimitTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function fixed_term_membership_visit_limit_uses_membership_duration_window(): void
    {
        $gym = Gym::factory()->create();
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'billing_period' => 'monthly',
            'billing_interval' => 1,
            'visit_limit_per_period' => 1,
        ]);

        // Monthly fixed-term window: Jan 31 -> Mar 2 (30 days).
        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'start_date' => '2026-01-31',
            'next_billing_date' => '2026-02-28',
            'end_date' => '2026-03-02',
        ]);

        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_id' => $membership->id,
            'status' => 'success',
            'checked_in_at' => Carbon::parse('2026-03-01 09:00:00'),
        ]);

        $this->assertTrue($membership->fresh()->hasReachedVisitLimit());
    }
}

