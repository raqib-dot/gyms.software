<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use App\Services\CheckInService;
use App\Services\ReportingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * The dashboard and the monitoring station take "inside now" from
 * ReportingService. Site visitors signed in without an email have no
 * user_id, so a plain distinct count on user_id left every one of them out,
 * while the monitoring roster and the kiosk counted them.
 */
class ReportingOccupancyCountsVisitorsTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function every_live_occupancy_figure_counts_each_visitor_and_each_member_once(): void
    {
        Cache::flush();

        $gym = Gym::factory()->create();
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        // One member who scanned twice because the barrier was slow.
        CheckIn::factory()->count(2)->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'checked_in_at' => now()->subMinutes(20),
        ]);

        // Two contractors with no account.
        foreach (['Pat Plumber', 'Eli Electrician'] as $name) {
            CheckIn::createGuestCheckIn($gym->id, $name, null, null, null, null, 'Acme Ltd', 'Work', 'contractor');
        }

        // Someone who already left does not count.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => now()->subHour(),
            'checked_out_at' => now()->subMinutes(5),
        ]);

        /** @var ReportingService $reporting */
        $reporting = app(ReportingService::class);

        $this->assertSame(3, $reporting->getCurrentOccupancy($gym->id)['current_occupancy']);
        $this->assertSame(3, $reporting->getLiveSnapshot($gym->id)['current_occupancy']);
        $this->assertSame(3, $reporting->getDashboardStats($gym->id)['current_occupancy']);
        $this->assertSame(3, $reporting->getCheckInStats($gym->id)['current_occupancy']);
    }

    #[Test]
    public function a_sign_in_that_went_through_counts_as_inside_everywhere_whatever_its_membership_flag(): void
    {
        Cache::flush();

        $gym = Gym::factory()->create();

        // A sign-in that went through (status success) but was flagged as
        // not valid, as CheckIn::createForUser does for an expired
        // membership. The person is in the building, so every "inside now"
        // figure counts them: the kiosk (CheckInService) used to leave them
        // out while the dashboard and the monitoring roster counted them.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => now()->subMinutes(10),
            'status' => 'success',
            'is_valid' => false,
            'validation_status' => 'expired_membership',
        ]);

        // A failed attempt is not somebody inside.
        CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'checked_in_at' => now()->subMinutes(5),
            'status' => 'failed',
            'failure_reason' => 'invalid_pin',
            'is_valid' => false,
        ]);

        $this->assertSame(1, app(ReportingService::class)->getCurrentOccupancy($gym->id)['current_occupancy']);
        $this->assertSame(1, app(CheckInService::class)->getCurrentOccupancy($gym->id)['current_count']);
        $this->assertSame(1, app(CheckInService::class)->countOnSite($gym->id));
    }
}
