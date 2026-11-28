<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Services\ReportingService;
use App\Services\TenantContext;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * class_schedules.starts_at holds the gym's local wall-clock time, so the
 * dashboard's "classes today" window has to be the gym's local day too.
 */
class DashboardTodaysClassesTimezoneTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        TenantContext::applyGymTimezone('UTC');

        parent::tearDown();
    }

    #[Test]
    public function todays_classes_follow_the_gyms_own_day(): void
    {
        // 20:00 on 26 Sep in Sydney (UTC+10).
        Carbon::setTestNow(Carbon::parse('2026-09-26 10:00:00', 'UTC'));

        $gym = Gym::factory()->create(['timezone' => 'Australia/Sydney']);
        TenantContext::applyGymTimezone('Australia/Sydney');

        $class = GymClass::factory()->create(['gym_id' => $gym->id]);

        $make = fn (string $localStart) => ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => $localStart,
            'ends_at' => Carbon::parse($localStart)->addHour()->toDateTimeString(),
            'status' => 'scheduled',
        ]);

        $tonight = $make('2026-09-26 21:30:00');
        $thisMorning = $make('2026-09-26 06:00:00');
        $yesterdayEvening = $make('2026-09-25 18:00:00');
        $tomorrowMorning = $make('2026-09-27 06:00:00');

        $ids = app(ReportingService::class)
            ->getTodaysClasses($gym->id, 'Australia/Sydney')
            ->pluck('id')
            ->all();

        $this->assertEqualsCanonicalizing([$thisMorning->id, $tonight->id], $ids);
        $this->assertNotContains($yesterdayEvening->id, $ids);
        $this->assertNotContains($tomorrowMorning->id, $ids);
    }
}
