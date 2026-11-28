<?php

namespace Tests\Feature;

use App\Jobs\ProcessBilling;
use App\Jobs\ResumeDuePausedMemberships;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\MembershipService;
use App\Services\TenantContext;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * Staff choose a resume date when they pause a membership, but nothing acted
 * on it: the member stayed paused, turned away at the door and not billed,
 * until someone pressed Resume. And resuming never counted the days against
 * the pause allowance, so it never ran out.
 */
class MembershipPauseResumeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_nightly_run_resumes_a_membership_on_its_resume_date(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');
        $membership = $this->membership(['next_billing_date' => '2026-10-10']);

        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-10-15'), 'Holiday');
        $this->assertSame('paused', $membership->fresh()->status);

        // The day before: still paused.
        Carbon::setTestNow('2026-10-14 03:00:00');
        (new ProcessBilling)->handle();
        $this->assertSame('paused', $membership->fresh()->status);

        // The resume date: active again, the charge pushed back by the pause.
        Carbon::setTestNow('2026-10-15 03:00:00');
        (new ProcessBilling)->handle();

        $fresh = $membership->fresh();
        $this->assertSame('active', $fresh->status);
        $this->assertNull($fresh->pause_resume_date);
        $this->assertSame('2026-10-24', $fresh->next_billing_date->toDateString());
    }

    #[Test]
    public function the_nightly_run_resumes_every_due_pause_in_a_gym_with_more_than_a_thousand(): void
    {
        Carbon::setTestNow('2026-10-15 03:00:00');
        $first = $this->membership();
        $template = collect($first->getAttributes())->except(['id', 'uuid', 'membership_number'])->all();

        // One member each: a member's paused membership is not resumed on
        // top of another active one of theirs.
        $memberTemplate = collect(User::query()->find($first->user_id)->getAttributes())
            ->except(['id', 'uuid', 'member_number', 'email'])
            ->all();
        $members = [];
        for ($i = 0; $i < 1049; $i++) {
            $members[] = array_merge($memberTemplate, [
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'member_number' => 'MBULK' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'email' => 'bulk-pause-' . $i . '@example.test',
            ]);
        }
        foreach (array_chunk($members, 250) as $chunk) {
            User::query()->insert($chunk);
        }
        $memberIds = User::query()->where('email', 'like', 'bulk-pause-%')->orderBy('id')->pluck('id')->all();

        // Paging by offset over rows that each resume drops out of the query
        // skipped every other page: 1,000 came back and the rest stayed
        // paused, with no Direct Debit running, for another night.
        $rows = [];
        for ($i = 0; $i < 1049; $i++) {
            $rows[] = array_merge($template, [
                'user_id' => $memberIds[$i],
                'uuid' => (string) \Illuminate\Support\Str::uuid(),
                'membership_number' => 'MSBULK' . str_pad((string) $i, 6, '0', STR_PAD_LEFT),
                'status' => Membership::STATUS_PAUSED,
                'paused_at' => '2026-10-01 09:00:00',
                'pause_resume_date' => '2026-10-15',
            ]);
        }
        foreach (array_chunk($rows, 250) as $chunk) {
            Membership::query()->withoutGlobalScopes()->insert($chunk);
        }
        $first->forceFill([
            'status' => Membership::STATUS_PAUSED,
            'paused_at' => '2026-10-01 09:00:00',
            'pause_resume_date' => '2026-10-15',
        ])->save();

        (new ProcessBilling)->handle();

        $this->assertSame(0, Membership::query()->withoutGlobalScopes()
            ->where('gym_id', $first->gym_id)
            ->where('status', Membership::STATUS_PAUSED)
            ->count());
        $this->assertSame(1050, Membership::query()->withoutGlobalScopes()
            ->where('gym_id', $first->gym_id)
            ->where('status', Membership::STATUS_ACTIVE)
            ->count());
    }

    #[Test]
    public function a_pause_ends_soon_after_midnight_in_the_gyms_own_timezone(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-10-01 13:00:00', 'UTC'));
        $membership = $this->membership([], 'America/New_York');
        app(MembershipService::class)->pauseMembership($membership, Carbon::parse('2026-10-15'), 'Holiday');
        TenantContext::applyGymTimezone('UTC');

        // 11:05 PM on the 14th in New York: not the resume date there yet.
        Carbon::setTestNow(Carbon::parse('2026-10-15 03:05:00', 'UTC'));
        (new ResumeDuePausedMemberships)->handle();
        $this->assertSame('paused', $membership->fresh()->status);

        // 12:05 AM on the 15th in New York. The nightly run alone would not
        // reach it until 10 PM that night, and the member was turned away
        // all day.
        Carbon::setTestNow(Carbon::parse('2026-10-15 04:05:00', 'UTC'));
        (new ResumeDuePausedMemberships)->handle();
        $this->assertSame('active', $membership->fresh()->status);

        // The worker goes back to the server's timezone for its next job.
        $this->assertSame('UTC', date_default_timezone_get());
    }

    #[Test]
    public function the_hourly_resume_runs_every_hour(): void
    {
        $event = collect(app(Schedule::class)->events())
            ->first(fn ($event): bool => $event->description === 'resume-due-paused-memberships');

        $this->assertNotNull($event);
        $this->assertSame('5 * * * *', $event->expression);
    }

    #[Test]
    public function a_resumed_pause_uses_up_the_allowance(): void
    {
        Carbon::setTestNow('2026-10-01 09:00:00');
        $membership = $this->membership(['pause_days_allowed' => 30, 'pause_days_used' => 0]);
        $service = app(MembershipService::class);

        $service->pauseMembership($membership, Carbon::parse('2026-10-21'), 'Injury');
        Carbon::setTestNow('2026-10-21 09:00:00');
        $service->resumeMembership($membership->fresh());

        $this->assertSame(20, (int) $membership->fresh()->pause_days_used);

        $service->pauseMembership($membership->fresh(), Carbon::parse('2026-10-31'), 'Travel');
        Carbon::setTestNow('2026-10-31 09:00:00');
        $service->resumeMembership($membership->fresh());

        // 30 of 30 days used: no more pauses.
        $this->assertFalse($membership->fresh()->canPause());
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function membership(array $attributes = [], string $timezone = 'UTC'): Membership
    {
        $gym = Gym::factory()->create(['is_active' => true, 'timezone' => $timezone]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);
        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id, 'price' => 30, 'billing_period' => 'monthly']);

        return Membership::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => true,
            'start_date' => '2026-09-01',
            'end_date' => null,
            'next_billing_date' => '2026-10-10',
            'pause_days_allowed' => 30,
            'pause_days_used' => 0,
        ], $attributes));
    }
}
