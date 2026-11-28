<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TrainerClassSchedulingTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function trainer_can_view_schedule_calendar_and_open_schedule_form(): void
    {
        $gym = $this->createGymWithClassesPackage();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($trainer);

        $this->get(route('classes.schedule'))->assertStatus(200);
        $this->get(route('classes.create-schedule'))->assertStatus(200);
    }

    #[Test]
    public function trainer_can_schedule_a_class(): void
    {
        $gym = $this->createGymWithClassesPackage();

        $trainer = User::factory()->trainer()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
            'is_active' => true,
        ]);

        $startTime = now()->addDays(2)->setTime(10, 0);

        $this->actingAs($trainer);

        $response = $this->post(route('classes.store-schedule'), [
            'gym_class_id' => $gymClass->id,
            'start_time' => $startTime->toDateTimeString(),
            'duration_minutes' => 60,
            'capacity' => 20,
            'location' => 'Studio A',
            'notes' => 'Test session',
        ]);

        $response->assertRedirect()->assertSessionHas('success');

        $this->assertDatabaseHas('class_schedules', [
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'trainer_id' => $trainer->id,
            'duration_minutes' => 60,
            'max_capacity' => 20,
            'location' => 'Studio A',
            'status' => 'scheduled',
        ]);
    }

    #[Test]
    public function member_cannot_access_staff_schedule_calendar(): void
    {
        $gym = $this->createGymWithClassesPackage();

        $member = User::factory()->member()->create([
            'gym_id' => $gym->id,
            'approved_at' => now(),
            'is_active' => true,
        ]);

        $this->actingAs($member);

        // Members hitting staff-portal GET routes are redirected to the member
        // portal by the staff.portal middleware instead of receiving a 403.
        $this->get(route('classes.schedule'))->assertRedirect(route('member.dashboard'));
        $this->get(route('classes.create-schedule'))->assertRedirect(route('member.dashboard'));
    }

    private function createGymWithClassesPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'trainer-classes-' . uniqid(),
            'name' => 'Trainer Classes',
            'description' => 'Classes-enabled package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
            ],
            'limits' => [],
        ]);

        return Gym::factory()->subscribed()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'package_assignment' => [
                    'gym_package_id' => $package->id,
                    'effective_package_id' => $package->id,
                ],
            ],
        ]);
    }
}
