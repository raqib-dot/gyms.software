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
 * Builds the payload for the React class schedule page (/gym/classes/schedule).
 *
 * The timetable, the panels underneath it and the four figures along the middle
 * all read class_schedules and class_bookings. Occupancy is confirmed and
 * attended bookings measured against the capacity set on the session, falling
 * back to the capacity on the class type when the session does not set one.
 */
class ClassSchedulePayload
{
    /** Bookings that count as a seat taken. */
    public const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Sessions in these states are drawn on the timetable but left out of the figures. */
    public const DEAD_STATUSES = ['cancelled'];

    /** Rows in the "Today's classes" panel before it links out to the day view. */
    private const TODAY_LIMIT = 6;

    /** Rows in the "Upcoming waitlist" panel. */
    private const WAITLIST_LIMIT = 5;

    /** Rows in the "Top performing classes" panel. */
    private const TOP_CLASS_LIMIT = 5;

    /** Rows in the "Trainer workload" panel. */
    private const WORKLOAD_LIMIT = 8;

    /** A session at or above this share of its capacity is flagged as nearly full. */
    private const NEARLY_FULL_AT = 80;

    /** Hours the week and day grids fall back to when nothing is scheduled. */
    private const DEFAULT_FIRST_HOUR = 6;

    private const DEFAULT_LAST_HOUR = 21;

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
        $timezone = $viewer->gym?->timezone;

