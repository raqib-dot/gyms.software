<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Gym;
use App\Models\GymClass;
use App\Models\User;
use App\Support\Geo\CountryLocales;

/**
 * Everything the React session detail page (/gym/classes/schedule/{schedule}) needs, in one JSON blob.
 */
class ClassScheduleShowPayload
{
    /** Bookings that occupy a spot. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Keep in sync with ClassesIndexPayload so categories read back the same way. */
    private const CATEGORY_LABELS = [
        'cardio' => 'Cardio',
        'strength' => 'Strength',
        'yoga' => 'Yoga',
        'pilates' => 'Pilates',
        'hiit' => 'HIIT',
        'spinning' => 'Spinning',
        'other' => 'Other',
    ];

    private const LEVEL_LABELS = [
        'all' => 'All Levels',
        'beginner' => 'Beginner',
        'intermediate' => 'Intermediate',
        'advanced' => 'Advanced',
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, ClassSchedule $schedule): array
    {
        $schedule->load([
            'gymClass',
            'trainer:id,first_name,last_name,name,email,avatar_path',
            'substituteTrainer:id,first_name,last_name,name,email,avatar_path',
            'cancelledByUser:id,first_name,last_name,name',
            'bookings' => fn ($q) => $q
                ->with([
                    'user:id,first_name,last_name,name,email,avatar_path',
                    'user.activeMembership:id,user_id,membership_plan_id',
                    'user.activeMembership.plan:id,name',
                    'membership:id,membership_plan_id',
                    'membership.plan:id,name',
                ])
                ->orderBy('booked_at')
                ->orderBy('created_at'),
        ]);

        $class = $schedule->gymClass;
        $bookings = $schedule->bookings;

        $capacity = (int) ($schedule->max_capacity ?? $class?->max_capacity ?? 0);
        $booked = $bookings->whereIn('status', self::BOOKED_STATUSES)->count();
        $waitlisted = $bookings->where('status', 'waitlisted')->count();
        $checkedIn = $bookings
            ->filter(fn (ClassBooking $b) => $b->status === 'attended' || $b->checked_in_at !== null)
            ->count();
        $available = max(0, $capacity - $booked);

        [$statusLabel, $statusTone] = $this->sessionStatus($schedule->status);
        [$futureSeriesCount, $canDeleteFuture, $keptPastCount] = $this->seriesFigures($schedule);

        $trainer = $schedule->getActiveTrainer();

        // Recording a drop-in payment writes a sale, so it is offered only to
        // staff who may take money (process-epos), and only while the class
        // has a drop-in price for the service to charge.
        $dropInPrice = (float) ($class?->drop_in_price ?? 0);
        $dropIn = [
            'canRecord' => $dropInPrice > 0
                && $viewer->can('manage-classes')
                && $viewer->can('process-epos'),
            'priceLabel' => $dropInPrice > 0
                ? $this->money($dropInPrice, $this->gymCurrency((int) $schedule->gym_id))
                : null,
        ];

        return [
            'session' => [
                'id' => $schedule->id,
                'name' => (string) ($class?->name ?? 'Class (deleted)'),
                'status' => $schedule->status,
                'statusLabel' => $statusLabel,
                'statusTone' => $statusTone,
                'dateLabel' => $schedule->starts_at?->format('D, M j, Y'),
                'timeLabel' => $schedule->starts_at?->format('h:i A').' – '.$schedule->ends_at?->format('h:i A'),
                'durationLabel' => $this->durationLabel($schedule),
                'classType' => $this->categoryLabel($class),
                'level' => $class ? (self::LEVEL_LABELS[strtolower((string) $class->difficulty_level)] ?? 'All Levels') : '—',
                'equipment' => $this->equipmentLabel($class),
                'notes' => (string) ($schedule->notes ?: $class?->short_description ?: $class?->description ?: ''),
                'color' => (string) ($class?->color ?: '#3b82f6'),
                'cancellation' => $schedule->status === 'cancelled' ? [
                    'reason' => (string) ($schedule->cancellation_reason ?: ''),
                    'atLabel' => $schedule->cancelled_at?->format('M j, Y h:i A'),
                    'byName' => $schedule->cancelledByUser?->full_name,
                ] : null,
            ],
            'trainer' => $trainer ? $this->person($trainer) : null,
            'isSubstitute' => (bool) $schedule->is_substitute,
            'location' => (string) ($schedule->location ?: ''),
            'stats' => [
                'capacity' => $capacity,
                'booked' => $booked,
                'bookedPercent' => $this->percent($booked, $capacity),
                'waitlisted' => $waitlisted,
                'waitlistedPercent' => $this->percent($waitlisted, $capacity),
                'checkedIn' => $checkedIn,
                'attendancePercent' => $this->percent($checkedIn, $booked),
                'available' => $available,
                'availablePercent' => $this->percent($available, $capacity),
            ],
            'bookings' => $bookings->values()
                ->map(fn (ClassBooking $booking, int $index) => $this->bookingRow($booking, $index, $schedule, $dropIn))
                ->all(),
            'series' => [
                'futureCount' => $futureSeriesCount,
                'canDeleteFuture' => $canDeleteFuture,
                'keptPastCount' => $keptPastCount,
            ],
            'permissions' => [
                'canManage' => $viewer->can('manage-classes'),
            ],
            'editOptions' => [
                'date' => $schedule->starts_at?->format('Y-m-d'),
                'startTime' => $schedule->starts_at?->format('H:i'),
                'durationMinutes' => (int) ($schedule->duration_minutes
                    ?: ($schedule->starts_at && $schedule->ends_at
                        ? $schedule->starts_at->diffInMinutes($schedule->ends_at)
                        : 60)),
                'trainerId' => $schedule->trainer_id,
                'location' => (string) ($schedule->location ?: ''),
                'capacity' => $capacity,
                'notes' => (string) ($schedule->notes ?: ''),
                'trainers' => $this->trainerOptions(
                    (int) $schedule->gym_id,
                    $schedule->trainer_id ? (int) $schedule->trainer_id : null,
                ),
                'locations' => $this->locationOptions((int) $schedule->gym_id),
            ],
            'urls' => [
                'back' => route('classes.schedule', [
                    'week' => $schedule->starts_at?->copy()->startOfWeek()->format('Y-m-d'),
                ]),
                'schedule' => route('classes.schedule'),
                'classes' => route('classes.index'),
                'classType' => $class ? route('classes.show', $class) : null,
                'trainers' => route('classes.trainers'),
                'update' => route('classes.schedules.update', $schedule),
                'cancel' => route('classes.schedules.cancel', $schedule),
                'destroy' => route('classes.schedules.destroy', $schedule),
            ],
        ];
    }

