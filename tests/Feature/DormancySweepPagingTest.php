<?php

namespace Tests\Feature;

use App\Jobs\MarkDormantMembers;
use App\Jobs\ProcessBilling;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Both dormancy sweeps page through "not yet dormant" memberships while
 * marking them dormant. Offset paging then skipped a page's worth of rows
 * each time, so qualifying members were flagged a run or more late.
 */
class DormancySweepPagingTest extends TestCase
{
    use RefreshDatabase;

    private const MEMBERSHIPS = 150;

    #[Test]
    public function mark_dormant_members_flags_every_qualifying_membership_in_one_run(): void
    {
        $gym = $this->gymWithIdleMemberships();

        (new MarkDormantMembers())->handle();

        $this->assertSame(0, $this->stillNotDormant($gym));
    }

    #[Test]
    public function process_billing_dormancy_sweep_flags_every_qualifying_membership_in_one_run(): void
    {
        $gym = $this->gymWithIdleMemberships();

        $sweep = new \ReflectionMethod(ProcessBilling::class, 'identifyDormantMembers');
        $marked = $sweep->invoke(new ProcessBilling());

        $this->assertSame(self::MEMBERSHIPS, $marked);
        $this->assertSame(0, $this->stillNotDormant($gym));
    }

    private function gymWithIdleMemberships(): Gym
    {
        $gym = Gym::factory()->create(['is_active' => true]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        // Started long ago, never checked in: every one qualifies.
        Membership::factory()->count(self::MEMBERSHIPS)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subDays(90),
            'end_date' => now()->addDays(90),
            'dormant_at' => null,
            'cancelled_at' => null,
        ]);

        return $gym;
    }

    private function stillNotDormant(Gym $gym): int
    {
        return Membership::query()
            ->where('gym_id', $gym->id)
            ->whereNull('dormant_at')
            ->count();
    }
}
