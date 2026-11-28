<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\GymClass;
use App\Models\User;
use Carbon\CarbonImmutable;

/**
 * Everything the React edit-class page (/gym/classes/{class}/edit) needs, in one JSON blob.
 */
class ClassEditPayload
{
    /** Bookings that count towards a session being full. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** The sidebar statistics look back this many days. */
    private const STATS_WINDOW_DAYS = 30;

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
    private const FALLBACK_COLOR = '#3B82F6';

    /**
     * @return array<string, mixed>
     */
    public function build(User $viewer, GymClass $class): array
    {
        $gymId = (int) $viewer->gym_id;

        return [
            'class' => $this->classDetails($class),
            'trainers' => $this->trainers(
                $gymId,
                $class->default_trainer_id ? (int) $class->default_trainer_id : null,
            ),
            'categories' => $this->categories(),
            'difficulties' => [
                ['value' => 'all', 'label' => 'All levels'],
                ['value' => 'beginner', 'label' => 'Beginner'],
                ['value' => 'intermediate', 'label' => 'Intermediate'],
                ['value' => 'advanced', 'label' => 'Advanced'],
            ],
            'tagSuggestions' => $this->tagSuggestions($gymId),
            'stats' => $this->stats($class, CarbonImmutable::now()),
            'recurrence' => $this->recurrenceSummary($class),
            'bookingOptions' => [
                'cancellation' => $this->hourOptions((int) $class->cancellation_hours, 'No cancellation window'),
                'cutoff' => $this->hourOptions((int) $class->booking_closes_hours, 'Up to start time'),
            ],
            'permissions' => [
                'canDelete' => $viewer->can('delete', $class),
            ],
            'urls' => [
                'update' => route('classes.update', $class),
                'destroy' => route('classes.destroy', $class),
                'show' => route('classes.show', $class),
                'index' => route('classes.index'),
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
            'reference' => 'CT-'.str_pad((string) $class->id, 4, '0', STR_PAD_LEFT),
            'name' => (string) $class->name,
            'category' => (string) ($class->category ?? ''),
            'categoryLabel' => $this->categoryLabel($class->category),
            'default_trainer_id' => $class->default_trainer_id,
            'color' => $this->normaliseColor($class->color),
            'duration_minutes' => $class->duration_minutes,
            'max_capacity' => $class->max_capacity,
            'location' => (string) ($class->location ?? ''),
            'difficulty_level' => (string) ($class->difficulty_level ?? ''),
            'tags' => array_values(array_filter((array) ($class->tags ?? []), 'is_string')),
            'description' => (string) ($class->description ?? ''),
            'requires_booking' => (bool) $class->requires_booking,
            'allows_waitlist' => (bool) $class->allows_waitlist,
            'is_active' => (bool) $class->is_active,
            'is_visible' => (bool) $class->is_visible,
            'cancellation_hours' => (int) $class->cancellation_hours,
            'booking_closes_hours' => (int) $class->booking_closes_hours,
        ];
    }

    /**
     * The gym's coaches, plus the class type's current default instructor. A
     * coach made manager or front desk stays on it; left out of the list, the
     * form showed "Unassigned" while still saving them.
     *
     * @return array<int, array<string, mixed>>
     */
    private function trainers(int $gymId, ?int $currentTrainerId = null): array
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
     * @return array<int, array<string, string>>
     */
    private function categories(): array
    {
        return collect(self::CATEGORY_LABELS)
            ->map(fn (string $label, string $value) => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * Tags already used on this gym's class types, offered as suggestions.
     *
     * @return array<int, string>
     */
    private function tagSuggestions(int $gymId): array
    {
        return GymClass::where('gym_id', $gymId)
            ->whereNotNull('tags')
            ->pluck('tags')
            ->flatten()
            ->filter(fn ($tag) => is_string($tag) && $tag !== '')
            ->unique()
            ->sort()
            ->values()
            ->all();
    }

    /**
     * The four sidebar tiles, from real bookings over the last 30 days.
     *
     * @return array<string, mixed>
     */
    private function stats(GymClass $class, CarbonImmutable $now): array
    {
        $windowStart = $now->subDays(self::STATS_WINDOW_DAYS);

        // Every booking on a session that started (or starts) inside the window.
        $byStatus = ClassBooking::query()
            ->whereHas('classSchedule', fn ($q) => $q
                ->where('gym_class_id', $class->id)
                ->whereBetween('starts_at', [$windowStart, $now->addDays(1)]))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        // Attendance is judged only on sessions that have already started.
        $pastByStatus = ClassBooking::query()
            ->whereHas('classSchedule', fn ($q) => $q
                ->where('gym_class_id', $class->id)
                ->whereBetween('starts_at', [$windowStart, $now]))
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $bookings = (int) $byStatus->only(self::BOOKED_STATUSES)->sum();
        $cancelled = (int) ($byStatus['cancelled'] ?? 0);
        $attended = (int) ($pastByStatus['attended'] ?? 0);
        $noShow = (int) ($pastByStatus['no_show'] ?? 0);

        return [
            'windowLabel' => 'Last '.self::STATS_WINDOW_DAYS.' Days',
            'bookings' => $bookings,
            'attendancePercent' => ($attended + $noShow) > 0
                ? (int) round($attended / ($attended + $noShow) * 100)
                : null,
            'waitlist' => (int) ($byStatus['waitlisted'] ?? 0),
            'cancellationPercent' => ($bookings + $cancelled) > 0
                ? (int) round($cancelled / ($bookings + $cancelled) * 100)
                : null,
        ];
    }

    /**
     * Recurrence lives on the scheduled sessions, not the class type; describe the
     * next recurring session so the sidebar reflects what is really on the timetable.
     */
    private function recurrenceSummary(GymClass $class): ?string
    {
        $recurring = ClassSchedule::query()
            ->where('gym_class_id', $class->id)
            ->where('starts_at', '>=', now())
            ->where('is_recurring', true)
            ->orderBy('starts_at')
            ->first(['id', 'recurrence_rule']);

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
     * Select options for an hours-before setting, always including the saved value.
     *
     * @return array<int, array<string, mixed>>
     */
    private function hourOptions(int $current, string $zeroLabel): array
    {
        $hours = [0, 1, 2, 4, 6, 12, 24, 48];
        if (!in_array($current, $hours, true)) {
            $hours[] = $current;
            sort($hours);
        }

        return array_map(fn (int $value) => [
            'value' => $value,
            'label' => $value === 0 ? $zeroLabel : $this->hoursPhrase($value).' before',
        ], $hours);
    }

    private function hoursPhrase(int $hours): string
    {
        if ($hours > 0 && $hours % 24 === 0) {
            $days = intdiv($hours, 24);

            return $days.' '.($days === 1 ? 'day' : 'days');
        }

        return $hours.' '.($hours === 1 ? 'hour' : 'hours');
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