    /**
     * @param array{canRecord: bool, priceLabel: ?string} $dropIn
     * @return array<string, mixed>
     */
    private function bookingRow(ClassBooking $booking, int $index, ClassSchedule $schedule, array $dropIn): array
    {
        $checkedIn = $booking->status === 'attended' || $booking->checked_in_at !== null;
        [$statusLabel, $statusTone] = match ($booking->status) {
            'confirmed', 'attended' => ['Confirmed', 'green'],
            'waitlisted' => ['Waitlisted', 'amber'],
            'cancelled' => ['Cancelled', 'gray'],
            'no_show' => ['No-show', 'red'],
            default => [ucfirst((string) $booking->status), 'gray'],
        };

        $active = in_array($booking->status, ['confirmed', 'waitlisted'], true);

        // A drop-in booked (or moved off the waitlist) without the money
        // taken. It shows in the plan column so staff know to collect it;
        // before, a promoted drop-in looked like any paid booking.
        // The marker can sit next to other notes, so it is looked for, not
        // matched whole.
        $dropInUnpaid = ClassBookingService::isUnpaidDropIn($booking)
            && in_array($booking->status, ['confirmed', 'waitlisted', 'attended', 'no_show'], true);

        // Staff record the payment once the member holds a place, the same
        // rule ClassBookingService::recordDropInPayment() applies.
        $canRecordDropInPayment = $dropIn['canRecord']
            && $dropInUnpaid
            && $booking->transaction_id === null
            && in_array($booking->status, ['confirmed', 'attended', 'no_show'], true);

        return [
            'id' => $booking->id,
            'index' => $index + 1,
            'member' => $booking->user ? $this->person($booking->user) : null,
            'email' => (string) ($booking->user?->email ?? ''),
            'status' => $booking->status,
            'statusLabel' => $statusLabel,
            'statusTone' => $statusTone,
            'bookedAtLabel' => ($booking->booked_at ?? $booking->created_at)?->format('M j, Y h:i A'),
            'plan' => $dropInUnpaid
                ? 'Drop-in, not paid yet'
                : ($booking->membership?->plan?->name
                    ?? $booking->user?->activeMembership?->plan?->name),
            'dropInUnpaid' => $dropInUnpaid,
            'checkedIn' => $checkedIn,
            'checkedInAtLabel' => $booking->checked_in_at?->format('h:i A'),
            'waitlistPosition' => $booking->waitlist_position,
            // Offered only when the service will accept them: attendance
            // from shortly before the start, a no-show once it has started.
            'canCheckIn' => $booking->attendanceCanBeMarked($schedule),
            'canNoShow' => $booking->noShowCanBeMarked($schedule),
            'canCancel' => $active,
            'canRecordDropInPayment' => $canRecordDropInPayment,
            // What the sale will be recorded at: the class's drop-in price
            // now, which may differ from when the member was booked.
            'dropInPriceLabel' => $canRecordDropInPayment ? $dropIn['priceLabel'] : null,
            'urls' => [
                'checkIn' => route('classes.bookings.check-in', $booking),
                'noShow' => route('classes.bookings.no-show', $booking),
                'cancel' => route('classes.bookings.cancel', $booking),
                'dropInPaid' => route('classes.bookings.drop-in-paid', $booking),
            ],
        ];
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function sessionStatus(?string $status): array
    {
        return match ($status) {
            'cancelled' => ['Cancelled', 'red'],
            'in_progress' => ['In progress', 'blue'],
            'completed' => ['Completed', 'gray'],
            default => ['Scheduled', 'green'],
        };
    }

    /**
     * How many sessions "Delete this + future" removes: this one, plus the
     * later ones in its recurring series that have not started yet. The same
     * set ClassController::destroySchedule() deletes, so the number on the
     * confirm is the number deleted. Also how many later sessions have
     * already run and are kept. The caller applies the gym timezone first.
     * Mirrors ClassController::resolveSeriesRoot().
     *
     * @return array{0: int, 1: bool, 2: int}
     */
    private function seriesFigures(ClassSchedule $schedule): array
    {
        $root = $schedule;
        $visited = [];

        while ($root->parent_schedule_id !== null) {
            if (in_array($root->parent_schedule_id, $visited, true)) {
                break;
            }

            $visited[] = $root->parent_schedule_id;

            $parent = ClassSchedule::withTrashed()->find($root->parent_schedule_id);
            if (!$parent) {
                break;
            }

            $root = $parent;
        }

        $fromHere = fn () => ClassSchedule::query()
            ->where(function ($query) use ($root) {
                $query->where('id', $root->id)
                    ->orWhere('parent_schedule_id', $root->id);
            })
            ->where('starts_at', '>=', $schedule->starts_at);

        $gymNow = now()->format('Y-m-d H:i:s');

        $count = $fromHere()
            ->where(function ($query) use ($schedule, $gymNow) {
                $query->where('id', $schedule->id)
                    ->orWhere('starts_at', '>', $gymNow);
            })
            ->count();

        $keptPast = $fromHere()
            ->where('id', '!=', $schedule->id)
            ->where('starts_at', '<=', $gymNow)
            ->count();

        return [$count, $count > 1, $keptPast];
    }

    /**
     * The gym's coaches, plus whoever teaches the session now. A coach made
     * manager or front desk keeps their sessions; left out of the list, the
     * edit form showed "Unassigned" while still saving them as the trainer.
     *
     * @return array<int, array<string, mixed>>
     */
    private function trainerOptions(int $gymId, ?int $currentTrainerId = null): array
    {
        return User::where('gym_id', $gymId)
            ->where(function ($query) use ($currentTrainerId) {
                $query->where('role', 'gym_trainer');
                if ($currentTrainerId) {
                    $query->orWhere('id', $currentTrainerId);
                }
            })
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (User $trainer) => [
                'id' => $trainer->id,
                'name' => trim($trainer->first_name.' '.$trainer->last_name),
            ])
            ->values()
            ->all();
    }

