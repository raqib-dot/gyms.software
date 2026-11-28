<?php

namespace App\Services;

use App\Models\User;
use App\Models\Gym;
use App\Models\ClassSchedule;
use App\Models\ClassBooking;
use App\Support\EmailConsent;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Carbon\Carbon;

class TrainerService
{
    /**
     * Get all trainers for a gym
     */
    public function getTrainers(int $gymId, bool $activeOnly = true): Collection
    {
        $query = User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->with(['classSchedules' => fn($q) => $q->upcoming()]);

        if ($activeOnly) {
            $query->where('is_active', true);
        }

        return $query->orderBy('name')->get();
    }

    /**
     * Get trainer by ID
     */
    public function getTrainer(int $trainerId, int $gymId): ?User
    {
        return User::where('id', $trainerId)
            ->where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->first();
    }

    /**
     * Create a new trainer
     */
    public function createTrainer(int $gymId, array $data): User
    {
        return DB::transaction(function () use ($gymId, $data) {
            $trainer = User::create([
                'gym_id' => $gymId,
                'name' => $data['name'],
                'email' => $data['email'],
                // The gym owner supplied the address, the same trust the
                // member form gets. Left unverified, the recipient check held
                // back every email to the trainer, password resets included.
                'email_verified_at' => now(),
                'phone' => $data['phone'] ?? null,
                'password' => bcrypt($data['password'] ?? str()->random(12)),
                'role' => 'gym_trainer',
                'is_active' => $data['is_active'] ?? true,
                'bio' => $data['bio'] ?? null,
                'specializations' => $data['specializations'] ?? [],
                'certifications' => $data['certifications'] ?? [],
                'hourly_rate' => $data['hourly_rate'] ?? null,
                'hire_date' => $data['hire_date'] ?? now(),
                'notification_preferences' => EmailConsent::mergePreferences(
                    existing: [],
                    transactional: array_key_exists('transactional_consent', $data) ? (bool) $data['transactional_consent'] : null,
                    marketing: array_key_exists('marketing_consent', $data) ? (bool) $data['marketing_consent'] : null,
                    source: 'trainer_create'
                ),
            ]);

            Log::info('Trainer created', [
                'trainer_id' => $trainer->id,
                'gym_id' => $gymId,
            ]);

            return $trainer;
        });
    }

    /**
     * Update trainer details
     */
    public function updateTrainer(User $trainer, array $data): User
    {
        $trainer->update($data);
        
        Log::info('Trainer updated', [
            'trainer_id' => $trainer->id,
        ]);

        return $trainer->fresh();
    }

    /**
     * Deactivate a trainer
     */
    public function deactivateTrainer(User $trainer): User
    {
        // Reassign upcoming classes
        $upcomingClasses = $trainer->classSchedules()
            ->where('starts_at', '>', now())
            ->get();

        if ($upcomingClasses->isNotEmpty()) {
            foreach ($upcomingClasses as $schedule) {
                $schedule->update([
                    'trainer_id' => null,
                    'notes' => ($schedule->notes ?? '') . "\nOriginal trainer deactivated: {$trainer->name}",
                ]);
            }
        }

        $trainer->update(['is_active' => false]);

        Log::info('Trainer deactivated', [
            'trainer_id' => $trainer->id,
            'classes_affected' => $upcomingClasses->count(),
        ]);

        return $trainer->fresh();
    }

    /**
     * Get trainer's schedule
     */
    public function getTrainerSchedule(
        User $trainer,
        ?Carbon $from = null,
        ?Carbon $to = null
    ): Collection {
        $from = $from ?? now()->startOfWeek();
        $to = $to ?? now()->endOfWeek();

        return ClassSchedule::where('trainer_id', $trainer->id)
            ->whereBetween('starts_at', [$from, $to])
            ->with(['gymClass', 'bookings'])
            ->orderBy('starts_at')
            ->get()
            ->map(function ($schedule) {
                return [
                    'schedule' => $schedule,
                    'class_name' => $schedule->gymClass->name,
                    'start_time' => $schedule->starts_at,
                    'end_time' => $schedule->ends_at,
                    'duration_minutes' => $schedule->starts_at->diffInMinutes($schedule->ends_at),
                    'bookings_count' => $schedule->bookings->whereIn('status', ['confirmed', 'attended'])->count(),
                    'capacity' => $schedule->getEffectiveCapacity(),
                ];
            });
    }

    /**
     * Get trainer availability
     */
    public function getTrainerAvailability(User $trainer, Carbon $date): array
    {
        $scheduledSlots = ClassSchedule::where('trainer_id', $trainer->id)
            ->whereDate('starts_at', $date)
            ->get(['starts_at', 'ends_at']);

        // Define working hours (could be per-trainer setting)
        $workingHoursStart = 6; // 6 AM
        $workingHoursEnd = 22;  // 10 PM

        $availability = [];
        
        for ($hour = $workingHoursStart; $hour < $workingHoursEnd; $hour++) {
            $slotStart = $date->copy()->setHour($hour)->setMinute(0);
            $slotEnd = $slotStart->copy()->addHour();

            $isBooked = $scheduledSlots->contains(function ($schedule) use ($slotStart, $slotEnd) {
                return $slotStart->lt($schedule->ends_at) && $slotEnd->gt($schedule->starts_at);
            });

            $availability[] = [
                'hour' => $hour,
                'time' => $slotStart->format('H:i'),
                'available' => !$isBooked,
            ];
        }

        return $availability;
    }

