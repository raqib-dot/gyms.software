<?php

namespace Database\Factories;

use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

/**
 * @extends Factory<ClassSchedule>
 */
class ClassScheduleFactory extends Factory
{
    protected $model = ClassSchedule::class;

    public function definition(): array
    {
        $start = now()->addDay()->setTime(18, 0);

        return [
            'gym_id' => Gym::factory(),
            'gym_class_id' => GymClass::factory(),
            'trainer_id' => null,
            'uuid' => (string) Str::uuid(),
            'starts_at' => $start,
            'ends_at' => (clone $start)->addHour(),
            'duration_minutes' => 60,
            'max_capacity' => 10,
            'location' => $this->faker->randomElement(['Studio A', 'Studio B', null]),
            'notes' => null,
            'is_recurring' => false,
            'recurrence_rule' => null,
            'parent_schedule_id' => null,
            'booked_count' => 0,
            'waitlist_count' => 0,
            'attended_count' => 0,
            'status' => 'scheduled',
            'cancelled_at' => null,
            'cancellation_reason' => null,
            'cancelled_by' => null,
            'substitute_trainer_id' => null,
            'is_substitute' => false,
        ];
    }

    public function configure(): static
    {
        return $this->afterMaking(function (ClassSchedule $schedule) {
            // Keep gym_id consistent with the GymClass gym_id when possible.
            if ($schedule->gymClass && $schedule->gym_id !== $schedule->gymClass->gym_id) {
                $schedule->gym_id = $schedule->gymClass->gym_id;
            }
        });
    }
}