    /**
     * Studios/rooms already used on sessions or class types, offered as options.
     *
     * @return array<int, string>
     */
    private function locationOptions(int $gymId): array
    {
        return ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('location')
            ->distinct()
            ->pluck('location')
            ->merge(GymClass::where('gym_id', $gymId)->whereNotNull('location')->pluck('location'))
            ->map(fn ($location) => trim((string) $location))
            ->filter()
            ->unique(fn ($location) => mb_strtolower($location))
            ->sort(SORT_NATURAL | SORT_FLAG_CASE)
            ->values()
            ->all();
    }

    private function durationLabel(ClassSchedule $schedule): string
    {
        $minutes = (int) ($schedule->duration_minutes
            ?: ($schedule->starts_at && $schedule->ends_at
                ? $schedule->starts_at->diffInMinutes($schedule->ends_at)
                : 0));

        return $minutes > 0 ? $minutes.' min' : '—';
    }

    private function categoryLabel(?GymClass $class): string
    {
        if (!$class) {
            return '—';
        }

        if ($class->category) {
            return self::CATEGORY_LABELS[strtolower($class->category)] ?? ucfirst($class->category);
        }

        return (string) $class->name;
    }

    private function equipmentLabel(?GymClass $class): string
    {
        $equipment = collect($class?->required_equipment ?? [])
            ->map(fn ($item) => trim((string) $item))
            ->filter()
            ->values();

        return $equipment->isEmpty() ? 'None' : $equipment->implode(', ');
    }

    /**
     * The gym's trading currency, read the way
     * ClassBookingService::chargeDropIn() reads it for the sale.
     */
    private function gymCurrency(int $gymId): string
    {
        $currency = strtoupper(trim((string) (Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($gymId)
            ->value('currency') ?? '')));

        return preg_match('/^[A-Z]{3}$/', $currency) === 1 ? $currency : 'GBP';
    }

    private function money(float $amount, string $currency): string
    {
        return CountryLocales::currencySymbol($currency).number_format($amount, 2);
    }

    /** Percent to one decimal place; null when there is no denominator. */
    private function percent(int $part, int $whole): ?float
    {
        if ($whole <= 0) {
            return null;
        }

        return round($part / $whole * 100, 1);
    }

    /**
     * @return array<string, mixed>
     */
    private function person(User $user): array
    {
        return [
            'id' => $user->id,
            'name' => (string) $user->full_name,
            'initials' => strtoupper(
                substr((string) ($user->first_name ?: $user->name ?: '?'), 0, 1)
                .substr((string) ($user->last_name ?: ''), 0, 1)
            ),
            'avatarUrl' => $user->avatar_url,
        ];
    }
}
