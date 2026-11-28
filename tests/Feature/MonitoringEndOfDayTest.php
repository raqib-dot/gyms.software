<?php

namespace Tests\Feature;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Services\CheckInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * A 24-hour gym has members on the floor across midnight, so the calendar date
 * is the wrong place to start the board. End of day lets the manager draw that
 * line when the floor is actually clear, and it hides entries rather than
 * deleting them: reports, visit counts and entry photos still read every one.
 */
class MonitoringEndOfDayTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function it_will_not_run_while_members_are_still_listed_inside(): void
    {
        [, $owner, $visit] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day')
            ->assertStatus(422)
            ->assertJson(['success' => false, 'still_inside' => 1]);

        $this->assertNull($visit->fresh()->checked_out_at, 'Nothing should close without the manager confirming.');
    }

    #[Test]
    public function a_wrong_word_is_not_a_confirmation(): void
    {
        [, $owner, $visit] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'yes'])
            ->assertStatus(422);

        $this->assertNull($visit->fresh()->checked_out_at);
    }

    #[Test]
    public function a_confirmation_sent_as_a_list_is_not_a_confirmation(): void
    {
        [, $owner, $visit] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => ['confirm']])
            ->assertStatus(422)
            ->assertJson(['success' => false, 'still_inside' => 1]);

        $this->assertNull($visit->fresh()->checked_out_at);
    }

    #[Test]
    public function typing_confirm_closes_the_open_visits_and_marks_them_apart(): void
    {
        [, $owner, $visit] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'Confirm'])
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['visits_closed' => 1]]);

        $visit->refresh();

        $this->assertNotNull($visit->checked_out_at);
        // A departure nobody made must never read like one in the averages.
        $this->assertSame(CheckInService::CHECKOUT_SOURCE_END_OF_DAY, $visit->checkout_source);
    }

    #[Test]
    public function it_clears_the_board_without_deleting_a_single_entry(): void
    {
        [$gym, $owner] = $this->gymWithSomebodyInside();

        $rowsBefore = CheckIn::forGym($gym->id)->count();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'confirm'])
            ->assertOk();

        $data = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data');

        $this->assertSame([], $data['entries'], 'The board should read blank from the moment the day closed.');
        $this->assertSame(0, $data['stats']['check_ins_today']);
        $this->assertSame(0, $data['stats']['inside_now']);

        $this->assertSame($rowsBefore, CheckIn::forGym($gym->id)->count(), 'End of day must not delete anything.');
    }

    #[Test]
    public function entries_after_the_marker_come_back_onto_the_board(): void
    {
        [$gym, $owner] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'confirm'])
            ->assertOk();

        $this->travel(20)->minutes();

        $fresh = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now(),
        ]);

        $entries = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.entries');

        $this->assertCount(1, $entries);
        $this->assertSame((int) $fresh->id, $entries[0]['check_in_id']);
    }

    #[Test]
    public function a_marker_left_unrun_for_days_still_only_reaches_back_a_day(): void
    {
        [$gym, $owner] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'confirm'])
            ->assertOk();

        // Nobody presses the button again for a week.
        $this->travel(7)->days();

        $twoDaysAgo = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subDays(2),
            'checked_out_at' => now()->subDays(2)->addHour(),
        ]);

        $thisMorning = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => User::factory()->member()->create(['gym_id' => $gym->id])->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subHours(3),
        ]);

        $entries = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.entries');

        $ids = array_column($entries, 'check_in_id');

        $this->assertContains((int) $thisMorning->id, $ids);
        $this->assertNotContains((int) $twoDaysAgo->id, $ids, 'A stale marker must not drag days of entries onto the board.');
    }

    #[Test]
    public function it_runs_without_confirmation_when_the_roster_is_empty(): void
    {
        [, $owner, $visit] = $this->gymWithSomebodyInside();

        $visit->update(['checked_out_at' => now(), 'duration_minutes' => 5]);

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day')
            ->assertOk()
            ->assertJson(['success' => true, 'data' => ['visits_closed' => 0]]);
    }

    #[Test]
    public function the_marker_records_who_closed_the_day(): void
    {
        [, $owner] = $this->gymWithSomebodyInside();

        $this->actingAs($owner)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'confirm'])
            ->assertOk();

        $endOfDay = $this->actingAs($owner)
            ->getJson('/dashboard/monitoring/feed')
            ->assertOk()
            ->json('data.endOfDay');

        $this->assertNotNull($endOfDay['last_run_at']);
        $this->assertSame($owner->full_name, $endOfDay['last_run_by']);
    }

    #[Test]
    public function a_member_cannot_close_the_gym_day(): void
    {
        [$gym, , $visit] = $this->gymWithSomebodyInside();

        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $this->actingAs($member)
            ->postJson('/dashboard/monitoring/end-of-day', ['confirm' => 'confirm'])
            ->assertForbidden();

        $this->assertNull($visit->fresh()->checked_out_at);
    }

    /**
     * @return array{0: Gym, 1: User, 2: CheckIn}
     */
    private function gymWithSomebodyInside(): array
    {
        $gym = Gym::factory()->create();
        $owner = User::factory()->gymOwner()->create(['gym_id' => $gym->id]);
        $member = User::factory()->member()->create(['gym_id' => $gym->id]);

        $plan = MembershipPlan::factory()->create(['gym_id' => $gym->id]);

        Membership::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'membership_plan_id' => $plan->id,
            'status' => 'active',
        ]);

        $visit = CheckIn::factory()->create([
            'gym_id' => $gym->id,
            'user_id' => $member->id,
            'check_in_method' => 'pin',
            'checked_in_at' => now()->subHour(),
            'checked_out_at' => null,
        ]);

        return [$gym, $owner, $visit];
    }
}
