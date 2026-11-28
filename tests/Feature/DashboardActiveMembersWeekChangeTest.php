<?php

namespace Tests\Feature;

use App\Models\Gym;
use App\Models\Membership;
use App\Models\User;
use App\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard's "Active members vs last 7 days" compares today's active
 * memberships with the number a week ago. The week-ago count took in paused
 * and never-started memberships that today's count leaves out, so a gym with
 * any of them saw a drop every day although nothing had changed.
 */
class DashboardActiveMembersWeekChangeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function long_paused_and_never_started_memberships_do_not_show_as_a_drop(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));
        Cache::flush();

        $gym = Gym::factory()->create();
        $this->memberships($gym, 4, ['status' => Membership::STATUS_ACTIVE]);
        $this->memberships($gym, 2, ['status' => Membership::STATUS_PAUSED, 'paused_at' => now()->subDays(30)]);
        $this->memberships($gym, 1, ['status' => Membership::STATUS_PENDING]);
        $this->memberships($gym, 1, ['status' => Membership::STATUS_AWAITING_RECEPTION_PAYMENT]);

        $stats = app(ReportingService::class)->getDashboardStats($gym->id);

        $this->assertSame(4, $stats['active_members']);
        $this->assertSame(4, $stats['active_members_last_week']);
        $this->assertEquals(0, $stats['active_members_change']);

        Carbon::setTestNow();
    }

    #[Test]
    public function a_membership_paused_this_week_still_shows_as_a_drop(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));
        Cache::flush();

        $gym = Gym::factory()->create();
        $this->memberships($gym, 4, ['status' => Membership::STATUS_ACTIVE]);
        $this->memberships($gym, 1, ['status' => Membership::STATUS_PAUSED, 'paused_at' => now()->subDays(2)]);

        $stats = app(ReportingService::class)->getDashboardStats($gym->id);

        $this->assertSame(4, $stats['active_members']);
        $this->assertSame(5, $stats['active_members_last_week']);
        $this->assertEquals(-20.0, $stats['active_members_change']);

        Carbon::setTestNow();
    }

    #[Test]
    public function memberships_that_ran_out_without_renewing_are_not_counted_as_active(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-09-22 12:00:00'));
        Cache::flush();

        $gym = Gym::factory()->create();
        $this->memberships($gym, 4, ['status' => Membership::STATUS_ACTIVE]);
        // Cash memberships whose month ended weeks ago. Nothing expires
        // them, so their status still says active.
        $this->memberships($gym, 2, [
            'status' => Membership::STATUS_ACTIVE,
            'auto_renew' => false,
            'end_date' => now()->subDays(30)->toDateString(),
        ]);

        $service = app(ReportingService::class);
        $stats = $service->getDashboardStats($gym->id);

        $this->assertSame(4, $stats['active_members']);
        $this->assertSame(4, $stats['active_members_last_week']);
        $this->assertEquals(0, $stats['active_members_change']);
        $this->assertSame(4, (int) collect($service->getMembershipBreakdown($gym->id))->sum('count'));

        Carbon::setTestNow();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function memberships(Gym $gym, int $count, array $attributes): void
    {
        for ($i = 0; $i < $count; $i++) {
            Membership::factory()->create(array_merge([
                'gym_id' => $gym->id,
                'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
                'created_at' => now()->subDays(60),
            ], $attributes));
        }
    }
}
