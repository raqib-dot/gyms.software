<?php

namespace Tests\Feature;

use PHPUnit\Framework\Attributes\Test;

use App\Exceptions\BookingException;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\GymPackage;
use App\Models\KioskLink;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class KioskClassBookingTest extends TestCase
{
    use RefreshDatabase;

    /**
     * The classes kiosk has no payment step. It used to book a priced
     * drop-in anyway and write a completed cash sale nobody had taken.
     */
    #[Test]
    public function a_priced_drop_in_at_the_kiosk_is_sent_to_reception_with_no_sale_written(): void
    {
        [$gym, $token, $secret] = $this->kiosk();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => '12345',
        ]);

        $schedule = $this->schedule($gym, [
            'allow_drop_in' => true,
            'drop_in_price' => 10.00,
        ]);

        $response = $this->postJson("/api/kiosk/{$token}/classes/book/pin", [
            'class_schedule_id' => $schedule->id,
            'pin' => '12345',
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertStatus(403);
        $response->assertJson([
            'success' => false,
            'message' => BookingException::dropInAtReception()->getMessage(),
        ]);

        $this->assertDatabaseMissing('class_bookings', ['user_id' => $member->id]);
        $this->assertDatabaseCount('transactions', 0);
        $this->assertDatabaseCount('payments', 0);
        $this->assertSame(0, (int) $schedule->fresh()->booked_count);
    }

    #[Test]
    public function member_can_book_a_free_class_by_pin(): void
    {
        [$gym, $token, $secret] = $this->kiosk();

        $member = User::factory()->create([
            'gym_id' => $gym->id,
            'role' => 'member',
            'is_active' => true,
            'pin_code' => '12345',
        ]);

        $schedule = $this->schedule($gym);

        $response = $this->postJson("/api/kiosk/{$token}/classes/book/pin", [
            'class_schedule_id' => $schedule->id,
            'pin' => '12345',
        ], ['X-Kiosk-Secret' => $secret]);

        $response->assertOk();
        $response->assertJson(['success' => true]);

        $this->assertDatabaseHas('class_bookings', [
            'id' => (int) $response->json('booking.id'),
            'class_schedule_id' => $schedule->id,
            'user_id' => $member->id,
            'status' => 'confirmed',
            'is_paid' => 0,
        ]);
        $this->assertDatabaseCount('transactions', 0);
    }

    /**
     * @return array{0: Gym, 1: string, 2: string}
     */
    private function kiosk(): array
    {
        $package = GymPackage::query()->create([
            'code' => 'kiosk-class-booking',
            'name' => 'Kiosk class booking',
            'description' => 'Kiosk class booking test package',
            'display_order' => 0,
            'is_active' => true,
            'is_public' => false,
            'currency' => 'GBP',
            'price' => 0,
            'billing_period' => 'monthly',
            'features' => [
                'classes_enabled' => true,
                'kiosk' => true,
            ],
            'limits' => [
                'non_pos_kiosk_licenses' => 1,
            ],
        ]);

        $gym = Gym::factory()->create([
            'gym_package_id' => $package->id,
            'settings' => [
                'kiosk_enabled' => true,
            ],
        ]);

        $link = KioskLink::factory()->create([
            'gym_id' => $gym->id,
            'type' => KioskLink::TYPE_CLASSES,
        ]);

        $secret = (string) $link->secret();
        $this->assertNotEmpty($secret);

        return [$gym, $link->token(), $secret];
    }

    private function schedule(Gym $gym, array $classAttributes = []): ClassSchedule
    {
        $gymClass = GymClass::factory()->create(array_merge([
            'gym_id' => $gym->id,
            'is_active' => true,
            // Ensure booking window is open now
            'booking_opens_hours' => 48,
            'booking_closes_hours' => 0,
        ], $classAttributes));

        return ClassSchedule::factory()->create([
            'gym_id' => $gym->id,
            'gym_class_id' => $gymClass->id,
            'starts_at' => now()->addHours(2),
            'ends_at' => now()->addHours(3),
            'status' => 'scheduled',
            'booked_count' => 0,
            'waitlist_count' => 0,
        ]);
    }
}
