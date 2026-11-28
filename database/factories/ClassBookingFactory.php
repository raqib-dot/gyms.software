<?php

namespace Database\Factories;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\User;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ClassBooking>
 */
class ClassBookingFactory extends Factory
{
    protected $model = ClassBooking::class;

    public function definition(): array
    {
        return [
            'uuid' => (string) Str::uuid(),
            'gym_id' => Gym::factory(),
            'class_schedule_id' => ClassSchedule::factory(),
            'user_id' => User::factory(),
            'membership_id' => null,
            'booking_reference' => 'BK' . now()->format('ymd') . strtoupper(Str::random(6)),
            'status' => 'confirmed',
            'waitlist_position' => null,
            'booked_at' => now(),
            'confirmed_at' => now(),
            'checked_in_at' => null,
            'cancelled_at' => null,
            'cancellation_reason' => null,
            'cancelled_by' => null,
            'late_cancellation' => false,
            'is_paid' => false,
            'amount_paid' => null,
            'payment_method' => null,
            'transaction_id' => null,
            'notes' => null,
            'staff_notes' => null,
        ];
    }

    public function configure(): static
    {
        return $this->afterCreating(function (ClassBooking $booking) {
            $schedule = ClassSchedule::withoutGlobalScope('gym')->find($booking->class_schedule_id);
            if (!$schedule) {
                return;
            }

            // Keep booking gym_id consistent with the schedule.
            if ((int) $booking->gym_id !== (int) $schedule->gym_id) {
                ClassBooking::withoutGlobalScope('gym')
                    ->whereKey($booking->id)
                    ->update(['gym_id' => (int) $schedule->gym_id]);
                $booking->setAttribute('gym_id', (int) $schedule->gym_id);
            }

            // Keep schedule counters consistent so capacity + waitlist behavior works in tests.
            if (in_array($booking->status, ['confirmed', 'attended'], true)) {
                ClassSchedule::withoutGlobalScope('gym')->whereKey($schedule->id)->increment('booked_count');
            }

            if ($booking->status === 'waitlisted') {
                $position = $booking->waitlist_position;
                if ($position === null) {
                    $position = (int) $schedule->waitlist_count + 1;
                    ClassBooking::withoutGlobalScope('gym')
                        ->whereKey($booking->id)
                        ->update(['waitlist_position' => $position]);
                    $booking->setAttribute('waitlist_position', $position);
                }

                ClassSchedule::withoutGlobalScope('gym')->whereKey($schedule->id)->increment('waitlist_count');
            }
        });
    }
}
