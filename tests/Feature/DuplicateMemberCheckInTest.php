<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class DuplicateMemberCheckInTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function signing_in_twice_creates_two_check_in_events_without_auto_checkout_and_occupancy_counts_once(): void
    {
        $gym = Gym::factory()->create();

        $owner = User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
        ]);

        $pin = '12345';
        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'pin_code' => $pin,
        ]);

        $plan = MembershipPlan::factory()->create([
            'gym_id' => $gym->id,
            'visit_limit_per_period' => null,
            'access_hours' => null,
            'has_24_7_access' => false,
        ]);

        $membership = Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
            'start_date' => now()->subDays(5)->toDateString(),
            'next_billing_date' => now()->addMonthNoOverflow()->toDateString(),
            'check_ins_this_period' => 0,
        ]);

        /** @var CheckInService $service */
        $service = app(CheckInService::class);

        $first = $service->checkInByPin($gym->id, $pin);
        $this->assertNull($first->checked_out_at);

        $second = $service->checkInByPin($gym->id, $pin);

        $this->assertNotSame($first->id, $second->id);
        $this->assertNull($second->checked_out_at);

        // Regression: a second sign-in must NOT auto-checkout the prior visit.
        $first->refresh();
        $this->assertNull($first->checked_out_at);

        // Both check-ins should be persisted as successful check-in rows.
        $this->assertSame(2, CheckIn::forGym($gym->id)
            ->successful()
            ->byMember($member->id)
            ->whereDate('checked_in_at', today())
            ->count());

        // But membership counters should only increment on the first "entry".
        $membership->refresh();
        $this->assertSame(1, (int) $membership->check_ins_this_period);

        // Occupancy should count distinct active members (not raw check-in rows).
        $this->actingAs($owner);
        $response = $this->getJson('/dashboard/occupancy');
        $response->assertStatus(200);
        $this->assertSame(1, $response->json('data.current_occupancy'));
    }
}
