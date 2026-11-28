<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Models\User;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\ClassSchedule;
use App\Models\ClassBooking;
use App\Models\GymPackage;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ClassBookingBasicTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function user_can_book_member_into_class()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_class_id' => $gymClass->id,
            'max_capacity' => 10,
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.store'), [
            'schedule_id' => $schedule->id,
            'user_id' => $member->id,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
        ]);
    }

    #[Test]
    public function booking_fails_when_class_is_full()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_class_id' => $gymClass->id,
            'max_capacity' => 1,
        ]);

        // Fill the class
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'status' => 'confirmed',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.store'), [
            'schedule_id' => $schedule->id,
            'user_id' => $member->id,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');
    }

    #[Test]
    public function user_can_cancel_booking()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $booking = ClassBooking::factory()->create([
            'status' => 'confirmed',
        ]);
        $booking->classSchedule->gymClass->update(['gym_id' => $gym->id]);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.cancel', $booking));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $booking->refresh();
        $this->assertEquals('cancelled', $booking->status);
    }

    #[Test]
    public function user_can_mark_booking_as_attended()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $booking = ClassBooking::factory()->create([
            'status' => 'confirmed',
        ]);
        $booking->classSchedule->gymClass->update(['gym_id' => $gym->id]);
        $this->classStartedMinutesAgo($booking, $gym, 5);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.check-in', $booking));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $booking->refresh();
        $this->assertEquals('attended', $booking->status);
    }

    #[Test]
    public function user_can_mark_booking_as_no_show()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $booking = ClassBooking::factory()->create([
            'status' => 'confirmed',
        ]);
        $booking->classSchedule->gymClass->update(['gym_id' => $gym->id]);
        $this->classStartedMinutesAgo($booking, $gym, 5);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.no-show', $booking));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $booking->refresh();
        $this->assertEquals('no_show', $booking->status);
    }

    #[Test]
    public function booking_requires_valid_schedule()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);

        $this->actingAs($owner);

        $response = $this->post(route('classes.bookings.store'), [
            'schedule_id' => 999, // Non-existent
            'user_id' => $member->id,
        ]);

        $response->assertRedirect()
                 ->assertSessionHas('error');
    }

    private function createGymWithClassesPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'class-booking-basic-' . uniqid(),
            'name' => 'Class Booking Basic',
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

    /**
     * Attendance and no-shows are marked once the class is on, not days
     * ahead. Session times are the gym's wall-clock time.
     */
    private function classStartedMinutesAgo(ClassBooking $booking, Gym $gym, int $minutes): void
    {
        $gymNow = now($gym->timezone ?: 'UTC');

        $booking->classSchedule->update([
            'starts_at' => $gymNow->copy()->subMinutes($minutes)->format('Y-m-d H:i:s'),
            'ends_at' => $gymNow->copy()->addMinutes(60 - $minutes)->format('Y-m-d H:i:s'),
        ]);
    }
}
