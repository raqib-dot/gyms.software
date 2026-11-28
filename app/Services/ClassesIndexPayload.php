<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\GymClass;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the payload for the React classes page (/gym/classes).
 *
 * Everything on the page is read from three tables the app already writes to:
 * gym_classes (the class types), class_schedules (the sessions on the timetable)
 * and class_bookings (who booked, who was waitlisted, who turned up). There is
 * no separate rooms table, so "location" is the free-text studio name staff type
 * on a session, and the filter only lists values that are actually in use.
 */
class ClassesIndexPayload
{
    /** Bookings that count towards a session being full. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Sessions in these states are excluded from occupancy and booking figures. */
    public const DEAD_STATUSES = ['cancelled'];

    /** Rows in the "Top performing classes" panel. */
    private const TOP_CLASS_LIMIT = 5;

    /** Rows in the "Upcoming waitlist" panel. */
    private const WAITLIST_LIMIT = 5;

    /** Class types listed in the table view. */
    private const CLASS_TYPE_LIMIT = 100;

    /** Categories the create/edit forms offer, so they read back the same way. */
    private const CATEGORY_LABELS = [
        'cardio' => 'Cardio',
        'strength' => 'Strength',
        'yoga' => 'Yoga',
        'pilates' => 'Pilates',
        'hiit' => 'HIIT',
        'spinning' => 'Spinning',
        'other' => 'Other',
    ];

    /** Occupancy bands used by the utilisation panel and the session bars. */
    private const BANDS = [
        ['id' => 'excellent', 'label' => 'Excellent', 'range' => '80%+', 'min' => 80],
        ['id' => 'good', 'label' => 'Good', 'range' => '60-79%', 'min' => 60],
        ['id' => 'moderate', 'label' => 'Moderate', 'range' => '40-59%', 'min' => 40],
        ['id' => 'low', 'label' => 'Low', 'range' => 'Under 40%', 'min' => 0],
    ];

    /** Fallback when a class type has no colour saved. */
    private const FALLBACK_COLOR = '#3b82f6';

    /**
     * The full first-paint payload.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $query = []): array
    {
        $gymId = (int) $viewer->gym_id;

        return [
            'meta' => [
                'title' => 'Classes',
                'subtitle' => 'Manage weekly class bookings and keep your schedule running smoothly.',
                'gym_name' => $viewer->gym?->name,
                'timezone' => $viewer->gym?->timezone,
            ],
            'routes' => [
                'index' => route('classes.index'),
                'data' => route('classes.data'),
                'schedule' => route('classes.schedule'),
                'trainers' => route('classes.trainers'),
                'create' => route('classes.create'),
                'create_session' => route('classes.create-schedule'),
            ],
            'csrf' => csrf_token(),
            'permissions' => [
                'create' => $viewer->can('create', GymClass::class),
                'manage' => $viewer->can('manage-classes'),
            ],
            'filterOptions' => $this->filterOptions($gymId),
            'board' => $this->board($viewer, $query),
        ];
    }

    /**
     * The slice behind the week arrows, the filters and the view toggle.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function board(User $viewer, array $query = []): array
    {
        $gymId = (int) $viewer->gym_id;
        $filters = $this->filters($query);
        $week = $this->week($filters['week']);

        $sessions = $this->sessions($gymId, $week['start'], $week['end'], $filters);
        $previous = $this->sessions($gymId, $week['start']->subWeek(), $week['start']->subSecond(), $filters);

        $live = $sessions->reject(fn (array $session) => $session['is_cancelled']);

        return [
            'filters' => $filters,
            'week' => [
                'start' => $week['start']->toDateString(),
                'end' => $week['end']->toDateString(),
                'label' => $this->weekLabel($week['start'], $week['end']),
                'previous' => $week['start']->subWeek()->toDateString(),
                'next' => $week['start']->addWeek()->toDateString(),
                'current' => CarbonImmutable::now()->startOfWeek()->toDateString(),
                'is_current' => $week['start']->isSameDay(CarbonImmutable::now()->startOfWeek()),
            ],
            'days' => $this->days($week['start']),
            'timeRows' => $this->timeRows($live),
            'sessions' => $sessions->values()->all(),
            'metrics' => $this->metrics($gymId, $filters, $live, $previous->reject(fn (array $s) => $s['is_cancelled'])),
            'waitlist' => $this->waitlist($gymId, $filters),
            'topClasses' => $this->topClasses($live),
            'utilisation' => $this->utilisation($live),
            'legend' => $this->legend($sessions),
            'classTypes' => $this->classTypes($gymId, $filters),
        ];
    }

    /**
     * Normalise the query string into the filters the page understands.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    private function filters(array $query): array
    {
        $string = function (string $key) use ($query): string {
            $value = $query[$key] ?? '';

            return is_scalar($value) ? trim((string) $value) : '';
        };

        $view = $string('view');
        $table = $string('table');

        return [
            'search' => Str::limit($string('search'), 80, ''),
            'category' => $string('category'),
            'trainer' => is_numeric($string('trainer')) ? (int) $string('trainer') : '',
            'location' => $string('location'),
            'week' => $string('week'),
            'view' => in_array($view, ['calendar', 'table'], true) ? $view : 'calendar',
            'table' => in_array($table, ['sessions', 'types'], true) ? $table : 'sessions',
        ];
    }

    /**
     * @return array{start: CarbonImmutable, end: CarbonImmutable}
     */
    private function week(string $input): array
    {
        $anchor = CarbonImmutable::now();

        if ($input !== '') {
            try {
                $anchor = CarbonImmutable::parse($input);
            } catch (\Throwable) {
                $anchor = CarbonImmutable::now();
            }
        }

        $start = $anchor->startOfWeek();

        return ['start' => $start, 'end' => $start->endOfWeek()];
    }

