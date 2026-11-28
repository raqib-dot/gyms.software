<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\Pass;
use App\Models\User;
use App\Services\ReachAudienceResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The "Trial Membership" audience read only trial Passes, which nothing in
 * the app creates, so a campaign to it always reached nobody. Gyms sell
 * trials as membership plans, and the plan's name is what says it is one.
 */
class ReachTrialAudienceTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function members_on_a_trial_plan_now_are_in_the_trial_audience(): void
    {
        $gym = Gym::factory()->create();
        app()->instance('current_gym', $gym);

        $trial = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => '7 Day Trial']);
        $monthly = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Monthly']);

        $onTrial = $this->member($gym, 'on-trial@example.com');
        $this->membership($gym, $onTrial, $trial, Membership::STATUS_ACTIVE, now()->addDays(3));

        $trialOver = $this->member($gym, 'trial-over@example.com');
        $this->membership($gym, $trialOver, $trial, Membership::STATUS_ACTIVE, now()->subDays(3));

        $cancelledTrial = $this->member($gym, 'cancelled-trial@example.com');
        $this->membership($gym, $cancelledTrial, $trial, Membership::STATUS_CANCELLED, now()->addDays(3));

        $onMonthly = $this->member($gym, 'monthly@example.com');
        $this->membership($gym, $onMonthly, $monthly, Membership::STATUS_ACTIVE, null);

        // Also on a trial pass: still sent the campaign once, not twice.
        Pass::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $onTrial->id,
            'type' => 'trial',
        ]);

        $emails = [];
        app(ReachAudienceResolver::class)->chunkMembers('trial_membership', function ($users) use (&$emails): void {
            $emails = array_merge($emails, $users->pluck('email')->all());
        });

        $this->assertSame(['on-trial@example.com'], $emails);
    }

    #[Test]
    public function only_plans_named_as_a_trial_and_trials_with_a_last_day_count(): void
    {
        $gym = Gym::factory()->create();
        app()->instance('current_gym', $gym);

        $trialWeek = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Trial Week']);
        $industrial = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'name' => 'Industrial Estate Corporate']);

        $onTrial = $this->member($gym, 'trial-week@example.com');
        $this->membership($gym, $onTrial, $trialWeek, Membership::STATUS_ACTIVE, now()->addDays(2));

        // "trial" inside another word is not a trial.
        $corporate = $this->member($gym, 'corporate@example.com');
        $this->membership($gym, $corporate, $industrial, Membership::STATUS_ACTIVE, now()->addDays(20));

        // Set to renew by itself, so it has no last day: a paying member on a
        // plan with "trial" in its name, not somebody trying the gym out.
        $rolling = $this->member($gym, 'rolling-trial@example.com');
        $this->membership($gym, $rolling, $trialWeek, Membership::STATUS_ACTIVE, null);

        $emails = [];
        app(ReachAudienceResolver::class)->chunkMembers('trial_membership', function ($users) use (&$emails): void {
            $emails = array_merge($emails, $users->pluck('email')->all());
        });

        $this->assertSame(['trial-week@example.com'], $emails);
    }

    #[Test]
    public function a_trial_pass_still_counts(): void
    {
        $gym = Gym::factory()->create();
        app()->instance('current_gym', $gym);

        $member = $this->member($gym, 'trial-pass@example.com');
        Pass::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'type' => 'trial',
        ]);

        $emails = [];
        app(ReachAudienceResolver::class)->chunkMembers('trial_membership', function ($users) use (&$emails): void {
            $emails = array_merge($emails, $users->pluck('email')->all());
        });

        $this->assertSame(['trial-pass@example.com'], $emails);
    }

    private function member(Gym $gym, string $email): User
    {
        return User::factory()->member()->create([
            'gym_id' => $gym->id,
            'email' => $email,
            'email_verified_at' => now(),
        ]);
    }

    private function membership(Gym $gym, User $member, MembershipPlan $plan, string $status, ?\DateTimeInterface $endsOn): Membership
    {
        return Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => $status,
            'auto_renew' => false,
            'start_date' => now()->subDays(4)->toDateString(),
            'end_date' => $endsOn ? \Illuminate\Support\Carbon::instance($endsOn)->toDateString() : null,
        ]);
    }
}
