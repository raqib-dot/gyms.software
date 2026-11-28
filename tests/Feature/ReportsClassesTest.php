<?php

namespace Tests\Feature;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class ReportsClassesTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function classes_page_renders_the_react_payload(): void
    {
        $this->withoutVite();

        $owner = $this->makeOwner();
        $trainer = User::factory()->create(['gym_id' => $owner->gym_id, 'role' => 'trainer']);
        $member = User::factory()->member()->create(['gym_id' => $owner->gym_id]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'HIIT Surge',
            'category' => 'hiit',
            'max_capacity' => 10,
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_id' => $owner->gym_id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'starts_at' => now()->startOfDay()->addHours(10),
            'ends_at' => now()->startOfDay()->addHours(11),
            'max_capacity' => 10,
            'status' => 'completed',
        ]);

        $this->makeBooking($schedule, $member, 'attended');
        $this->makeBooking($schedule, User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'attended');
        $this->makeBooking($schedule, User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'no_show');
        $this->makeBooking($schedule, User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'cancelled');

        $response = $this->actingAs($owner)->get('/reports/classes');

        $response->assertStatus(200)
            ->assertViewHas('classPayload')
            ->assertSee('classes-report-root', false);

        $payload = $response->viewData('classPayload');

        $this->assertSame('Classes Report', $payload['meta']['title']);
        $this->assertCount(6, $payload['kpis']);

        $kpis = collect($payload['kpis']);
        $this->assertSame(4, $kpis->firstWhere('key', 'total')['value']);
        $this->assertSame(2, $kpis->firstWhere('key', 'attended')['value']);
        $this->assertSame(1, $kpis->firstWhere('key', 'no_shows')['value']);
        $this->assertSame(1, $kpis->firstWhere('key', 'cancellations')['value']);
        // 2 attended of 4 bookings.
        $this->assertSame(50.0, $kpis->firstWhere('key', 'attendance_rate')['value']);
        // booked_count 2 of 10 spots.
        $this->assertSame(20.0, $kpis->firstWhere('key', 'fill_rate')['value']);

        $this->assertSame('HIIT Surge', $payload['popular_classes'][0]['name']);
        $this->assertSame(4, $payload['popular_classes'][0]['bookings']);
        $this->assertSame('HIIT Surge', $payload['class_table'][0]['name']);
        $this->assertSame(1, $payload['class_table'][0]['no_shows']);
        // 2 attended of 3 decided (attended + no-show).
        $this->assertSame(66.7, $payload['class_table'][0]['attendance_rate']);

        $this->assertCount(1, $payload['instructors']);
        $this->assertSame(4, $payload['instructors'][0]['bookings']);

        $this->assertNotEmpty($payload['status_donut']['items']);
        $this->assertSame(4, $payload['status_donut']['total']);
        $this->assertCount(7, $payload['heatmap']['days']);
    }

    #[Test]
    public function data_endpoint_honours_the_category_filter(): void
    {
        $owner = $this->makeOwner();

        $hiit = GymClass::factory()->create(['gym_id' => $owner->gym_id, 'category' => 'hiit']);
        $yoga = GymClass::factory()->create(['gym_id' => $owner->gym_id, 'category' => 'yoga']);

        foreach ([[$hiit, 2], [$yoga, 1]] as [$gymClass, $count]) {
            $schedule = ClassSchedule::factory()->create([
                'gym_id' => $owner->gym_id,
                'gym_class_id' => $gymClass->id,
                'starts_at' => now()->startOfDay()->addHours(12),
                'ends_at' => now()->startOfDay()->addHours(13),
                'status' => 'completed',
            ]);
            for ($i = 0; $i < $count; $i++) {
                $this->makeBooking($schedule, User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'attended');
            }
        }

        $all = $this->actingAs($owner)->getJson('/reports/classes/data?preset=7d');

        $all->assertStatus(200)->assertJsonPath('filters.preset', '7d');
        $this->assertCount(7, $all->json('over_time.points'));
        $this->assertSame(3, collect($all->json('kpis'))->firstWhere('key', 'total')['value']);

        $filtered = $this->actingAs($owner)->getJson('/reports/classes/data?preset=7d&category=hiit');

        $filtered->assertStatus(200)->assertJsonPath('filters.category', 'hiit');
        $this->assertSame(2, collect($filtered->json('kpis'))->firstWhere('key', 'total')['value']);
        $this->assertCount(1, $filtered->json('class_table'));

        // An unknown category is dropped rather than trusted.
        $bogus = $this->actingAs($owner)->getJson('/reports/classes/data?preset=7d&category=nope');
        $bogus->assertStatus(200)->assertJsonPath('filters.category', null);
    }

    #[Test]
    public function cancelled_sessions_are_left_out_of_fill_figures(): void
    {
        $owner = $this->makeOwner();

        $gymClass = GymClass::factory()->create(['gym_id' => $owner->gym_id, 'max_capacity' => 10]);

        ClassSchedule::factory()->create([
            'gym_id' => $owner->gym_id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->startOfDay()->addHours(9),
            'ends_at' => now()->startOfDay()->addHours(10),
            'max_capacity' => 10,
            'booked_count' => 5,
            'status' => 'completed',
        ]);
        ClassSchedule::factory()->create([
            'gym_id' => $owner->gym_id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->startOfDay()->addHours(11),
            'ends_at' => now()->startOfDay()->addHours(12),
            'max_capacity' => 10,
            'booked_count' => 10,
            'status' => 'cancelled',
        ]);

        $response = $this->actingAs($owner)->getJson('/reports/classes/data?preset=7d');

        // 5 of 10 — the cancelled session's full house never counts.
        $this->assertEquals(50.0, collect($response->json('kpis'))->firstWhere('key', 'fill_rate')['value']);
    }

    #[Test]
    public function exporting_the_classes_csv_logs_the_export(): void
    {
        $owner = $this->makeOwner();

        $response = $this->actingAs($owner)->get('/reports/export/classes?format=csv&preset=7d');

        $response->assertStatus(200);
        $this->assertStringContainsString('text/csv', (string) $response->headers->get('Content-Type'));

        $this->assertDatabaseHas('gym_report_exports', [
            'gym_id' => $owner->gym_id,
            'user_id' => $owner->id,
            'report_type' => 'classes',
            'format' => 'csv',
        ]);
    }

    #[Test]
    public function the_classes_csv_holds_only_the_bookings_the_filters_show(): void
    {
        $owner = $this->makeOwner();
        $coachA = User::factory()->create(['gym_id' => $owner->gym_id, 'role' => 'gym_trainer']);
        $coachB = User::factory()->create(['gym_id' => $owner->gym_id, 'role' => 'gym_trainer']);

        $hiit = GymClass::factory()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'HIIT Surge',
            'category' => 'hiit',
            'location' => 'Studio 1',
        ]);
        $yoga = GymClass::factory()->create([
            'gym_id' => $owner->gym_id,
            'name' => 'Slow Flow',
            'category' => 'yoga',
            'location' => 'Studio 1',
        ]);

        $session = fn (GymClass $class, User $coach, int $hour, ?string $location = null) => ClassSchedule::factory()->create([
            'gym_id' => $owner->gym_id,
            'gym_class_id' => $class->id,
            'trainer_id' => $coach->id,
            'starts_at' => now()->startOfDay()->addHours($hour),
            'ends_at' => now()->startOfDay()->addHours($hour + 1),
            'location' => $location,
        ]);

        $this->makeBooking($session($hiit, $coachA, 7), User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'attended');
        $this->makeBooking($session($yoga, $coachA, 9), User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'attended');
        // Moved to the park for the day: the session's place wins over the class's.
        $this->makeBooking($session($yoga, $coachB, 11, 'Park'), User::factory()->member()->create(['gym_id' => $owner->gym_id]), 'attended');

        $classNames = function (string $filters) use ($owner): array {
            $response = $this->actingAs($owner)->get('/reports/export/classes?format=csv&preset=7d'.$filters);
            $response->assertStatus(200);

            $rows = array_map('str_getcsv', array_values(array_filter(explode("\n", (string) $response->streamedContent()))));
            array_shift($rows);
            $names = array_column($rows, 1);
            sort($names);

            return $names;
        };

        $this->assertSame(['HIIT Surge', 'Slow Flow', 'Slow Flow'], $classNames(''));
        $this->assertSame(['HIIT Surge'], $classNames('&category=hiit'));
        $this->assertSame(['HIIT Surge', 'Slow Flow'], $classNames('&instructor='.$coachA->id));
        $this->assertSame(['Slow Flow'], $classNames('&location=Park'));
        $this->assertSame(['HIIT Surge', 'Slow Flow'], $classNames('&location='.urlencode('Studio 1')));
    }

    private function makeOwner(): User
    {
        $package = GymPackage::query()->create([
            'code' => 'reports-classes-'.uniqid(),
            'name' => 'Reports Package',
            'description' => 'Reports-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'reports_enabled' => true,
                'classes_enabled' => true,
            ],
            'limits' => [],
        ]);

        $gym = Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);

        return User::factory()->gymOwner()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);
    }

    private function makeBooking(ClassSchedule $schedule, User $member, string $status): ClassBooking
    {
        return ClassBooking::factory()->create([
            'gym_id' => $schedule->gym_id,
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => $status,
            'booked_at' => now()->startOfDay()->addHours(8),
            'confirmed_at' => $status === 'waitlisted' ? null : now()->startOfDay()->addHours(8),
            'cancelled_at' => $status === 'cancelled' ? now()->startOfDay()->addHours(9) : null,
        ]);
    }
}
