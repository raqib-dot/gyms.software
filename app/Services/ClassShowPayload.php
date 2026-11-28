<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\GymClass;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/**
 * Everything the React class detail page (/gym/classes/{class}) needs, in one JSON blob.
 */
class ClassShowPayload
{
    /** Bookings that count towards a session being full. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Sessions in these states are excluded from occupancy and booking figures. */
    public const DEAD_STATUSES = ['cancelled'];

    /** Rows in the "Upcoming sessions" table. */
    private const UPCOMING_LIMIT = 10;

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

    /** Fallback when a class type has no colour saved. */
    private const FALLBACK_COLOR = '#3b82f6';

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, GymClass $class): array
    {
        $now = CarbonImmutable::now();
        $upcoming = $this->upcomingSchedules($class);

        return [
            'class' => $this->classDetails($class),
            'metrics' => $this->metrics($class, $now),
            'sessions' => $upcoming->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule))->values()->all(),
            'trainers' => $this->trainers($class, $upcoming),
            'bookingRules' => $this->bookingRules($class),
            'visibility' => [
                'isVisible' => (bool) $class->is_visible,
                'label' => $class->is_visible ? 'Shown on the public site' : 'Hidden from the public site',
                'badge' => $class->is_visible ? 'Public' : 'Hidden',
                'membersOnly' => (bool) $class->requires_membership,
            ],
            'recurrence' => $this->recurrenceSummary($upcoming),
            'notes' => $this->notes($class),
            'permissions' => [
                'canEdit' => $viewer->can('update', $class),
                'canDelete' => $viewer->can('delete', $class),
            ],
            'urls' => [
                'back' => route('classes.index'),
                'edit' => route('classes.edit', $class),
                'destroy' => route('classes.destroy', $class),
                'timetable' => route('classes.schedule'),
                'scheduleCreate' => route('classes.create-schedule'),
                'bookingLink' => route('tenant.website.classes'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function classDetails(GymClass $class): array
    {
        return [
            'id' => $class->id,
            'name' => (string) $class->name,
            'category' => $class->category,
            'categoryLabel' => $this->categoryLabel($class->category),
            'description' => (string) ($class->short_description ?: $class->description ?: ''),
            'durationLabel' => $class->duration_minutes ? $class->duration_minutes.' mins' : '—',
            'capacity' => $class->max_capacity,
            'isActive' => (bool) $class->is_active,
            'requiresBooking' => (bool) $class->requires_booking,
            'allowsWaitlist' => (bool) $class->allows_waitlist,
            'color' => $this->normaliseColor($class->color),
            'studio' => (string) ($class->location ?: ''),
        ];
    }

    /**
     * The four stat cards: value now plus a percent change against last month.
     *
     * @return array<string, mixed>
     */
    private function metrics(GymClass $class, CarbonImmutable $now): array
    {
        $thisMonth = [$now->startOfMonth(), $now->endOfMonth()];
        $lastMonth = [$now->subMonthNoOverflow()->startOfMonth(), $now->subMonthNoOverflow()->endOfMonth()];

        $current = $this->monthFigures($class, $thisMonth);
        $previous = $this->monthFigures($class, $lastMonth);

        $activeBookings = ClassBooking::query()
            ->where('status', 'confirmed')
            ->whereHas('classSchedule', fn ($q) => $q
                ->where('gym_class_id', $class->id)
                ->where('starts_at', '>=', $now)
                ->where('status', 'scheduled'))
            ->count();

        $bookingsCreated = fn (array $window) => ClassBooking::query()
            ->whereHas('classSchedule', fn ($q) => $q->where('gym_class_id', $class->id))
            ->whereIn('status', [...self::BOOKED_STATUSES, 'waitlisted'])
            ->whereBetween('created_at', $window)
            ->count();

        return [
            'sessions' => [
                'value' => $current['sessions'],
                'trend' => $this->trend($current['sessions'], $previous['sessions']),
            ],
            'avgAttendance' => [
                'value' => $current['sessions'] > 0
                    ? round($current['booked'] / $current['sessions'], 1)
                    : null,
                'trend' => $this->trend(
                    $current['sessions'] > 0 ? $current['booked'] / $current['sessions'] : 0,
                    $previous['sessions'] > 0 ? $previous['booked'] / $previous['sessions'] : 0,
                ),
            ],
            'occupancy' => [
                'value' => $current['capacity'] > 0
                    ? (int) round($current['booked'] / $current['capacity'] * 100)
                    : null,
                'trend' => $this->trend(
                    $current['capacity'] > 0 ? $current['booked'] / $current['capacity'] : 0,
                    $previous['capacity'] > 0 ? $previous['booked'] / $previous['capacity'] : 0,
                ),
            ],
            'activeBookings' => [
                'value' => $activeBookings,
                'trend' => $this->trend($bookingsCreated($thisMonth), $bookingsCreated($lastMonth)),
            ],
        ];
    }

    /**
     * Session count, booked seats and total capacity for one calendar month.
     *
     * @param  array{0: CarbonImmutable, 1: CarbonImmutable}  $window
     * @return array{sessions: int, booked: int, capacity: int}
     */
    private function monthFigures(GymClass $class, array $window): array
    {
        $schedules = ClassSchedule::query()
            ->where('gym_class_id', $class->id)
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->whereBetween('starts_at', $window)
            ->withCount([
                'bookings as booked_total' => fn ($q) => $q->whereIn('status', self::BOOKED_STATUSES),
            ])
            ->get(['id', 'max_capacity', 'gym_class_id']);

        return [
            'sessions' => $schedules->count(),
            'booked' => (int) $schedules->sum('booked_total'),
            'capacity' => (int) $schedules->sum(
                fn (ClassSchedule $schedule) => (int) ($schedule->max_capacity ?? $class->max_capacity ?? 0)
            ),
        ];
    }

    /**
     * Percent change against last month; null when there is nothing to compare.
     */
    private function trend(float|int $current, float|int $previous): ?int
    {
        if ($previous <= 0) {
            return null;
        }

        return (int) round(($current - $previous) / $previous * 100);
    }

    /**
     * @return Collection<int, ClassSchedule>
     */
    private function upcomingSchedules(GymClass $class): Collection
    {
        return ClassSchedule::query()
            ->where('gym_class_id', $class->id)
            ->upcoming()
            ->with([
                'trainer:id,first_name,last_name,name,avatar_path',
                'substituteTrainer:id,first_name,last_name,name,avatar_path',
            ])
            ->withCount([
                'bookings as booked_total' => fn ($q) => $q->whereIn('status', self::BOOKED_STATUSES),
                'bookings as waitlist_total' => fn ($q) => $q->where('status', 'waitlisted'),
            ])
            ->orderBy('starts_at')
            ->limit(self::UPCOMING_LIMIT)
            ->get();
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(ClassSchedule $schedule): array
    {
        $capacity = (int) ($schedule->max_capacity ?? $schedule->gymClass?->max_capacity ?? 0);
        $booked = (int) $schedule->booked_total;
        $percent = $capacity > 0 ? (int) round($booked / $capacity * 100) : null;
        $trainer = $schedule->is_substitute && $schedule->substituteTrainer
            ? $schedule->substituteTrainer
            : $schedule->trainer;

        [$statusLabel, $statusTone] = $this->sessionStatus($schedule->status, $percent);

        return [
            'id' => $schedule->id,
            'dateLabel' => $schedule->starts_at?->format('D, j M Y'),
            'startLabel' => $schedule->starts_at?->format('h:i A'),
            'endLabel' => $schedule->ends_at?->format('h:i A'),
            'trainer' => $trainer ? $this->person($trainer) : null,
            'studio' => (string) ($schedule->location ?: ''),
            'capacity' => $capacity,
            'booked' => $booked,
            'percent' => $percent,
            'waitlist' => (int) $schedule->waitlist_total,
            'statusLabel' => $statusLabel,
            'statusTone' => $statusTone,
            'url' => route('classes.show-schedule', $schedule),
            'timetableUrl' => route('classes.schedule', [
                'week' => $schedule->starts_at?->startOfWeek()->format('Y-m-d'),
            ]),
        ];
    }

    /**
     * Badge for a session row. Scheduled sessions grade by how full they are.
     *
     * @return array{0: string, 1: string}
     */
    private function sessionStatus(?string $status, ?int $percent): array
    {
        if ($status === 'cancelled') {
            return ['Cancelled', 'red'];
        }

        if ($status === 'in_progress') {
            return ['In Progress', 'green'];
        }

        if ($status === 'completed') {
            return ['Completed', 'gray'];
        }

        if ($percent !== null && $percent >= 100) {
            return ['Full', 'red'];
        }

        if ($percent !== null && $percent >= 85) {
            return ['Almost Full', 'amber'];
        }

        if ($percent !== null && $percent < 60) {
            return ['Available', 'green'];
        }

        return ['Scheduled', 'blue'];
    }

    /**
     * Distinct trainers covering the upcoming sessions, default trainer first as fallback.
     *
     * @param  Collection<int, ClassSchedule>  $upcoming
     * @return array<int, array<string, mixed>>
     */
    private function trainers(GymClass $class, Collection $upcoming): array
    {
        $trainers = $upcoming
            ->map(fn (ClassSchedule $schedule) => $schedule->is_substitute && $schedule->substituteTrainer
                ? $schedule->substituteTrainer
                : $schedule->trainer)
            ->filter()
            ->unique('id')
            ->values();

        if ($trainers->isEmpty() && $class->default_trainer_id) {
            $default = $class->defaultTrainer;
            if ($default) {
                $trainers = collect([$default]);
            }
        }

        return $trainers->map(fn (User $trainer) => $this->person($trainer))->values()->all();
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

    /**
     * Human-readable booking rules built from the class type's real settings.
     *
     * @return array<int, string>
     */
    private function bookingRules(GymClass $class): array
    {
        $rules = [];

        if ($class->requires_booking) {
            $rules[] = 'Booking required to attend';

            if ((int) $class->booking_opens_hours > 0) {
                $rules[] = 'Bookings open '.$this->hoursPhrase((int) $class->booking_opens_hours).' before start';
            }

            if ((int) $class->booking_closes_hours > 0) {
                $rules[] = 'Bookings close '.$this->hoursPhrase((int) $class->booking_closes_hours).' before start';
            }
        } else {
            $rules[] = 'No booking needed';
        }

        if ((int) $class->cancellation_hours > 0) {
            $rules[] = 'Cancel up to '.$this->hoursPhrase((int) $class->cancellation_hours).' before start';
        }

        if ($class->allows_waitlist) {
            $rules[] = (int) $class->waitlist_max > 0
                ? 'Waitlist holds up to '.(int) $class->waitlist_max.' members'
                : 'Waitlist enabled';
        }

        if ($class->requires_membership) {
            $rules[] = 'Active membership required';
        }

        if ($class->allow_drop_in) {
            $rules[] = 'Drop-ins allowed'.((float) $class->drop_in_price > 0 ? ' at '.$class->formatted_drop_in_price : '');
        }

        return $rules;
    }

    private function hoursPhrase(int $hours): string
    {
        if ($hours > 0 && $hours % 24 === 0) {
            $days = intdiv($hours, 24);

            return $days.' '.($days === 1 ? 'day' : 'days');
        }

        return $hours.' '.($hours === 1 ? 'hour' : 'hours');
    }

    /**
     * Describes the recurrence of the next recurring session, if any.
     *
     * @param  Collection<int, ClassSchedule>  $upcoming
     */
    private function recurrenceSummary(Collection $upcoming): ?string
    {
        $recurring = $upcoming->first(fn (ClassSchedule $schedule) => $schedule->is_recurring);
        if (!$recurring) {
            return null;
        }

        $rule = strtoupper((string) $recurring->recurrence_rule);

        return match (true) {
            str_contains($rule, 'FREQ=DAILY') => 'Repeats daily',
            str_contains($rule, 'FREQ=WEEKLY') && str_contains($rule, 'INTERVAL=2') => 'Repeats every 2 weeks',
            str_contains($rule, 'FREQ=WEEKLY') => 'Repeats weekly',
            str_contains($rule, 'FREQ=MONTHLY') => 'Repeats monthly',
            default => 'Repeats on a schedule',
        };
    }

    /**
     * The sidebar notes: the long description, when a short one carries the overview.
     */
    private function notes(GymClass $class): ?string
    {
        if ($class->short_description && $class->description && $class->description !== $class->short_description) {
            return (string) $class->description;
        }

        return null;
    }

    private function categoryLabel(?string $category): ?string
    {
        if (!$category) {
            return null;
        }

        return self::CATEGORY_LABELS[strtolower($category)] ?? ucfirst($category);
    }

    private function normaliseColor(?string $color): string
    {
        $color = trim((string) $color);

        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1 ? strtoupper($color) : self::FALLBACK_COLOR;
    }
}