    /**
     * Assign trainer to class
     */
    public function assignToClass(User $trainer, ClassSchedule $schedule): ClassSchedule
    {
        // Check for conflicts
        $conflict = ClassSchedule::where('trainer_id', $trainer->id)
            ->where('id', '!=', $schedule->id)
            ->where(function ($query) use ($schedule) {
                $query->whereBetween('starts_at', [$schedule->starts_at, $schedule->ends_at])
                    ->orWhereBetween('ends_at', [$schedule->starts_at, $schedule->ends_at])
                    ->orWhere(function ($q) use ($schedule) {
                        $q->where('starts_at', '<=', $schedule->starts_at)
                          ->where('ends_at', '>=', $schedule->ends_at);
                    });
            })
            ->exists();

        if ($conflict) {
            throw new \Exception('Trainer has a scheduling conflict');
        }

        $schedule->update(['trainer_id' => $trainer->id]);

        Log::info('Trainer assigned to class', [
            'trainer_id' => $trainer->id,
            'schedule_id' => $schedule->id,
        ]);

        return $schedule->fresh();
    }

    /**
     * Remove trainer from class
     */
    public function removeFromClass(ClassSchedule $schedule, ?string $reason = null): ClassSchedule
    {
        $oldTrainerId = $schedule->trainer_id;

        $schedule->update([
            'trainer_id' => null,
            'notes' => $reason 
                ? ($schedule->notes ?? '') . "\nTrainer removed: {$reason}"
                : $schedule->notes,
        ]);

        Log::info('Trainer removed from class', [
            'trainer_id' => $oldTrainerId,
            'schedule_id' => $schedule->id,
            'reason' => $reason,
        ]);

        return $schedule->fresh();
    }

    /**
     * Get trainer statistics
     */
    public function getTrainerStatistics(User $trainer, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $from = $from ?? now()->startOfMonth();
        $to = $to ?? now();

        $schedules = ClassSchedule::where('trainer_id', $trainer->id)
            ->whereBetween('starts_at', [$from, $to])
            ->get();

        $totalClasses = $schedules->count();
        
        $bookings = ClassBooking::whereIn('class_schedule_id', $schedules->pluck('id'))
            ->get();

        $totalAttendees = $bookings->whereIn('status', ['attended'])->count();
        $totalCapacity = $schedules->sum(fn($schedule) => $schedule->getEffectiveCapacity());
        
        $totalHours = $schedules->sum(function ($schedule) {
            return $schedule->starts_at->diffInMinutes($schedule->ends_at) / 60;
        });

        // Calculate ratings from class feedback
        $averageRating = DB::table('feedback')
            ->whereIn('class_booking_id', $bookings->pluck('id'))
            ->whereNotNull('rating')
            ->avg('rating');

        return [
            'total_classes' => $totalClasses,
            'total_hours' => round($totalHours, 1),
            'total_attendees' => $totalAttendees,
            'average_class_size' => $totalClasses > 0 ? round($totalAttendees / $totalClasses, 1) : 0,
            'fill_rate' => $totalCapacity > 0 ? round(($totalAttendees / $totalCapacity) * 100, 1) : 0,
            'average_rating' => $averageRating ? round($averageRating, 1) : null,
            'period' => [
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
            ],
        ];
    }

    /**
     * Get top performing trainers
     */
    public function getTopTrainers(int $gymId, int $limit = 5, ?Carbon $from = null): Collection
    {
        $from = $from ?? now()->subMonths(3);

        return User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->where('is_active', true)
            ->withCount(['classSchedules as total_classes' => function ($query) use ($from) {
                $query->where('starts_at', '>=', $from);
            }])
            ->withCount(['classSchedules as total_attendees' => function ($query) use ($from) {
                $query->where('starts_at', '>=', $from)
                    ->join('class_bookings', 'class_schedules.id', '=', 'class_bookings.class_schedule_id')
                    ->where('class_bookings.status', 'attended');
            }])
            ->orderByDesc('total_attendees')
            ->limit($limit)
            ->get()
            ->map(function ($trainer) {
                return [
                    'trainer' => $trainer,
                    'total_classes' => $trainer->total_classes,
                    'total_attendees' => $trainer->total_attendees,
                    'avg_per_class' => $trainer->total_classes > 0 
                        ? round($trainer->total_attendees / $trainer->total_classes, 1) 
                        : 0,
                ];
            });
    }

    /**
     * Get trainers by specialization
     */
    public function getTrainersBySpecialization(int $gymId, string $specialization): Collection
    {
        return User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->where('is_active', true)
            ->whereJsonContains('specializations', $specialization)
            ->get();
    }

    /**
     * Get available trainers for a time slot
     */
    public function getAvailableTrainers(int $gymId, Carbon $startTime, Carbon $endTime): Collection
    {
        $busyTrainerIds = ClassSchedule::where('gym_id', $gymId)
            ->where(function ($query) use ($startTime, $endTime) {
                $query->whereBetween('starts_at', [$startTime, $endTime])
                    ->orWhereBetween('ends_at', [$startTime, $endTime])
                    ->orWhere(function ($q) use ($startTime, $endTime) {
                        $q->where('starts_at', '<=', $startTime)
                          ->where('ends_at', '>=', $endTime);
                    });
            })
            ->whereNotNull('trainer_id')
            ->pluck('trainer_id');

        return User::where('gym_id', $gymId)
            ->where('role', 'gym_trainer')
            ->where('is_active', true)
            ->whereNotIn('id', $busyTrainerIds)
            ->orderBy('name')
            ->get();
    }
}