    private function weekLabel(CarbonImmutable $start, CarbonImmutable $end): string
    {
        if ($start->year !== $end->year) {
            return $start->format('M j, Y').' – '.$end->format('M j, Y');
        }

        return $start->format('M j').' – '.$end->format('M j, Y');
    }

    /**
     * The seven column headers, with today flagged so the calendar can mark it.
     *
     * @return array<int, array<string, mixed>>
     */
    private function days(CarbonImmutable $start): array
    {
        $today = CarbonImmutable::now()->startOfDay();

        return collect(range(0, 6))
            ->map(function (int $offset) use ($start, $today) {
                $day = $start->addDays($offset);

                return [
                    'date' => $day->toDateString(),
                    'weekday' => strtoupper($day->format('D')),
                    'day' => $day->format('j'),
                    'label' => $day->format('M j'),
                    'is_today' => $day->isSameDay($today),
                    'is_weekend' => $day->isWeekend(),
                ];
            })
            ->all();
    }

    /**
     * Hour slots that actually hold a session, so an empty afternoon does not
     * pad the calendar with rows nobody uses.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, string>>
     */
    private function timeRows(Collection $sessions): array
    {
        return $sessions
            ->pluck('time_row')
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $row) => [
                'id' => $row,
                'label' => CarbonImmutable::createFromFormat('H:i', $row)->format('g:i A'),
            ])
            ->all();
    }

    /**
     * Every session in the range, already shaped for the calendar and the table.
     *
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function sessions(int $gymId, CarbonImmutable $from, CarbonImmutable $to, array $filters): Collection
    {
        return $this->scheduleQuery($gymId, $filters)
            ->whereBetween('starts_at', [$from, $to])
            ->with([
                'gymClass:id,name,category,color,max_capacity,duration_minutes',
                'trainer:id,first_name,last_name,name',
                'substituteTrainer:id,first_name,last_name,name',
            ])
            ->withCount([
                'bookings as booked_total' => fn ($q) => $q->whereIn('status', self::BOOKED_STATUSES),
                'bookings as attended_total' => fn ($q) => $q->where('status', 'attended'),
                'bookings as waitlist_total' => fn ($q) => $q->where('status', 'waitlisted'),
            ])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ClassSchedule>
     */
    private function scheduleQuery(int $gymId, array $filters): Builder
    {
        $query = ClassSchedule::query()->where('gym_id', $gymId);

        if ($filters['category'] !== '') {
            $query->whereHas('gymClass', fn ($q) => $q->where('category', $filters['category']));
        }

        if ($filters['trainer'] !== '') {
            $query->where(fn ($q) => $q
                ->where('trainer_id', $filters['trainer'])
                ->orWhere('substitute_trainer_id', $filters['trainer']));
        }

        if ($filters['location'] !== '') {
            $query->where('location', $filters['location']);
        }

        if ($filters['search'] !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q
                ->where('location', 'like', $term)
                ->orWhereHas('gymClass', fn ($inner) => $inner
                    ->where('name', 'like', $term)
                    ->orWhere('category', 'like', $term)));
        }

        return $query;
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(ClassSchedule $schedule): array
    {
        $class = $schedule->gymClass;
        $capacity = (int) ($schedule->max_capacity ?? $class?->max_capacity ?? 0);
        $booked = (int) $schedule->booked_total;
        $occupancy = $capacity > 0 ? (int) round($booked / $capacity * 100) : null;
        $trainer = $schedule->is_substitute && $schedule->substituteTrainer
            ? $schedule->substituteTrainer
            : $schedule->trainer;
        $starts = $schedule->starts_at;
        $ends = $schedule->ends_at;

        return [
            'id' => $schedule->id,
            'class_id' => $class?->id,
            'name' => $class?->name ?? 'Removed class',
            'category' => $class?->category,
            'category_label' => $this->categoryLabel($class?->category),
            'color' => $this->normaliseColor($class?->color),
            'trainer' => $trainer?->full_name,
            'is_substitute' => (bool) $schedule->is_substitute,
            'date' => $starts?->toDateString(),
            'time_row' => $starts?->format('H:00'),
            'start_label' => $starts?->format('g:i A'),
            'end_label' => $ends?->format('g:i A'),
            'duration_minutes' => (int) ($schedule->duration_minutes ?? $class?->duration_minutes ?? 0),
            'location' => $schedule->location,
            'status' => $schedule->status,
            'status_label' => $this->statusLabel($schedule->status),
            'is_cancelled' => in_array($schedule->status, self::DEAD_STATUSES, true),
            'booked' => $booked,
            'attended' => (int) $schedule->attended_total,
            'waitlist' => (int) $schedule->waitlist_total,
            'capacity' => $capacity,
            'occupancy' => $occupancy,
            'band' => $this->band($occupancy),
            'url' => route('classes.show-schedule', $schedule->id),
            'class_url' => $class ? route('classes.show', $class->id) : null,
        ];
    }

    /**
     * The four cards along the top. Each one compares the visible week with the
     * week before it under the same filters, so the change is like-for-like.
     *
     * @param  array<string, mixed>  $filters
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @param  Collection<int, array<string, mixed>>  $previous
     * @return array<int, array<string, mixed>>
     */
    private function metrics(int $gymId, array $filters, Collection $sessions, Collection $previous): array
    {
        $types = GymClass::query()->where('gym_id', $gymId);

        if ($filters['category'] !== '') {
            $types->where('category', $filters['category']);
        }

        if ($filters['search'] !== '') {
            $types->where('name', 'like', '%'.$filters['search'].'%');
        }

        $activeTypes = (clone $types)->where('is_active', true)->count();
        $inactiveTypes = (clone $types)->where('is_active', false)->count();

        $bookings = $sessions->sum('booked');
        $previousBookings = $previous->sum('booked');
        $studios = $sessions->pluck('location')->filter()->unique()->count();
        $occupancy = $this->averageOccupancy($sessions);
        $previousOccupancy = $this->averageOccupancy($previous);

        return [
            [
                'id' => 'classes',
                'label' => 'Total classes',
                'value' => $activeTypes,
                'foot' => $inactiveTypes > 0
                    ? $inactiveTypes.' more switched off'
                    : 'All class types are on',
                'change' => null,
            ],
            [
                'id' => 'sessions',
                'label' => "This week's sessions",
                'value' => $sessions->count(),
                'foot' => $studios > 0
                    ? 'Across '.$studios.' '.Str::plural('studio', $studios)
                    : 'No studio recorded',
                'change' => $this->change($sessions->count(), $previous->count()),
            ],
            [
                'id' => 'bookings',
                'label' => 'Weekly bookings',
                'value' => $bookings,
                'foot' => 'Confirmed and attended',
                'change' => $this->change($bookings, $previousBookings),
            ],
            [
                'id' => 'occupancy',
                'label' => 'Average occupancy',
                'value' => $occupancy === null ? '—' : $occupancy.'%',
                'foot' => $occupancy === null ? 'No capacity set' : 'Of the seats on offer',
                'change' => $occupancy === null || $previousOccupancy === null
                    ? null
                    : $this->change($occupancy, $previousOccupancy, 'points'),
            ],
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $sessions
     */
    private function averageOccupancy(Collection $sessions): ?int
    {
        $measured = $sessions->filter(fn (array $session) => $session['occupancy'] !== null);

        if ($measured->isEmpty()) {
            return null;
        }

        return (int) round($measured->avg('occupancy'));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function change(int $current, int $previous, string $unit = 'percent'): ?array
    {
        if ($previous === 0 && $current === 0) {
            return null;
        }

        if ($unit === 'points') {
            $delta = $current - $previous;

            return [
                'direction' => $delta === 0 ? 'flat' : ($delta > 0 ? 'up' : 'down'),
                'label' => ($delta > 0 ? '+' : '').$delta.' pts',
            ];
        }

        if ($previous === 0) {
            return ['direction' => 'up', 'label' => 'Up from none'];
        }

        $percent = (int) round(($current - $previous) / $previous * 100);

        return [
            'direction' => $percent === 0 ? 'flat' : ($percent > 0 ? 'up' : 'down'),
            'label' => ($percent > 0 ? '+' : '').$percent.'%',
        ];
    }

    /**
     * People waiting on a seat for a session that has not run yet. This reads
     * bookings rather than the denormalised waitlist_count so the panel matches
     * the names on the session page.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function waitlist(int $gymId, array $filters): array
    {
        $scheduleIds = $this->scheduleQuery($gymId, $filters)
            ->where('starts_at', '>=', CarbonImmutable::now())
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->pluck('id');

        if ($scheduleIds->isEmpty()) {
            return [];
        }

        $counts = ClassBooking::query()
            ->where('gym_id', $gymId)
            ->whereIn('class_schedule_id', $scheduleIds)
            ->where('status', 'waitlisted')
            ->selectRaw('class_schedule_id, count(*) as waiting')
            ->groupBy('class_schedule_id')
            ->pluck('waiting', 'class_schedule_id');

        if ($counts->isEmpty()) {
            return [];
        }

        return ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereIn('id', $counts->keys())
            ->with(['gymClass:id,name,color,category', 'trainer:id,first_name,last_name,name'])
            ->orderBy('starts_at')
            ->limit(self::WAITLIST_LIMIT)
            ->get()
            ->map(fn (ClassSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => $schedule->gymClass?->name ?? 'Removed class',
                'color' => $this->normaliseColor($schedule->gymClass?->color),
                'when' => $schedule->starts_at?->format('M j, g:i A'),
                'trainer' => $schedule->trainer?->full_name,
                'waiting' => (int) $counts->get($schedule->id, 0),
                'url' => route('classes.show-schedule', $schedule->id),
            ])
            ->all();
    }

    /**
     * Class types ranked by how full their sessions ran this week.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, mixed>>
     */
    private function topClasses(Collection $sessions): array
    {
        return $sessions
            ->filter(fn (array $session) => $session['class_id'] !== null && $session['occupancy'] !== null)
            ->groupBy('class_id')
            ->map(function (Collection $group) {
                $first = $group->first();
                $occupancy = (int) round($group->avg('occupancy'));

                return [
                    'id' => $first['class_id'],
                    'name' => $first['name'],
                    'color' => $first['color'],
                    'trainer' => $group->pluck('trainer')->filter()->unique()->count() === 1
                        ? $group->pluck('trainer')->filter()->first()
                        : null,
                    'sessions' => $group->count(),
                    'occupancy' => $occupancy,
                    'band' => $this->band($occupancy),
                    'booked' => (int) round($group->avg('booked')),
                    'capacity' => (int) round($group->avg('capacity')),
                    'url' => $first['class_url'],
                ];
            })
            ->sortByDesc('occupancy')
            ->take(self::TOP_CLASS_LIMIT)
            ->values()
            ->all();
    }

    /**
     * How the week's sessions fall across the occupancy bands.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<string, mixed>
     */
    private function utilisation(Collection $sessions): array
    {
        $measured = $sessions->filter(fn (array $session) => $session['occupancy'] !== null);
        $total = $measured->count();

        return [
            'average' => $this->averageOccupancy($measured),
            'measured' => $total,
            'unmeasured' => $sessions->count() - $total,
            'bands' => collect(self::BANDS)
                ->map(function (array $band) use ($measured, $total) {
                    $count = $measured->where('band', $band['id'])->count();

                    return $band + [
                        'count' => $count,
                        'share' => $total > 0 ? round($count / $total * 100, 1) : 0.0,
                    ];
                })
                ->all(),
        ];
    }

    /**
     * The colour key, built from the categories this week actually uses.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, mixed>>
     */
    private function legend(Collection $sessions): array
    {
        return $sessions
            ->groupBy(fn (array $session) => $session['category'] ?? 'uncategorised')
            ->map(fn (Collection $group, string $key) => [
                'key' => $key,
                'label' => $key === 'uncategorised' ? 'No category' : $this->categoryLabel($key),
                'color' => $group->first()['color'],
                'sessions' => $group->count(),
            ])
            ->sortByDesc('sessions')
            ->values()
            ->all();
    }

    /**
     * The class types behind the timetable, for the table view.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function classTypes(int $gymId, array $filters): array
    {
        $query = GymClass::query()
            ->where('gym_id', $gymId)
            ->withCount([
                'schedules as upcoming_sessions' => fn ($q) => $q
                    ->where('starts_at', '>=', CarbonImmutable::now())
                    ->whereNotIn('status', self::DEAD_STATUSES),
            ]);

        if ($filters['category'] !== '') {
            $query->where('category', $filters['category']);
        }

        if ($filters['search'] !== '') {
            $term = '%'.$filters['search'].'%';
            $query->where(fn ($q) => $q->where('name', 'like', $term)->orWhere('description', 'like', $term));
        }

        if ($filters['trainer'] !== '') {
            $query->whereHas('schedules', fn ($q) => $q
                ->where('trainer_id', $filters['trainer'])
                ->orWhere('substitute_trainer_id', $filters['trainer']));
        }

        return $query
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->limit(self::CLASS_TYPE_LIMIT)
            ->get()
            ->map(fn (GymClass $class) => [
                'id' => $class->id,
                'name' => $class->name,
                'category' => $class->category,
                'category_label' => $this->categoryLabel($class->category),
                'color' => $this->normaliseColor($class->color),
                'duration_minutes' => (int) $class->duration_minutes,
                'capacity' => $class->max_capacity ? (int) $class->max_capacity : null,
                'requires_booking' => (bool) $class->requires_booking,
                'allows_waitlist' => (bool) $class->allows_waitlist,
                'is_active' => (bool) $class->is_active,
                'upcoming_sessions' => (int) $class->upcoming_sessions,
                'url' => route('classes.show', $class->id),
                'edit_url' => route('classes.edit', $class->id),
                'delete_url' => route('classes.destroy', $class->id),
            ])
            ->all();
    }

    /**
     * Filter values, each limited to what this gym has on file.
     *
     * @return array<string, mixed>
     */
    private function filterOptions(int $gymId): array
    {
        $categories = GymClass::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('category')
            ->where('category', '!=', '')
            ->distinct()
            ->orderBy('category')
            ->pluck('category')
            ->map(fn (string $category) => [
                'value' => $category,
                'label' => $this->categoryLabel($category),
            ])
            ->all();

        $locations = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->orderBy('location')
            ->pluck('location')
            ->map(fn (string $location) => ['value' => $location, 'label' => $location])
            ->all();

        $teaching = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('trainer_id')
            ->distinct()
            ->pluck('trainer_id');

        $trainers = User::query()
            ->where('gym_id', $gymId)
            ->where(fn ($q) => $q
                ->where('role', User::ROLE_GYM_COACH)
                ->orWhereIn('id', $teaching))
            ->orderBy('first_name')
            ->get(['id', 'first_name', 'last_name', 'name'])
            ->map(fn (User $trainer) => [
                'value' => (string) $trainer->id,
                'label' => $trainer->full_name,
            ])
            ->all();

        return [
            'categories' => $categories,
            'trainers' => $trainers,
            'locations' => $locations,
        ];
    }

    private function categoryLabel(?string $category): ?string
    {
        if ($category === null || $category === '') {
            return null;
        }

        return self::CATEGORY_LABELS[strtolower($category)] ?? Str::headline($category);
    }

    private function statusLabel(?string $status): string
    {
        return match ($status) {
            'scheduled' => 'Scheduled',
            'in_progress' => 'Running now',
            'completed' => 'Finished',
            'cancelled' => 'Cancelled',
            default => Str::headline((string) $status),
        };
    }

    private function band(?int $occupancy): ?string
    {
        if ($occupancy === null) {
            return null;
        }

        foreach (self::BANDS as $band) {
            if ($occupancy >= $band['min']) {
                return $band['id'];
            }
        }

        return 'low';
    }

    /**
     * Class colours are staff-entered, so anything that is not a plain hex value
     * is dropped rather than piped into a style attribute.
     */
    private function normaliseColor(?string $color): string
    {
        $color = trim((string) $color);

        return preg_match('/^#[0-9a-fA-F]{3,8}$/', $color) === 1 ? $color : self::FALLBACK_COLOR;
    }
}
