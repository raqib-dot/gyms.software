<?php

namespace Tests\Feature;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

/**
 * GymClass soft-deletes, so removing a class type leaves its future schedules
 * behind with a null gymClass relation. ClassSchedule::hasWaitlistSpace()
 * dereferences that relation unconditionally, so surfacing waitlist state on the
 * kiosk class list would take the entire classes terminal down over one orphaned
 * row rather than simply omitting it.
 */
class KioskClassesOrphanedClassTypeTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function the_class_list_survives_a_schedule_whose_class_type_was_deleted(): void
    {
        $package = GymPackage::query()->create([
            'code' => 'pkg-'.strtolower(Str::random(8)),
            'name' => 'Classes package',
            'description' => 'Classes package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => ['kiosk' => true, 'classes' => true, 'kiosk_classes' => true],
            'limits' => [],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'subscription_status' => 'active',
            'trial_ends_at' => null,
        ]);

        $class = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'name' => 'Orphan HIIT',
        ]);

        ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $class->id,
            'starts_at' => now()->addDay(),
            'ends_at' => now()->addDay()->addHour(),
        ]);

        // The gym removes the class type; the schedule stays behind.
        $class->delete();
        $this->assertSoftDeleted('gym_classes', ['id' => $class->id]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CLASSES,
        ]);

        $this->withHeaders(['X-Kiosk-Secret' => (string) $link->secret()])
            ->get(route('kiosk.classes', ['token' => $link->token()]))
            ->assertOk()
            ->assertSee('data-kiosk-screen="classes"', false);
    }
}
