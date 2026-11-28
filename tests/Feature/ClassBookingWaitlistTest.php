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

class ClassBookingWaitlistTest extends TestCase
{
    use RefreshDatabase;

    #[Test]
    public function member_is_added_to_waitlist_when_class_is_full()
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
                 ->assertSessionHas('success', 'Member added to waitlist.');

        $this->assertDatabaseHas('class_bookings', [
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'waitlisted',
        ]);
    }

    #[Test]
    public function waitlisted_member_gets_promoted_when_spot_opens()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member1 = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $member2 = User::factory()->create([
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

        // First booking confirmed
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member1->id,
            'status' => 'confirmed',
        ]);

        // Second booking waitlisted
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member2->id,
            'status' => 'waitlisted',
        ]);

        $this->actingAs($owner);

        // Cancel the first booking
        $booking1 = ClassBooking::where('user_id', $member1->id)->first();
        $response = $this->post(route('classes.bookings.cancel', $booking1));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        // Check that the waitlisted booking is now confirmed
        $booking2 = ClassBooking::where('user_id', $member2->id)->first();
        $booking2->refresh();
        $this->assertEquals('confirmed', $booking2->status);
    }

    #[Test]
    public function waitlist_promotion_processes_in_order()
    {
        $gym = $this->createGymWithClassesPackage();
        $owner = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'gym_owner',
        ]);
        $member1 = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $member2 = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $member3 = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
        ]);
        $gymClass = GymClass::factory()->create([
            'gym_id' => $gym->id,
        ]);
        $schedule = ClassSchedule::factory()->create([
            'gym_class_id' => $gymClass->id,
            'max_capacity' => 2,
        ]);

        // Fill the class
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member1->id,
            'status' => 'confirmed',
        ]);
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member2->id,
            'status' => 'confirmed',
        ]);

        // Add to waitlist in order
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member3->id,
            'status' => 'waitlisted',
            'created_at' => now()->subMinutes(5), // First in waitlist
        ]);

        $this->actingAs($owner);

        // Cancel one confirmed booking
        $booking1 = ClassBooking::where('user_id', $member1->id)->first();
        $this->post(route('classes.bookings.cancel', $booking1));

        // The first waitlisted should be promoted
        $booking3 = ClassBooking::where('user_id', $member3->id)->first();
        $booking3->refresh();
        $this->assertEquals('confirmed', $booking3->status);
    }

    #[Test]
    public function cancelling_waitlisted_booking_removes_from_waitlist()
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

        // Add to waitlist
        ClassBooking::factory()->create([
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'waitlisted',
        ]);

        $this->actingAs($owner);

        $booking = ClassBooking::where('user_id', $member->id)->first();
        $response = $this->post(route('classes.bookings.cancel', $booking));

        $response->assertRedirect()
                 ->assertSessionHas('success');

        $booking->refresh();
        $this->assertEquals('cancelled', $booking->status);
    }

    private function createGymWithClassesPackage(): Gym
    {
        $package = GymPackage::query()->create([
            'code' => 'class-booking-waitlist-' . uniqid(),
            'name' => 'Class Booking Waitlist',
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
