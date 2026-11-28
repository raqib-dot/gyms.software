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
use Tests\Concerns\ReadsClassesPayload;
use Tests\TestCase;

class ClassesIndexPageTest extends TestCase
{
    use RefreshDatabase, ReadsClassesPayload;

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
        ]);
    }

    #[Test]
    public function the_page_ships_the_week_its_sessions_and_the_metrics(): void
    {
        $yoga = $this->classType('Yoga Flow', ['category' => 'yoga', 'color' => '#22c55e']);
        $session = $this->timetable($yoga, '2026-08-03 06:00:00', [
            'location' => 'Studio A',
            'max_capacity' => 4,
            'trainer_id' => $this->trainer->id,
        ]);
        $this->bookings($session, 3);

        $response = $this->actingAs($this->owner)->get(route('classes.index'))->assertOk();
        $payload = $this->classesPayload($response);
        $board = $payload['board'];

        $this->assertSame('Classes', $payload['meta']['title']);
        $this->assertSame('2026-08-03', $board['week']['start']);
        $this->assertSame('2026-08-09', $board['week']['end']);
        $this->assertSame('Aug 3 – Aug 9, 2026', $board['week']['label']);
        $this->assertTrue($board['week']['is_current']);
        $this->assertCount(7, $board['days']);
        $this->assertSame([['id' => '06:00', 'label' => '6:00 AM']], $board['timeRows']);

        $row = $this->sessionRow($board, 'Yoga Flow');
        $this->assertNotNull($row);
        $this->assertSame('2026-08-03', $row['date']);
        $this->assertSame('6:00 AM', $row['start_label']);
        $this->assertSame('Emma Wilson', $row['trainer']);
        $this->assertSame('Studio A', $row['location']);
        $this->assertSame(3, $row['booked']);
        $this->assertSame(4, $row['capacity']);
        $this->assertSame(75, $row['occupancy']);
        $this->assertSame('good', $row['band']);
        $this->assertSame('#22c55e', $row['color']);

        $this->assertSame(1, $this->metricRow($board, 'classes')['value']);
        $this->assertSame(1, $this->metricRow($board, 'sessions')['value']);
        $this->assertSame('Across 1 studio', $this->metricRow($board, 'sessions')['foot']);
        $this->assertSame(3, $this->metricRow($board, 'bookings')['value']);
        $this->assertSame('75%', $this->metricRow($board, 'occupancy')['value']);

        $this->assertSame(75, $board['utilisation']['average']);
        $this->assertSame(1, $board['utilisation']['measured']);
        $this->assertSame('Yoga Flow', $board['topClasses'][0]['name']);
        $this->assertSame(75, $board['topClasses'][0]['occupancy']);
        $this->assertSame([['key' => 'yoga', 'label' => 'Yoga', 'color' => '#22c55e', 'sessions' => 1]], $board['legend']);
    }

    #[Test]
    public function the_filter_options_only_list_what_this_gym_has_on_file(): void
    {
        $this->timetable(
            $this->classType('Pilates Core', ['category' => 'pilates']),
            '2026-08-04 09:00:00',
            ['location' => 'Studio B', 'trainer_id' => $this->trainer->id],
        );

        $payload = $this->classesPayload(
            $this->actingAs($this->owner)->get(route('classes.index'))->assertOk()
        );

        $this->assertSame([['value' => 'pilates', 'label' => 'Pilates']], $payload['filterOptions']['categories']);
        $this->assertSame([['value' => 'Studio B', 'label' => 'Studio B']], $payload['filterOptions']['locations']);
        $this->assertSame(
            [['value' => (string) $this->trainer->id, 'label' => 'Emma Wilson']],
            $payload['filterOptions']['trainers']
        );
    }

    #[Test]
    public function the_data_route_narrows_the_board_to_one_trainer(): void
    {
        $cover = User::factory()->trainer()->create([
            'gym_id' => $this->gym->id,
            'first_name' => 'Alex',
            'last_name' => 'Morgan',
        ]);

        $this->timetable($this->classType('Yoga Flow'), '2026-08-03 06:00:00', ['trainer_id' => $this->trainer->id]);
        $this->timetable($this->classType('HIIT Surge'), '2026-08-04 18:00:00', ['trainer_id' => $cover->id]);

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.data', ['trainer' => $cover->id]))
            ->assertOk()
            ->json();

        $this->assertCount(1, $board['sessions']);
        $this->assertSame('HIIT Surge', $board['sessions'][0]['name']);
        $this->assertSame($cover->id, $board['filters']['trainer']);
    }

    #[Test]
    public function the_week_arrows_move_the_board_to_another_week(): void
    {
        $this->timetable($this->classType('Yoga Flow'), '2026-08-03 06:00:00');
        $this->timetable($this->classType('Open Mat'), '2026-08-11 19:00:00');

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.data', ['week' => '2026-08-10']))
            ->assertOk()
            ->json();

        $this->assertSame('2026-08-10', $board['week']['start']);
        $this->assertFalse($board['week']['is_current']);
        $this->assertCount(1, $board['sessions']);
        $this->assertSame('Open Mat', $board['sessions'][0]['name']);
    }

    #[Test]
    public function a_cancelled_session_is_flagged_and_left_out_of_the_figures(): void
    {
        $this->timetable($this->classType('Barbell Club'), '2026-08-06 12:00:00', [
            'status' => 'cancelled',
            'max_capacity' => 4,
        ]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.data'))->assertOk()->json();

        $this->assertTrue($board['sessions'][0]['is_cancelled']);
        $this->assertSame('Cancelled', $board['sessions'][0]['status_label']);
        $this->assertSame(0, $this->metricRow($board, 'sessions')['value']);
        $this->assertSame('—', $this->metricRow($board, 'occupancy')['value']);
        $this->assertSame(0, $board['utilisation']['measured']);
    }

    #[Test]
    public function the_waitlist_panel_counts_people_waiting_on_upcoming_sessions(): void
    {
        $session = $this->timetable($this->classType('Pilates Core'), '2026-08-07 10:00:00', [
            'max_capacity' => 2,
            'trainer_id' => $this->trainer->id,
        ]);
        $this->bookings($session, 2);
        $this->bookings($session, 3, 'waitlisted');

        $board = $this->actingAs($this->owner)->getJson(route('classes.data'))->assertOk()->json();

        $this->assertCount(1, $board['waitlist']);
        $this->assertSame('Pilates Core', $board['waitlist'][0]['name']);
        $this->assertSame(3, $board['waitlist'][0]['waiting']);
        $this->assertSame('Emma Wilson', $board['waitlist'][0]['trainer']);
        $this->assertSame(2, $board['sessions'][0]['booked']);
        $this->assertSame(3, $board['sessions'][0]['waitlist']);
    }

    #[Test]
    public function the_table_view_lists_the_class_types_behind_the_timetable(): void
    {
        $this->classType('Yoga Flow', ['is_active' => true, 'max_capacity' => 20]);
        $this->classType('Retired Bootcamp', ['is_active' => false]);

        $board = $this->actingAs($this->owner)
            ->getJson(route('classes.data', ['view' => 'table', 'table' => 'types']))
            ->assertOk()
            ->json();

        $this->assertSame('table', $board['filters']['view']);
        $this->assertSame('types', $board['filters']['table']);
        $this->assertSame(['Yoga Flow', 'Retired Bootcamp'], array_column($board['classTypes'], 'name'));
        $this->assertTrue($board['classTypes'][0]['is_active']);
        $this->assertSame(20, $board['classTypes'][0]['capacity']);
        $this->assertFalse($board['classTypes'][1]['is_active']);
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

        $board = $this->actingAs($this->owner)->getJson(route('classes.data'))->assertOk()->json();

        $this->assertSame(['Yoga Flow'], array_column($board['sessions'], 'name'));
        $this->assertSame(1, $this->metricRow($board, 'classes')['value']);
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