        return [
            'meta' => [
                'title' => 'Class Schedule',
                'subtitle' => 'Your weekly timetable, who is taking each class and how many seats have gone.',
                'gym_name' => $viewer->gym?->name,
                'timezone' => $timezone,
                'timezone_note' => $timezone
                    ? 'All times are in your gym’s time zone ('.$timezone.').'
                    : 'All times are in your gym’s time zone.',
            ],
            'routes' => [
                'index' => route('classes.schedule'),
                'data' => route('classes.schedule.data'),
                'catalog' => route('classes.index'),
                'trainers' => route('classes.trainers'),
                'create_session' => route('classes.create-schedule'),
                'create_class' => route('classes.create'),
            ],
            'csrf' => csrf_token(),
            'permissions' => [
                'manage' => $viewer->can('manage-classes'),
                'create' => $viewer->can('create', GymClass::class),
            ],
            'filterOptions' => $this->filterOptions($gymId),
            'board' => $this->board($viewer, $query),
        ];
    }

    /**
     * The slice behind the arrows, the search box, the filters and the
     * week/day/month switch.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function board(User $viewer, array $query = []): array
    {
        $gymId = (int) $viewer->gym_id;
        $filters = $this->filters($query);
        $range = $this->range($filters);

        $sessions = $this->sessions($gymId, $range['grid_start'], $range['grid_end'], $filters);
        $inRange = $sessions->filter(fn (array $session) => $session['in_range']);
        $live = $inRange->reject(fn (array $session) => $session['is_cancelled']);

        $previous = $this->sessions($gymId, $range['previous_start'], $range['previous_end'], $filters)
            ->reject(fn (array $session) => $session['is_cancelled']);

        return [
            'filters' => $filters,
            'range' => [
                'view' => $range['view'],
                'start' => $range['start']->toDateString(),
                'end' => $range['end']->toDateString(),
                'label' => $range['label'],
                'short_label' => $range['short_label'],
                'previous' => $range['previous_anchor'],
                'next' => $range['next_anchor'],
                'today' => CarbonImmutable::now()->toDateString(),
                'is_current' => $range['is_current'],
            ],
            'days' => $range['days'],
            'timeRows' => $this->timeRows($range, $sessions),
            'sessions' => $sessions->values()->all(),
            'legend' => $this->legend($inRange),
            'metrics' => $this->metrics($range, $live, $previous),
            'todaysClasses' => $this->todaysClasses($gymId, $filters),
            'waitlist' => $this->waitlist($gymId, $filters),
            'topClasses' => $this->topClasses($live),
            'trainerWorkload' => $this->trainerWorkload($live),
        ];
    }

    // ── Filters and range ───────────────────────────────────────────────────

    /**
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

        // Redirects from saving a session, and the back link on a session page,
        // still point at ?week= (and older bookmarks at ?month=).
        $date = $string('date');
        if ($date === '') {
            $date = $string('week') !== '' ? $string('week') : $string('month');
        }

        return [
            'search' => Str::limit($string('search'), 80, ''),
            'trainer' => is_numeric($string('trainer')) ? (int) $string('trainer') : '',
            'class' => is_numeric($string('class')) ? (int) $string('class') : '',
            'location' => $string('location'),
            'view' => in_array($view, ['week', 'day', 'month'], true) ? $view : 'week',
            'date' => $date,
        ];
    }

    /**
     * Works out what the arrows move through, what the grid covers and what the
     * figures compare against.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function range(array $filters): array
    {
        $now = CarbonImmutable::now();
        $anchor = $now;

        if ($filters['date'] !== '') {
            try {
                $anchor = CarbonImmutable::parse($filters['date']);
            } catch (\Throwable) {
                $anchor = $now;
            }
        }

        return match ($filters['view']) {
            'day' => $this->dayRange($anchor, $now),
            'month' => $this->monthRange($anchor, $now),
            default => $this->weekRange($anchor, $now),
        };
    }

    /**
     * @return array<string, mixed>
     */
    private function weekRange(CarbonImmutable $anchor, CarbonImmutable $now): array
    {
        $start = $anchor->startOfWeek();
        $end = $start->endOfWeek();

        return [
            'view' => 'week',
            'start' => $start,
            'end' => $end,
            'grid_start' => $start,
            'grid_end' => $end,
            'previous_start' => $start->subWeek(),
            'previous_end' => $start->subSecond(),
            'previous_anchor' => $start->subWeek()->toDateString(),
            'next_anchor' => $start->addWeek()->toDateString(),
            'label' => $this->spanLabel($start, $end),
            'short_label' => $this->spanLabel($start, $end),
            'is_current' => $start->isSameDay($now->startOfWeek()),
            'days' => $this->days($start, $end, $now),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function dayRange(CarbonImmutable $anchor, CarbonImmutable $now): array
    {
        $start = $anchor->startOfDay();
        $end = $start->endOfDay();

        return [
            'view' => 'day',
            'start' => $start,
            'end' => $end,
            'grid_start' => $start,
            'grid_end' => $end,
            'previous_start' => $start->subDay(),
            'previous_end' => $start->subSecond(),
            'previous_anchor' => $start->subDay()->toDateString(),
            'next_anchor' => $start->addDay()->toDateString(),
            'label' => $start->format('l, M j, Y'),
            'short_label' => $start->format('D, M j'),
            'is_current' => $start->isSameDay($now),
            'days' => $this->days($start, $end, $now),
        ];
    }

    /**
     * The month grid runs from the Monday before the 1st to the Sunday after the
     * last day, so every row holds seven cells.
     *
     * @return array<string, mixed>
     */
    private function monthRange(CarbonImmutable $anchor, CarbonImmutable $now): array
    {
        $start = $anchor->startOfMonth();
        $end = $start->endOfMonth();
        $gridStart = $start->startOfWeek();
        $gridEnd = $end->endOfWeek();

        return [
            'view' => 'month',
            'start' => $start,
            'end' => $end,
            'grid_start' => $gridStart,
            'grid_end' => $gridEnd,
            'previous_start' => $start->subMonthNoOverflow(),
            'previous_end' => $start->subSecond(),
            'previous_anchor' => $start->subMonthNoOverflow()->toDateString(),
            'next_anchor' => $start->addMonthNoOverflow()->toDateString(),
            'label' => $start->format('F Y'),
            'short_label' => $start->format('M Y'),
            'is_current' => $start->isSameMonth($now),
            'days' => $this->days($gridStart, $gridEnd, $now, $start),
        ];
    }

    /**
     * One entry per column (week and day) or per grid cell (month).
     *
     * @return array<int, array<string, mixed>>
     */
    private function days(
        CarbonImmutable $from,
        CarbonImmutable $to,
        CarbonImmutable $now,
        ?CarbonImmutable $month = null,
    ): array {
        $days = [];
        $cursor = $from->startOfDay();
        $last = $to->startOfDay();

        while ($cursor->lessThanOrEqualTo($last)) {
            $days[] = [
                'date' => $cursor->toDateString(),
                'weekday' => $cursor->format('D'),
                'day' => $cursor->format('j'),
                'label' => $cursor->format('D j'),
                'long_label' => $cursor->format('l, M j'),
                'is_today' => $cursor->isSameDay($now),
                'is_weekend' => $cursor->isWeekend(),
                'is_outside' => $month !== null && ! $cursor->isSameMonth($month),
            ];

            $cursor = $cursor->addDay();
        }

        return $days;
    }

    private function spanLabel(CarbonImmutable $start, CarbonImmutable $end): string
    {
        if ($start->year !== $end->year) {
            return $start->format('M j, Y').' – '.$end->format('M j, Y');
        }

        return $start->format('M j').' – '.$end->format('M j, Y');
    }

    // ── Sessions ────────────────────────────────────────────────────────────

    /**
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
                'bookings as waitlist_total' => fn ($q) => $q->where('status', 'waitlisted'),
            ])
            ->orderBy('starts_at')
            ->get()
            ->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule, $filters));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return Builder<ClassSchedule>
     */
    private function scheduleQuery(int $gymId, array $filters): Builder
    {
        $query = ClassSchedule::query()->where('gym_id', $gymId);

        if ($filters['class'] !== '') {
            $query->where('gym_class_id', $filters['class']);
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
                ->orWhereHas('gymClass', fn ($inner) => $inner->where('name', 'like', $term))
                ->orWhereHas('trainer', fn ($inner) => $this->matchName($inner, $term))
                ->orWhereHas('substituteTrainer', fn ($inner) => $this->matchName($inner, $term)));
        }

        return $query;
    }

    /**
     * @param  Builder<User>  $query
     */
    private function matchName(Builder $query, string $term): void
    {
        $query->where(fn ($q) => $q
            ->where('first_name', 'like', $term)
            ->orWhere('last_name', 'like', $term)
            ->orWhere('name', 'like', $term));
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function sessionRow(ClassSchedule $schedule, array $filters): array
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
        $cancelled = in_array($schedule->status, self::DEAD_STATUSES, true);

        return [
            'id' => $schedule->id,
            'class_id' => $class?->id,
            'name' => $class?->name ?? 'Removed class',
            'color' => $this->normaliseColor($class?->color),
            'trainer' => $trainer?->full_name,
            'trainer_id' => $trainer?->id,
            'trainer_short' => $trainer ? $this->shortName($trainer) : null,
            'is_substitute' => (bool) $schedule->is_substitute,
            'date' => $starts?->toDateString(),
            'time_row' => $starts?->format('H:00'),
            'start_label' => $starts?->format('g:i A'),
            'end_label' => $ends?->format('g:i A'),
            'time_label' => $starts && $ends
                ? $starts->format('g:i A').' – '.$ends->format('g:i A')
                : $starts?->format('g:i A'),
            'location' => $schedule->location,
            'status' => $schedule->status,
            'is_cancelled' => $cancelled,
            'booked' => $booked,
            'waitlist' => (int) $schedule->waitlist_total,
            'capacity' => $capacity,
            'occupancy' => $occupancy,
            'flag' => $this->flag($cancelled, $booked, $capacity, $occupancy),
            'in_range' => $this->inRange($starts, $filters),
            'url' => route('classes.show-schedule', $schedule->id),
        ];
    }

    /**
     * Month grids show the days either side of the month; those cells are drawn
     * but must not reach the figures.
     *
     * @param  array<string, mixed>  $filters
     */
    private function inRange(?\DateTimeInterface $starts, array $filters): bool
    {
        if ($starts === null || $filters['view'] !== 'month') {
            return true;
        }

        $anchor = $filters['date'] !== ''
            ? CarbonImmutable::parse($filters['date'])
            : CarbonImmutable::now();

        return CarbonImmutable::instance($starts)->isSameMonth($anchor);
    }

    private function flag(bool $cancelled, int $booked, int $capacity, ?int $occupancy): ?string
    {
        if ($cancelled) {
            return 'cancelled';
        }

        if ($capacity > 0 && $booked >= $capacity) {
            return 'full';
        }

        return $occupancy !== null && $occupancy >= self::NEARLY_FULL_AT ? 'nearly_full' : null;
    }

    /**
     * Hour rows for the week and day grids. Anything scheduled outside the usual
     * opening hours pulls the grid open rather than being hidden.
     *
     * @param  array<string, mixed>  $range
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, string>>
     */
    private function timeRows(array $range, Collection $sessions): array
    {
        if ($range['view'] === 'month') {
            return [];
        }

        $hours = $sessions
            ->pluck('time_row')
            ->filter()
            ->map(fn (string $row) => (int) substr($row, 0, 2));

        $first = min(self::DEFAULT_FIRST_HOUR, $hours->min() ?? self::DEFAULT_FIRST_HOUR);
        $last = max(self::DEFAULT_LAST_HOUR, $hours->max() ?? self::DEFAULT_LAST_HOUR);

        return collect(range($first, $last))
            ->map(fn (int $hour) => [
                'id' => str_pad((string) $hour, 2, '0', STR_PAD_LEFT).':00',
                'label' => CarbonImmutable::createFromTime($hour)->format('g A'),
            ])
            ->all();
    }

    /**
     * The colour key, built from the classes on the grid.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, mixed>>
     */
    private function legend(Collection $sessions): array
    {
        return $sessions
            ->filter(fn (array $session) => $session['class_id'] !== null)
            ->groupBy('class_id')
            ->map(fn (Collection $group) => [
                'id' => $group->first()['class_id'],
                'label' => $group->first()['name'],
                'color' => $group->first()['color'],
                'sessions' => $group->count(),
            ])
            ->sortByDesc('sessions')
            ->values()
            ->all();
    }

    // ── Metrics ─────────────────────────────────────────────────────────────

    /**
     * The four figures under the grid. Each compares the visible range with the
     * one before it under the same filters, so the change is like-for-like.
     *
     * @param  array<string, mixed>  $range
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @param  Collection<int, array<string, mixed>>  $previous
     * @return array<int, array<string, mixed>>
     */
    private function metrics(array $range, Collection $sessions, Collection $previous): array
    {
        $window = match ($range['view']) {
            'day' => 'This day',
            'month' => 'This month',
            default => 'This week',
        };

        $bookings = (int) $sessions->sum('booked');
        $waiting = (int) $sessions->sum('waitlist');
        $occupancy = $this->averageOccupancy($sessions);
        $previousOccupancy = $this->averageOccupancy($previous);
        $studios = $sessions->pluck('location')->filter()->unique()->count();

        return [
            [
                'id' => 'bookings',
                'label' => 'Bookings',
                'window' => $window,
                'value' => $bookings,
                'foot' => 'Confirmed and attended',
                'change' => $this->change($bookings, (int) $previous->sum('booked')),
                'series' => $this->series($range, $sessions, fn (Collection $day) => (int) $day->sum('booked')),
            ],
            [
                'id' => 'occupancy',
                'label' => 'Average occupancy',
                'window' => $window,
                'value' => $occupancy === null ? '—' : $occupancy.'%',
                'foot' => $occupancy === null ? 'No capacity set' : 'Of the seats on offer',
                'change' => $occupancy === null || $previousOccupancy === null
                    ? null
                    : $this->change($occupancy, $previousOccupancy, 'points'),
                'series' => $this->series($range, $sessions, fn (Collection $day) => $this->averageOccupancy($day) ?? 0),
            ],
            [
                'id' => 'sessions',
                'label' => 'Classes scheduled',
                'window' => $window,
                'value' => $sessions->count(),
                'foot' => $studios > 0
                    ? 'Across '.$studios.' '.Str::plural('studio', $studios)
                    : 'No studio recorded',
                'change' => $this->change($sessions->count(), $previous->count()),
                'series' => $this->series($range, $sessions, fn (Collection $day) => $day->count()),
            ],
            [
                'id' => 'waitlist',
                'label' => 'On the waitlist',
                'window' => $window,
                'value' => $waiting,
                'foot' => $waiting > 0 ? 'Waiting on a seat' : 'Nobody waiting',
                'change' => $this->change($waiting, (int) $previous->sum('waitlist')),
                'series' => $this->series($range, $sessions, fn (Collection $day) => (int) $day->sum('waitlist')),
            ],
        ];
    }

    /**
     * One point per day of the visible range, for the line under each figure.
     *
     * @param  array<string, mixed>  $range
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @param  callable(Collection<int, array<string, mixed>>): int  $measure
     * @return array<int, array<string, mixed>>
     */
    private function series(array $range, Collection $sessions, callable $measure): array
    {
        $byDate = $sessions->groupBy('date');
        $points = [];
        $cursor = $range['start']->startOfDay();
        $last = $range['end']->startOfDay();

        while ($cursor->lessThanOrEqualTo($last)) {
            $date = $cursor->toDateString();
            $points[] = [
                'date' => $date,
                'label' => $cursor->format('D j M'),
                'value' => $measure($byDate->get($date, collect())),
            ];

            $cursor = $cursor->addDay();
        }

        return $points;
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

    // ── Panels ──────────────────────────────────────────────────────────────

    /**
     * Today's classes, whichever week the grid is showing.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function todaysClasses(int $gymId, array $filters): array
    {
        $today = CarbonImmutable::now();
        $rows = $this
            ->sessions(
                $gymId,
                $today->startOfDay(),
                $today->endOfDay(),
                array_merge($filters, ['view' => 'day', 'date' => $today->toDateString()]),
            )
            ->reject(fn (array $session) => $session['is_cancelled']);

        return [
            'date_label' => $today->format('l, M j'),
            'day_url' => route('classes.schedule', ['view' => 'day', 'date' => $today->toDateString()]),
            'total' => $rows->count(),
            'rows' => $rows->take(self::TODAY_LIMIT)->values()->all(),
        ];
    }

    /**
     * People waiting on a seat for a session that has not run yet. This reads
     * bookings rather than the denormalised waitlist_count, so the panel matches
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
            ->with(['gymClass:id,name,color', 'trainer:id,first_name,last_name,name'])
            ->orderBy('starts_at')
            ->limit(self::WAITLIST_LIMIT)
            ->get()
            ->map(fn (ClassSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => $schedule->gymClass?->name ?? 'Removed class',
                'color' => $this->normaliseColor($schedule->gymClass?->color),
                'when' => $schedule->starts_at?->format('D, M j').' · '.$schedule->starts_at?->format('g:i A'),
                'trainer' => $schedule->trainer?->full_name,
                'waiting' => (int) $counts->get($schedule->id, 0),
                'url' => route('classes.show-schedule', $schedule->id),
            ])
            ->all();
    }

    /**
     * Class types ranked by how full their sessions ran over the visible range.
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
                $occupancy = (int) round($group->avg('occupancy'));

                return [
                    'id' => $group->first()['class_id'],
                    'name' => $group->first()['name'],
                    'color' => $group->first()['color'],
                    'sessions' => $group->count(),
                    'occupancy' => $occupancy,
                    'booked' => (int) $group->sum('booked'),
                ];
            })
            ->sortByDesc('occupancy')
            ->take(self::TOP_CLASS_LIMIT)
            ->values()
            ->all();
    }

    /**
     * How the visible range's classes are spread across the trainers taking
     * them. Sessions nobody is down for are listed too, because those are the
     * ones that need covering.
     *
     * @param  Collection<int, array<string, mixed>>  $sessions
     * @return array<int, array<string, mixed>>
     */
    private function trainerWorkload(Collection $sessions): array
    {
        $rows = $sessions
            ->groupBy(fn (array $session) => $session['trainer_id'] ?? 0)
            ->map(fn (Collection $group, $trainerId) => [
                'id' => (int) $trainerId,
                'name' => $group->first()['trainer'] ?? 'No trainer assigned',
                'sessions' => $group->count(),
                'booked' => (int) $group->sum('booked'),
                'unassigned' => ((int) $trainerId) === 0,
            ])
            ->sortByDesc('sessions')
            ->take(self::WORKLOAD_LIMIT)
            ->values();

        $busiest = (int) ($rows->max('sessions') ?? 0);

        return $rows
            ->map(fn (array $row) => $row + [
                'share' => $busiest > 0 ? round($row['sessions'] / $busiest * 100, 1) : 0.0,
            ])
            ->all();
    }

    // ── Filter options ──────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function filterOptions(int $gymId): array
    {
        $classes = GymClass::query()
            ->where('gym_id', $gymId)
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'color'])
            ->map(fn (GymClass $class) => [
                'value' => (string) $class->id,
                'label' => $class->name,
                'color' => $this->normaliseColor($class->color),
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
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name', 'name'])
            ->map(fn (User $trainer) => [
                'value' => (string) $trainer->id,
                'label' => $trainer->full_name,
            ])
            ->all();

        return [
            'classes' => $classes,
            'trainers' => $trainers,
            'locations' => $locations,
        ];
    }

    // ── Small shared helpers ────────────────────────────────────────────────

    private function shortName(User $trainer): string
    {
        $first = trim((string) $trainer->first_name);

        return $first !== '' ? $first : $trainer->full_name;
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
