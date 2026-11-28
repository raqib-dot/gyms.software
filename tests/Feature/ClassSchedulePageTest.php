<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymFeatureEnabled;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsSchedulePayload;
use Tests\TestCase;

class ClassSchedulePageTest extends TestCase
{
    use RefreshDatabase, ReadsSchedulePayload;

    /** A Wednesday, so the visible week runs Mon 3rd to Sun 9th of August 2026. */
    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    private User $trainer;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class, EnsureGymFeatureEnabled::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        $this->gym = Gym::factory()->create(['timezone' => 'Europe/London']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
        $this->trainer = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Emma',
            'last_name' => 'Wilson',
            'approved_at' => now(),
        ]);
    }

    #[Test]
    public function the_page_ships_the_week_its_sessions_and_the_figures(): void
    {
        $yoga = $this->classType('Yoga Flow', ['color' => '#22c55e']);
        $session = $this->timetable($yoga, '2026-08-03 06:00:00', [
            'location' => 'Studio A',
            'max_capacity' => 4,
        ]);
        $this->bookings($session, 3);

        $response = $this->actingAs($this->owner)->get(route('classes.schedule'))->assertOk();
        $payload = $this->schedulePayload($response);
        $board = $payload['board'];

        $this->assertSame('Class Schedule', $payload['meta']['title']);
        $this->assertSame('week', $board['range']['view']);
        $this->assertSame('2026-08-03', $board['range']['start']);
        $this->assertSame('2026-08-09', $board['range']['end']);
        $this->assertSame('Aug 3 – Aug 9, 2026', $board['range']['label']);
        $this->assertTrue($board['range']['is_current']);
        $this->assertCount(7, $board['days']);

        // The grid opens at 6 AM and runs to 9 PM unless something falls outside.
        $this->assertSame('06:00', $board['timeRows'][0]['id']);
        $this->assertSame('6 AM', $board['timeRows'][0]['label']);
        $this->assertSame('21:00', end($board['timeRows'])['id']);

        $row = $this->scheduleSession($board, 'Yoga Flow');
        $this->assertNotNull($row);
        $this->assertSame('2026-08-03', $row['date']);
        $this->assertSame('06:00', $row['time_row']);
        $this->assertSame('6:00 AM – 7:00 AM', $row['time_label']);
        $this->assertSame('Emma', $row['trainer_short']);
        $this->assertSame('Studio A', $row['location']);
        $this->assertSame(3, $row['booked']);
        $this->assertSame(4, $row['capacity']);
        $this->assertSame(75, $row['occupancy']);
        $this->assertNull($row['flag']);
        $this->assertSame('#22c55e', $row['color']);

        $this->assertSame(3, $this->scheduleMetric($board, 'bookings')['value']);
        $this->assertSame('75%', $this->scheduleMetric($board, 'occupancy')['value']);
        $this->assertSame(1, $this->scheduleMetric($board, 'sessions')['value']);
        $this->assertSame('Across 1 studio', $this->scheduleMetric($board, 'sessions')['foot']);
        $this->assertSame(0, $this->scheduleMetric($board, 'waitlist')['value']);
        $this->assertSame('This week', $this->scheduleMetric($board, 'bookings')['window']);

        $this->assertSame(
            [['id' => $yoga->id, 'label' => 'Yoga Flow', 'color' => '#22c55e', 'sessions' => 1]],
            $board['legend']
        );
    }

    #[Test]
    public function the_sparkline_carries_one_point_for_each_day_of_the_week(): void
    {
        $this->bookings($this->timetable($this->classType('Yoga Flow'), '2026-08-03 06:00:00'), 2);
        $this->bookings($this->timetable($this->classType('HIIT Surge'), '2026-08-06 18:00:00'), 5);

        $board = $this->actingAs($this->owner)->getJson(route('classes.schedule.data'))->assertOk()->json();
        $series = $this->scheduleMetric($board, 'bookings')['series'];

        $this->assertCount(7, $series);
        $this->assertSame('2026-08-03', $series[0]['date']);
        $this->assertSame([2, 0, 0, 5, 0, 0, 0], array_column($series, 'value'));
    }

    #[Test]
    public function a_full_session_and_a_nearly_full_one_are_flagged(): void
    {
        $full = $this->timetable($this->classType('Barbell Club'), '2026-08-04 08:00:00', ['max_capacity' => 2]);
        $this->bookings($full, 2);

        $busy = $this->timetable($this->classType('Spin Sprint'), '2026-08-04 09:00:00', ['max_capacity' => 10]);
        $this->bookings($busy, 8);

        $board = $this->actingAs($this->owner)->getJson(route('classes.schedule.data'))->assertOk()->json();

        $this->assertSame('full', $this->scheduleSession($board, 'Barbell Club')['flag']);
        $this->assertSame('nearly_full', $this->scheduleSession($board, 'Spin Sprint')['flag']);
    }

    #[Test]
    public function a_cancelled_session_stays_on_the_grid_but_out_of_the_figures(): void
    {
        $this->timetable($this->classType('Open Mat'), '2026-08-06 12:00:00', [
            'status' => 'cancelled',
            'max_capacity' => 4,
        ]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.schedule.data'))->assertOk()->json();
        $row = $this->scheduleSession($board, 'Open Mat');

        $this->assertTrue($row['is_cancelled']);
        $this->assertSame('cancelled', $row['flag']);
        $this->assertSame(0, $this->scheduleMetric($board, 'sessions')['value']);
        $this->assertSame('—', $this->scheduleMetric($board, 'occupancy')['value']);
        $this->assertSame([], $board['trainerWorkload']);
    }

    #[Test]
    public function the_day_view_narrows_the_grid_to_one_column(): void
    {
        $this->timetable($this->classType('Yoga Flow'), '2026-08-05 09:00:00');
        $this->timetable($this->classType('HIIT Surge'), '2026-08-06 18:00:00');

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.schedule.data', ['view' => 'day', 'date' => '2026-08-05']))
            ->assertOk()
            ->json();

        $this->assertSame('day', $board['range']['view']);
        $this->assertSame('Wednesday, Aug 5, 2026', $board['range']['label']);
        $this->assertSame('2026-08-04', $board['range']['previous']);
        $this->assertSame('2026-08-06', $board['range']['next']);
        $this->assertCount(1, $board['days']);
        $this->assertSame(['Yoga Flow'], array_column($board['sessions'], 'name'));
        $this->assertSame('This day', $this->scheduleMetric($board, 'bookings')['window']);
    }

    #[Test]
    public function the_month_view_draws_the_surrounding_days_but_leaves_them_out_of_the_figures(): void
    {
        // Saturday 1 August 2026 falls in the grid row that starts on 27 July.
        $this->timetable($this->classType('Yoga Flow'), '2026-07-28 09:00:00');
        $this->timetable($this->classType('HIIT Surge'), '2026-08-04 18:00:00');

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.schedule.data', ['view' => 'month', 'date' => '2026-08-05']))
            ->assertOk()
            ->json();

        $this->assertSame('August 2026', $board['range']['label']);
        $this->assertSame('2026-07-01', $board['range']['previous']);
        $this->assertSame('2026-09-01', $board['range']['next']);
        $this->assertSame([], $board['timeRows']);
        $this->assertSame(0, count($board['days']) % 7);
        $this->assertTrue($board['days'][0]['is_outside']);

        // Both sessions are drawn; only the August one reaches the figures.
        $this->assertCount(2, $board['sessions']);
        $this->assertFalse($this->scheduleSession($board, 'Yoga Flow')['in_range']);
        $this->assertTrue($this->scheduleSession($board, 'HIIT Surge')['in_range']);
        $this->assertSame(1, $this->scheduleMetric($board, 'sessions')['value']);
        $this->assertSame('This month', $this->scheduleMetric($board, 'sessions')['window']);
    }

    #[Test]
    public function the_filters_narrow_the_grid(): void
    {
        $cover = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Alex',
            'last_name' => 'Morgan',
            'approved_at' => now(),
        ]);

        $hiit = $this->classType('HIIT Surge');
        $this->timetable($this->classType('Yoga Flow'), '2026-08-03 06:00:00', ['location' => 'Studio A']);
        $this->timetable($hiit, '2026-08-04 18:00:00', ['trainer_id' => $cover->id, 'location' => 'Studio B']);

        $acting = $this->actingAs($this->owner);

        $byTrainer = $acting->getJson(route('classes.schedule.data', ['trainer' => $cover->id]))->assertOk()->json();
        $this->assertSame(['HIIT Surge'], array_column($byTrainer['sessions'], 'name'));

        $byClass = $acting->getJson(route('classes.schedule.data', ['class' => $hiit->id]))->assertOk()->json();
        $this->assertSame(['HIIT Surge'], array_column($byClass['sessions'], 'name'));

        $byStudio = $acting->getJson(route('classes.schedule.data', ['location' => 'Studio A']))->assertOk()->json();
        $this->assertSame(['Yoga Flow'], array_column($byStudio['sessions'], 'name'));

        $byName = $acting->getJson(route('classes.schedule.data', ['search' => 'Morgan']))->assertOk()->json();
        $this->assertSame(['HIIT Surge'], array_column($byName['sessions'], 'name'));
    }

    #[Test]
    public function the_panels_read_todays_classes_the_waitlist_and_the_trainer_split(): void
    {
        $cover = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Alex',
            'last_name' => 'Morgan',
            'approved_at' => now(),
        ]);

        $today = $this->timetable($this->classType('Yoga Flow'), '2026-08-05 18:00:00', ['max_capacity' => 4]);
        $this->bookings($today, 2);
        $this->bookings($today, 3, 'waitlisted');

        $this->timetable($this->classType('HIIT Surge'), '2026-08-07 07:00:00', ['trainer_id' => $cover->id]);
        $this->timetable($this->classType('Open Mat'), '2026-08-08 07:00:00', ['trainer_id' => null]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.schedule.data'))->assertOk()->json();

        $this->assertSame('Wednesday, Aug 5', $board['todaysClasses']['date_label']);
        $this->assertSame(1, $board['todaysClasses']['total']);
        $this->assertSame('Yoga Flow', $board['todaysClasses']['rows'][0]['name']);
        $this->assertSame(50, $board['todaysClasses']['rows'][0]['occupancy']);

        $this->assertCount(1, $board['waitlist']);
        $this->assertSame('Yoga Flow', $board['waitlist'][0]['name']);
        $this->assertSame(3, $board['waitlist'][0]['waiting']);
        $this->assertSame(3, $this->scheduleMetric($board, 'waitlist')['value']);

        $this->assertSame('Yoga Flow', $board['topClasses'][0]['name']);
        $this->assertSame(50, $board['topClasses'][0]['occupancy']);

        $workload = collect($board['trainerWorkload'])->keyBy('name');
        $this->assertSame(1, $workload['Emma Wilson']['sessions']);
        $this->assertSame(1, $workload['Alex Morgan']['sessions']);
        $this->assertTrue($workload['No trainer assigned']['unassigned']);
        $this->assertEqualsWithDelta(100, $workload['Emma Wilson']['share'], 0.01);
    }

    #[Test]
    public function the_legacy_week_link_still_lands_on_the_right_week(): void
    {
        $this->timetable($this->classType('Open Mat'), '2026-08-11 19:00:00');

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.schedule.data', ['week' => '2026-08-10']))
            ->assertOk()
            ->json();

        $this->assertSame('2026-08-10', $board['range']['start']);
        $this->assertFalse($board['range']['is_current']);
        $this->assertSame(['Open Mat'], array_column($board['sessions'], 'name'));
    }

    #[Test]
    public function another_gyms_timetable_never_appears(): void
    {
        $other = Gym::factory()->create();
        $otherClass = GymClass::factory()->create(['gym_id' => $other->id, 'name' => 'Rival Spin']);
        ClassSchedule::factory()->create([
            'gym_id' => $other->id,
            'gym_class_id' => $otherClass->id,
            'starts_at' => Carbon::parse('2026-08-05 07:00:00'),
            'ends_at' => Carbon::parse('2026-08-05 08:00:00'),
        ]);

        $this->timetable($this->classType('Yoga Flow'), '2026-08-05 07:00:00');

        $board = $this->actingAs($this->owner)->getJson(route('classes.schedule.data'))->assertOk()->json();

        $this->assertSame(['Yoga Flow'], array_column($board['sessions'], 'name'));
    }

    #[Test]
    public function staff_without_the_classes_permission_cannot_open_the_page(): void
    {
        $frontDesk = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($frontDesk)->get(route('classes.schedule'))->assertForbidden();
        $this->actingAs($frontDesk)->getJson(route('classes.schedule.data'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function classType(string $name, array $attributes = []): GymClass
    {
        return GymClass::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'name' => $name,
            'is_active' => true,
        ], $attributes));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function timetable(GymClass $class, string $startsAt, array $attributes = []): ClassSchedule
    {
        $start = Carbon::parse($startsAt);

        return ClassSchedule::factory()->create(array_merge([
            'gym_id' => $this->gym->id,
            'gym_class_id' => $class->id,
            'trainer_id' => $this->trainer->id,
            'starts_at' => $start,
            'ends_at' => $start->copy()->addHour(),
            'location' => null,
        ], $attributes));
    }

    private function bookings(ClassSchedule $schedule, int $count, string $status = 'confirmed'): void
    {
        for ($index = 0; $index < $count; $index++) {
            ClassBooking::factory()->create([
                'gym_id' => $this->gym->id,
                'class_schedule_id' => $schedule->id,
                'user_id' => User::factory()->member()->create(['gym_id' => $this->gym->id])->id,
                'status' => $status,
            ]);
        }
    }
}
