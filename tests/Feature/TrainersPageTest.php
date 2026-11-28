<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureGymFeatureEnabled;
use App\Http\Middleware\EnsureGymHasCurrentPlan;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Feedback;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\Concerns\ReadsTrainersPayload;
use Tests\TestCase;

class TrainersPageTest extends TestCase
{
    use RefreshDatabase, ReadsTrainersPayload;

    /** A Wednesday, so the visible week runs Mon 3rd to Sun 9th of August 2026. */
    private const NOW = '2026-08-05 10:00:00';

    private Gym $gym;

    private User $owner;

    private User $emma;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureGymHasCurrentPlan::class, EnsureGymFeatureEnabled::class]);
        $this->travelTo(Carbon::parse(self::NOW));

        $this->gym = Gym::factory()->create(['timezone' => 'Europe/London']);
        $this->owner = User::factory()->gymOwner()->create(['gym_id' => $this->gym->id]);
        $this->emma = $this->trainer('Emma', 'Wilson', ['trainer_specializations' => ['Yoga', 'Pilates']]);
    }

    #[Test]
    public function the_page_ships_each_trainer_with_their_week_and_the_metrics(): void
    {
        $yoga = $this->classType('Yoga Flow');
        $monday = $this->timetable($yoga, '2026-08-03 06:00:00', ['max_capacity' => 4]);
        $this->bookings($monday, 3);
        $this->timetable($yoga, '2026-08-05 18:00:00', ['max_capacity' => 10]);

        $response = $this->actingAs($this->owner)->get(route('classes.trainers'))->assertOk();
        $payload = $this->trainersPayload($response);
        $board = $payload['board'];

        $this->assertSame('Trainers', $payload['meta']['title']);
        $this->assertSame('2026-08-03', $board['week']['start']);
        $this->assertSame('2026-08-09', $board['week']['end']);
        $this->assertSame('Aug 3 – Aug 9, 2026', $board['week']['label']);

        $row = $this->trainerRow($board, 'Emma Wilson');
        $this->assertNotNull($row);
        $this->assertSame(['Yoga', 'Pilates'], $row['specialties']);
        $this->assertSame('active', $row['status']['key']);
        $this->assertSame(2, $row['stats']['this_week']);
        $this->assertSame(1, $row['stats']['today']);
        $this->assertSame(1, $row['stats']['upcoming']);
        $this->assertSame(3, $row['stats']['members']);
        // (3/4 + 0/10) / 2 sessions.
        $this->assertSame(38, $row['stats']['occupancy']);
        $this->assertSame('Yoga Flow', $row['next']['name']);
        $this->assertSame('Today 6:00 PM', $row['next']['when']);
        $this->assertSame(['Yoga Flow'], $row['classes']);

        $this->assertSame([1, 0, 1, 0, 0, 0, 0], array_column($row['week'], 'count'));
        $this->assertSame(
            [false, false, true, false, false, false, false],
            array_column($row['week'], 'is_today')
        );

        $this->assertSame(1, $this->trainerMetric($board, 'trainers')['value']);
        $this->assertSame('All active', $this->trainerMetric($board, 'trainers')['foot']);
        $this->assertSame(1, $this->trainerMetric($board, 'today')['value']);
        $this->assertSame(2, $this->trainerMetric($board, 'sessions')['value']);
        $this->assertSame('38%', $this->trainerMetric($board, 'occupancy')['value']);
        $this->assertSame('—', $this->trainerMetric($board, 'rating')['value']);
        $this->assertSame('No ratings yet', $this->trainerMetric($board, 'rating')['foot']);
    }

    #[Test]
    public function ratings_come_from_the_feedback_members_left_against_a_trainer(): void
    {
        foreach ([5, 4, 4] as $rating) {
            Feedback::factory()->create([
                'gym_id' => $this->gym->id,
                'trainer_id' => $this->emma->id,
                'rating' => $rating,
            ]);
        }

        // Feedback with no rating and feedback about the gym both stay out of it.
        Feedback::factory()->create([
            'gym_id' => $this->gym->id,
            'trainer_id' => $this->emma->id,
            'rating' => null,
        ]);
        Feedback::factory()->create(['gym_id' => $this->gym->id, 'trainer_id' => null, 'rating' => 1]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.trainers.data'))->assertOk()->json();
        $row = $this->trainerRow($board, 'Emma Wilson');

        $this->assertSame(4.3, $row['rating']['average']);
        $this->assertSame(3, $row['rating']['reviews']);
        $this->assertSame('4.3', $this->trainerMetric($board, 'rating')['value']);
        $this->assertSame('From 3 ratings', $this->trainerMetric($board, 'rating')['foot']);
    }

    #[Test]
    public function a_covered_session_counts_towards_the_trainer_standing_in(): void
    {
        $alex = $this->trainer('Alex', 'Morgan');

        $this->timetable($this->classType('HIIT Surge'), '2026-08-06 07:00:00', [
            'trainer_id' => $this->emma->id,
            'substitute_trainer_id' => $alex->id,
            'is_substitute' => true,
        ]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.trainers.data'))->assertOk()->json();

        $this->assertSame(0, $this->trainerRow($board, 'Emma Wilson')['stats']['this_week']);
        $this->assertSame(1, $this->trainerRow($board, 'Alex Morgan')['stats']['this_week']);
        $this->assertTrue($this->trainerRow($board, 'Alex Morgan')['next']['is_cover']);
    }

    #[Test]
    public function a_cancelled_session_is_left_out_of_the_figures(): void
    {
        $this->timetable($this->classType('Barbell Club'), '2026-08-06 12:00:00', [
            'status' => 'cancelled',
            'max_capacity' => 4,
        ]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.trainers.data'))->assertOk()->json();
        $row = $this->trainerRow($board, 'Emma Wilson');

        $this->assertSame(0, $row['stats']['this_week']);
        $this->assertNull($row['stats']['occupancy']);
        $this->assertNull($row['next']);
        $this->assertSame(0, $this->trainerMetric($board, 'sessions')['value']);
    }

    #[Test]
    public function the_filters_narrow_the_list_to_the_trainers_asked_for(): void
    {
        $alex = $this->trainer('Alex', 'Morgan', [
            'trainer_specializations' => ['Boxing'],
            'is_active' => false,
        ]);

        $boxing = $this->classType('Boxing Basics');
        $this->timetable($boxing, '2026-08-05 19:00:00', ['trainer_id' => $alex->id]);
        $this->timetable($this->classType('Yoga Flow'), '2026-08-07 09:00:00');

        $acting = $this->actingAs($this->owner);

        $active = $acting->getJson(route('classes.trainers.data', ['status' => 'active']))->assertOk()->json();
        $this->assertSame(['Emma Wilson'], array_column($active['trainers'], 'name'));
        $this->assertSame(2, $active['total']);

        $boxers = $acting->getJson(route('classes.trainers.data', ['specialty' => 'Boxing']))->assertOk()->json();
        $this->assertSame(['Alex Morgan'], array_column($boxers['trainers'], 'name'));

        $today = $acting->getJson(route('classes.trainers.data', ['availability' => 'teaching_today']))
            ->assertOk()
            ->json();
        $this->assertSame(['Alex Morgan'], array_column($today['trainers'], 'name'));

        $free = $acting->getJson(route('classes.trainers.data', ['availability' => 'free_today']))->assertOk()->json();
        $this->assertSame(['Emma Wilson'], array_column($free['trainers'], 'name'));

        $byClass = $acting->getJson(route('classes.trainers.data', ['class' => $boxing->id]))->assertOk()->json();
        $this->assertSame(['Alex Morgan'], array_column($byClass['trainers'], 'name'));

        $search = $acting->getJson(route('classes.trainers.data', ['search' => 'pilates']))->assertOk()->json();
        $this->assertSame(['Emma Wilson'], array_column($search['trainers'], 'name'));
    }

    #[Test]
    public function the_sort_dropdown_reorders_the_list(): void
    {
        $alex = $this->trainer('Alex', 'Morgan');
        $this->timetable($this->classType('Yoga Flow'), '2026-08-04 09:00:00');
        $this->timetable($this->classType('HIIT Surge'), '2026-08-06 07:00:00');
        $this->timetable($this->classType('Spin Sprint'), '2026-08-07 07:00:00', ['trainer_id' => $alex->id]);

        $acting = $this->actingAs($this->owner);

        $byName = $acting->getJson(route('classes.trainers.data'))->assertOk()->json();
        $this->assertSame(['Alex Morgan', 'Emma Wilson'], array_column($byName['trainers'], 'name'));

        $bySessions = $acting->getJson(route('classes.trainers.data', ['sort' => 'sessions']))->assertOk()->json();
        $this->assertSame(['Emma Wilson', 'Alex Morgan'], array_column($bySessions['trainers'], 'name'));

        $byNameDesc = $acting->getJson(route('classes.trainers.data', ['sort' => 'name_desc']))->assertOk()->json();
        $this->assertSame(['Emma Wilson', 'Alex Morgan'], array_column($byNameDesc['trainers'], 'name'));
    }

    #[Test]
    public function the_filter_options_only_list_what_this_gym_has_on_file(): void
    {
        $boxing = $this->classType('Boxing Basics');
        $this->timetable($boxing, '2026-08-05 19:00:00');
        $this->classType('Never Scheduled');

        $payload = $this->trainersPayload(
            $this->actingAs($this->owner)->get(route('classes.trainers'))->assertOk()
        );

        $this->assertSame(
            [['value' => 'Pilates', 'label' => 'Pilates'], ['value' => 'Yoga', 'label' => 'Yoga']],
            $payload['filterOptions']['specialties']
        );
        $this->assertSame(
            [['value' => (string) $boxing->id, 'label' => 'Boxing Basics']],
            $payload['filterOptions']['classes']
        );
    }

    #[Test]
    public function another_gyms_trainers_never_appear(): void
    {
        $other = Gym::factory()->create();
        User::factory()->trainer()->create([
            'gym_id' => $other->id,
            'first_name' => 'Rival',
            'last_name' => 'Coach',
            'approved_at' => now(),
        ]);

        $board = $this->actingAs($this->owner)->getJson(route('classes.trainers.data'))->assertOk()->json();

        $this->assertSame(['Emma Wilson'], array_column($board['trainers'], 'name'));
    }

    #[Test]
    public function staff_without_the_classes_permission_cannot_open_the_page(): void
    {
        $frontDesk = User::factory()->frontDesk()->create([
            'gym_id' => $this->gym->id,
            'approved_at' => now(),
        ]);

        $this->actingAs($frontDesk)->get(route('classes.trainers'))->assertForbidden();
        $this->actingAs($frontDesk)->getJson(route('classes.trainers.data'))->assertForbidden();
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function trainer(string $first, string $last, array $attributes = []): User
    {
        return User::factory()->trainer()->create(array_merge([
            'gym_id' => $this->gym->id,
            'first_name' => $first,
            'last_name' => $last,
            'approved_at' => now(),
        ], $attributes));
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
            'trainer_id' => $this->emma->id,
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
