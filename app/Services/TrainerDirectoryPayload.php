<?php

namespace App\Services;

use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Feedback;
use App\Models\GymClass;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

/**
 * Builds the payload for the React trainers page (/gym/classes/trainers).
 *
 * Every number here is read from a table the app already writes to: users for
 * the trainer records, class_schedules for the timetable, class_bookings for
 * who turned up and feedback for the star ratings. There is no rota, payroll or
 * review table in this codebase, so nothing on this page reports shifts, pay or
 * written reviews.
 */
class TrainerDirectoryPayload
{
    /** Bookings that count as a seat taken. */
    private const BOOKED_STATUSES = ['confirmed', 'attended'];

    /** Sessions in these states are left out of every figure. */
    private const DEAD_STATUSES = ['cancelled'];

    /** How far ahead the "next session" lookup and the detail list read. */
    private const UPCOMING_WINDOW_DAYS = 28;

    /** Sessions listed under a trainer when their card is opened. */
    private const UPCOMING_LIST_LIMIT = 6;

    /**
     * The trainer a session belongs to. A covered session counts towards the
     * trainer standing in, not the one who was booked to take it.
     */
    private const TRAINER_KEY_SQL = 'CASE WHEN is_substitute = 1 AND substitute_trainer_id IS NOT NULL'
        .' THEN substitute_trainer_id ELSE trainer_id END';

    /** Sort options, in the order the dropdown lists them. */
    private const SORTS = [
        'name' => 'Name A–Z',
        'name_desc' => 'Name Z–A',
        'sessions' => 'Most sessions this week',
        'rating' => 'Highest rated',
        'members' => 'Most members',
    ];

    /** Availability options, all worked out from this week's timetable. */
    private const AVAILABILITY = [
        'teaching_today' => 'Teaching today',
        'free_today' => 'Free today',
        'free_week' => 'Nothing this week',
    ];

    /** Status options. */
    private const STATUSES = [
        'active' => 'Active',
        'inactive' => 'Inactive',
        'pending' => 'Awaiting approval',
    ];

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
                'title' => 'Trainers',
                'subtitle' => 'Who teaches here, what they have on this week and how full their classes run.',
                'gym_name' => $viewer->gym?->name,
            ],
            'routes' => [
                'index' => route('classes.trainers'),
                'data' => route('classes.trainers.data'),
                'schedule' => route('classes.schedule'),
                'classes' => route('classes.index'),
                'staff' => $viewer->isGymOwner() || $viewer->isSoftwareAdmin() ? route('settings.staff') : null,
            ],
            'csrf' => csrf_token(),
            'filterOptions' => $this->filterOptions($gymId),
            'board' => $this->board($viewer, $query),
        ];
    }

    /**
     * The slice behind the search box, the filters and the sort dropdown.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function board(User $viewer, array $query = []): array
    {
        $gymId = (int) $viewer->gym_id;
        $filters = $this->filters($query);

        $now = CarbonImmutable::now();
        $weekStart = $now->startOfWeek();
        $weekEnd = $weekStart->endOfWeek();

        $trainers = $this->trainers($gymId);
        $ids = $trainers->pluck('id')->all();

        $thisWeek = $this->sessionsByTrainer($gymId, $ids, $weekStart, $weekEnd);
        $lastWeek = $this->sessionsByTrainer($gymId, $ids, $weekStart->subWeek(), $weekStart->subSecond());
        $upcoming = $this->upcomingByTrainer($gymId, $ids, $now);
        $upcomingTotals = $this->upcomingTotals($gymId, $ids, $now);
        $memberCounts = $this->memberCounts($gymId, $ids);
        $ratings = $this->ratings($gymId, $ids);
        $classesTaught = $this->classesTaught($gymId, $ids);

        $rows = $trainers
            ->map(fn (User $trainer) => $this->trainerRow(
                $trainer,
                $weekStart,
                $now,
                $thisWeek->get($trainer->id, collect()),
                $upcoming->get($trainer->id, collect()),
                (int) ($upcomingTotals[$trainer->id] ?? 0),
                (int) ($memberCounts[$trainer->id] ?? 0),
                $ratings[$trainer->id] ?? null,
                $classesTaught->get($trainer->id, collect()),
            ))
            ->values();

        $visible = $this->sort($this->apply($rows, $filters), $filters['sort']);
        $visibleIds = $visible->pluck('id')->all();

        return [
            'filters' => $filters,
            'week' => [
                'start' => $weekStart->toDateString(),
                'end' => $weekEnd->toDateString(),
                'label' => $this->weekLabel($weekStart, $weekEnd),
                'days' => $this->weekDays($weekStart, $now),
            ],
            'metrics' => $this->metrics(
                $visible,
                $this->weekSessionCount($lastWeek, $visibleIds),
                $this->weekOccupancy($lastWeek, $visibleIds),
            ),
            'trainers' => $visible->all(),
            'total' => $rows->count(),
        ];
    }

    // ── Filters ─────────────────────────────────────────────────────────────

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

        $status = $string('status');
        $availability = $string('availability');
        $sort = $string('sort');
        $view = $string('view');

        return [
            'search' => Str::limit($string('search'), 80, ''),
            'status' => array_key_exists($status, self::STATUSES) ? $status : '',
            'specialty' => Str::limit($string('specialty'), 60, ''),
            'availability' => array_key_exists($availability, self::AVAILABILITY) ? $availability : '',
            'class' => is_numeric($string('class')) ? (int) $string('class') : '',
            'sort' => array_key_exists($sort, self::SORTS) ? $sort : 'name',
            'view' => $view === 'list' ? 'list' : 'grid',
        ];
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, mixed>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function apply(Collection $rows, array $filters): Collection
    {
        if ($filters['search'] !== '') {
            $term = mb_strtolower($filters['search']);
            $rows = $rows->filter(function (array $row) use ($term) {
                $haystack = mb_strtolower(implode(' ', array_filter([
                    $row['name'],
                    $row['email'],
                    implode(' ', $row['specialties']),
                ])));

                return str_contains($haystack, $term);
            });
        }

        if ($filters['status'] !== '') {
            $rows = $rows->filter(fn (array $row) => $row['status']['key'] === $filters['status']);
        }

        if ($filters['specialty'] !== '') {
            $rows = $rows->filter(fn (array $row) => in_array($filters['specialty'], $row['specialties'], true));
        }

        if ($filters['class'] !== '') {
            $rows = $rows->filter(fn (array $row) => in_array($filters['class'], $row['class_ids'], true));
        }

        $rows = match ($filters['availability']) {
            'teaching_today' => $rows->filter(fn (array $row) => $row['stats']['today'] > 0),
            'free_today' => $rows->filter(fn (array $row) => $row['stats']['today'] === 0),
            'free_week' => $rows->filter(fn (array $row) => $row['stats']['this_week'] === 0),
            default => $rows,
        };

        return $rows->values();
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sort(Collection $rows, string $sort): Collection
    {
        $byName = fn (array $row) => mb_strtolower($row['name']);

        return match ($sort) {
            'name_desc' => $rows->sortByDesc($byName)->values(),
            'sessions' => $rows->sortBy($byName)->sortByDesc(fn (array $row) => $row['stats']['this_week'])->values(),
            'rating' => $rows->sortBy($byName)->sortByDesc(fn (array $row) => $row['rating']['average'] ?? -1)->values(),
            'members' => $rows->sortBy($byName)->sortByDesc(fn (array $row) => $row['stats']['members'])->values(),
            default => $rows->sortBy($byName)->values(),
        };
    }

    // ── Trainer rows ────────────────────────────────────────────────────────

    /**
     * @return Collection<int, User>
     */
    private function trainers(int $gymId): Collection
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_GYM_COACH)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->orderBy('id')
            ->get([
                'id',
                'gym_id',
                'first_name',
                'last_name',
                'name',
                'email',
                'phone',
                'photo_path',
                'is_active',
                'approved_at',
                'created_at',
                'last_login_at',
                'trainer_bio',
                'trainer_specializations',
            ]);
    }

    /**
     * @param  Collection<int, ClassSchedule>  $week
     * @param  Collection<int, ClassSchedule>  $ahead
     * @param  array{average: float, reviews: int}|null  $rating
     * @param  Collection<int, GymClass>  $classes
     * @return array<string, mixed>
     */
    private function trainerRow(
        User $trainer,
        CarbonImmutable $weekStart,
        CarbonImmutable $now,
        Collection $week,
        Collection $ahead,
        int $upcomingTotal,
        int $members,
        ?array $rating,
        Collection $classes,
    ): array {
        $today = $week->filter(fn (ClassSchedule $s) => $s->starts_at?->isSameDay($now) ?? false);
        $next = $ahead->first();

        return [
            'id' => $trainer->id,
            'name' => $trainer->full_name,
            'initials' => $this->initials($trainer),
            'email' => $trainer->email,
            'phone' => $trainer->phone,
            'photo_url' => $trainer->photo_url,
            'status' => $this->status($trainer),
            'specialties' => array_values(array_filter(
                array_map(fn ($value) => trim((string) $value), (array) ($trainer->trainer_specializations ?? [])),
                fn (string $value) => $value !== '',
            )),
            'bio' => trim((string) $trainer->trainer_bio) ?: null,
            'joined' => $trainer->created_at?->isoFormat('D MMM YYYY'),
            'last_active' => $trainer->last_login_at
                ? $trainer->last_login_at->diffForHumans(['short' => true])
                : 'Never signed in',
            'stats' => [
                'upcoming' => $upcomingTotal,
                'this_week' => $week->count(),
                'today' => $today->count(),
                'members' => $members,
                'occupancy' => $this->occupancy($week),
            ],
            'rating' => [
                'average' => $rating['average'] ?? null,
                'reviews' => $rating['reviews'] ?? 0,
            ],
            'week' => $this->trainerWeek($weekStart, $now, $week),
            'next' => $next ? $this->sessionRow($next, $now) : null,
            'upcoming_sessions' => $ahead
                ->take(self::UPCOMING_LIST_LIMIT)
                ->map(fn (ClassSchedule $schedule) => $this->sessionRow($schedule, $now))
                ->values()
                ->all(),
            'classes' => $classes->pluck('name')->values()->all(),
            'class_ids' => $classes->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'urls' => [
                'schedule' => route('classes.schedule', ['trainer' => $trainer->id]),
                'email' => $trainer->email ? 'mailto:'.$trainer->email : null,
            ],
        ];
    }

    /**
     * @return array{key: string, label: string}
     */
    private function status(User $trainer): array
    {
        if ($trainer->is_active === false) {
            return ['key' => 'inactive', 'label' => self::STATUSES['inactive']];
        }

        if ($trainer->approved_at === null) {
            return ['key' => 'pending', 'label' => self::STATUSES['pending']];
        }

        return ['key' => 'active', 'label' => self::STATUSES['active']];
    }

    /**
     * The seven day boxes under each card, counting that trainer's sessions.
     *
     * @param  Collection<int, ClassSchedule>  $week
     * @return array<int, array<string, mixed>>
     */
    private function trainerWeek(CarbonImmutable $weekStart, CarbonImmutable $now, Collection $week): array
    {
        $counts = $week
            ->groupBy(fn (ClassSchedule $schedule) => $schedule->starts_at?->toDateString())
            ->map->count();

        return collect(range(0, 6))
            ->map(function (int $offset) use ($weekStart, $now, $counts) {
                $day = $weekStart->addDays($offset);

                return [
                    'date' => $day->toDateString(),
                    'weekday' => $day->format('D'),
                    'count' => (int) $counts->get($day->toDateString(), 0),
                    'is_today' => $day->isSameDay($now),
                ];
            })
            ->all();
    }

    /**
     * @return array<string, mixed>
     */
    private function sessionRow(ClassSchedule $schedule, CarbonImmutable $now): array
    {
        $starts = $schedule->starts_at;
        $capacity = (int) ($schedule->max_capacity ?: $schedule->gymClass?->max_capacity ?: 0);

        return [
            'id' => $schedule->id,
            'name' => $schedule->gymClass?->name ?? 'Removed class',
            'when' => $starts ? $this->whenLabel($starts, $now) : null,
            'location' => $schedule->location,
            'booked' => (int) $schedule->booked_total,
            'capacity' => $capacity,
            'is_cover' => (bool) $schedule->is_substitute,
            'url' => route('classes.show-schedule', $schedule->id),
        ];
    }

    private function whenLabel(\DateTimeInterface $starts, CarbonImmutable $now): string
    {
        $moment = CarbonImmutable::instance($starts);
        $time = $moment->format('g:i A');

        if ($moment->isSameDay($now)) {
            return 'Today '.$time;
        }

        if ($moment->isSameDay($now->addDay())) {
            return 'Tomorrow '.$time;
        }

        if ($moment->lessThan($now->addWeek())) {
            return $moment->format('D').' '.$time;
        }

        return $moment->format('j M').' '.$time;
    }

    /**
     * @param  Collection<int, ClassSchedule>  $sessions
     */
    private function occupancy(Collection $sessions): ?int
    {
        $measured = $sessions->filter(fn (ClassSchedule $s) => $this->capacityOf($s) > 0);

        if ($measured->isEmpty()) {
            return null;
        }

        return (int) round($measured
            ->map(fn (ClassSchedule $s) => min(100, (int) $s->booked_total / $this->capacityOf($s) * 100))
            ->avg());
    }

    private function capacityOf(ClassSchedule $schedule): int
    {
        return (int) ($schedule->max_capacity ?: $schedule->gymClass?->max_capacity ?: 0);
    }

    // ── Timetable reads ─────────────────────────────────────────────────────

    /**
     * This gym's sessions in a date range, keyed by the trainer taking them.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Collection<int, ClassSchedule>>
     */
    private function sessionsByTrainer(int $gymId, array $ids, CarbonImmutable $from, CarbonImmutable $to): Collection
    {
        if ($ids === []) {
            return collect();
        }

        return ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->whereBetween('starts_at', [$from, $to])
            ->where(fn ($q) => $q->whereIn('trainer_id', $ids)->orWhereIn('substitute_trainer_id', $ids))
            ->with(['gymClass:id,name,max_capacity'])
            ->withCount([
                'bookings as booked_total' => fn ($q) => $q->whereIn('status', self::BOOKED_STATUSES),
            ])
            ->orderBy('starts_at')
            ->get()
            ->groupBy(fn (ClassSchedule $schedule) => $this->trainerKey($schedule));
    }

    /**
     * The next few weeks, for the "next session" line and the detail list.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Collection<int, ClassSchedule>>
     */
    private function upcomingByTrainer(int $gymId, array $ids, CarbonImmutable $now): Collection
    {
        return $this->sessionsByTrainer($gymId, $ids, $now, $now->addDays(self::UPCOMING_WINDOW_DAYS));
    }

    /**
     * Every session still to come, counted in the database rather than loaded,
     * because a recurring timetable can run a long way ahead.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function upcomingTotals(int $gymId, array $ids, CarbonImmutable $now): array
    {
        if ($ids === []) {
            return [];
        }

        return ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->where('starts_at', '>=', $now)
            ->where(fn ($q) => $q->whereIn('trainer_id', $ids)->orWhereIn('substitute_trainer_id', $ids))
            ->selectRaw(self::TRAINER_KEY_SQL.' as trainer_key, count(*) as total')
            ->groupByRaw(self::TRAINER_KEY_SQL)
            ->pluck('total', 'trainer_key')
            ->map(fn ($total) => (int) $total)
            ->all();
    }

    private function trainerKey(ClassSchedule $schedule): ?int
    {
        if ($schedule->is_substitute && $schedule->substitute_trainer_id) {
            return (int) $schedule->substitute_trainer_id;
        }

        return $schedule->trainer_id ? (int) $schedule->trainer_id : null;
    }

    /**
     * Members who have taken a seat in one of this trainer's classes, counted
     * once each however many times they have booked.
     *
     * @param  array<int, int>  $ids
     * @return array<int, int>
     */
    private function memberCounts(int $gymId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return ClassBooking::query()
            ->join('class_schedules', 'class_bookings.class_schedule_id', '=', 'class_schedules.id')
            ->where('class_bookings.gym_id', $gymId)
            ->whereNull('class_schedules.deleted_at')
            ->whereIn('class_bookings.status', self::BOOKED_STATUSES)
            ->where(fn ($q) => $q
                ->whereIn('class_schedules.trainer_id', $ids)
                ->orWhereIn('class_schedules.substitute_trainer_id', $ids))
            ->selectRaw(
                $this->qualifiedTrainerKeySql().' as trainer_key,'
                .' count(distinct class_bookings.user_id) as members'
            )
            ->groupByRaw($this->qualifiedTrainerKeySql())
            ->pluck('members', 'trainer_key')
            ->map(fn ($members) => (int) $members)
            ->all();
    }

    private function qualifiedTrainerKeySql(): string
    {
        return 'CASE WHEN class_schedules.is_substitute = 1 AND class_schedules.substitute_trainer_id IS NOT NULL'
            .' THEN class_schedules.substitute_trainer_id ELSE class_schedules.trainer_id END';
    }

    /**
     * Star ratings members left against a trainer.
     *
     * @param  array<int, int>  $ids
     * @return array<int, array{average: float, reviews: int}>
     */
    private function ratings(int $gymId, array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        return Feedback::query()
            ->where('gym_id', $gymId)
            ->whereIn('trainer_id', $ids)
            ->whereNotNull('rating')
            ->selectRaw('trainer_id, avg(rating) as average, count(*) as reviews')
            ->groupBy('trainer_id')
            ->get()
            ->mapWithKeys(fn ($row) => [
                (int) $row->trainer_id => [
                    'average' => round((float) $row->average, 1),
                    'reviews' => (int) $row->reviews,
                ],
            ])
            ->all();
    }

    /**
     * The class types each trainer is on the timetable for.
     *
     * @param  array<int, int>  $ids
     * @return Collection<int, Collection<int, GymClass>>
     */
    private function classesTaught(int $gymId, array $ids): Collection
    {
        if ($ids === []) {
            return collect();
        }

        $pairs = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotIn('status', self::DEAD_STATUSES)
            ->whereNotNull('gym_class_id')
            ->where(fn ($q) => $q->whereIn('trainer_id', $ids)->orWhereIn('substitute_trainer_id', $ids))
            ->selectRaw(self::TRAINER_KEY_SQL.' as trainer_key, gym_class_id')
            ->distinct()
            ->get();

        $names = GymClass::query()
            ->where('gym_id', $gymId)
            ->whereIn('id', $pairs->pluck('gym_class_id')->unique()->filter())
            ->get(['id', 'name'])
            ->keyBy('id');

        return $pairs
            ->groupBy('trainer_key')
            ->map(fn (Collection $group) => $group
                ->map(fn ($row) => $names->get($row->gym_class_id))
                ->filter()
                ->sortBy('name')
                ->values());
    }

    // ── Metrics ─────────────────────────────────────────────────────────────

    /**
     * The five cards along the top. They describe the trainers currently on
     * screen, so filtering the list moves the figures with it.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function metrics(Collection $rows, int $lastWeekSessions, ?int $lastWeekOccupancy): array
    {
        $total = $rows->count();
        $activeToday = $rows->filter(fn (array $row) => $row['stats']['today'] > 0)->count();
        $sessions = (int) $rows->sum(fn (array $row) => $row['stats']['this_week']);
        $inactive = $rows->filter(fn (array $row) => $row['status']['key'] !== 'active')->count();

        $measured = $rows->filter(fn (array $row) => $row['stats']['occupancy'] !== null);
        $occupancy = $measured->isEmpty() ? null : (int) round($measured->avg(fn (array $row) => $row['stats']['occupancy']));

        $reviews = (int) $rows->sum(fn (array $row) => $row['rating']['reviews']);
        $rated = $rows->filter(fn (array $row) => $row['rating']['reviews'] > 0);
        $rating = $reviews > 0
            ? round($rated->sum(fn (array $row) => $row['rating']['average'] * $row['rating']['reviews']) / $reviews, 1)
            : null;

        return [
            [
                'id' => 'trainers',
                'label' => 'Trainers',
                'value' => $total,
                'foot' => match (true) {
                    $total === 0 => 'Nobody on the list',
                    $inactive === 0 => 'All active',
                    $inactive === 1 => '1 not active',
                    default => $inactive.' not active',
                },
                'change' => null,
            ],
            [
                'id' => 'today',
                'label' => 'Teaching today',
                'value' => $activeToday,
                'foot' => $total > 0
                    ? round($activeToday / $total * 100).'% of the list'
                    : 'No trainers to count',
                'change' => null,
            ],
            [
                'id' => 'sessions',
                'label' => 'Sessions this week',
                'value' => $sessions,
                'foot' => $sessions === 0 ? 'Nothing booked in' : 'Cancelled classes left out',
                'change' => $this->change($sessions, $lastWeekSessions),
            ],
            [
                'id' => 'occupancy',
                'label' => 'Average occupancy',
                'value' => $occupancy === null ? '—' : $occupancy.'%',
                'foot' => $occupancy === null ? 'No capacity set on these classes' : 'Of the seats on offer',
                'change' => $occupancy === null || $lastWeekOccupancy === null
                    ? null
                    : $this->change($occupancy, $lastWeekOccupancy, 'points'),
            ],
            [
                'id' => 'rating',
                'label' => 'Member rating',
                'value' => $rating === null ? '—' : number_format($rating, 1),
                'foot' => match (true) {
                    $reviews === 0 => 'No ratings yet',
                    $reviews === 1 => 'From 1 rating',
                    default => 'From '.$reviews.' ratings',
                },
                'change' => null,
            ],
        ];
    }

    /**
     * @param  Collection<int, Collection<int, ClassSchedule>>  $byTrainer
     * @param  array<int, int>  $ids
     */
    private function weekSessionCount(Collection $byTrainer, array $ids): int
    {
        return (int) $byTrainer
            ->filter(fn (Collection $sessions, $trainerId) => in_array((int) $trainerId, $ids, true))
            ->sum(fn (Collection $sessions) => $sessions->count());
    }

    /**
     * @param  Collection<int, Collection<int, ClassSchedule>>  $byTrainer
     * @param  array<int, int>  $ids
     */
    private function weekOccupancy(Collection $byTrainer, array $ids): ?int
    {
        $perTrainer = $byTrainer
            ->filter(fn (Collection $sessions, $trainerId) => in_array((int) $trainerId, $ids, true))
            ->map(fn (Collection $sessions) => $this->occupancy($sessions))
            ->filter(fn (?int $value) => $value !== null);

        return $perTrainer->isEmpty() ? null : (int) round($perTrainer->avg());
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

    // ── Filter options ──────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    private function filterOptions(int $gymId): array
    {
        $specialties = User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_GYM_COACH)
            ->whereNotNull('trainer_specializations')
            ->pluck('trainer_specializations')
            ->flatMap(fn ($values) => (array) $values)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $value) => ['value' => $value, 'label' => $value])
            ->all();

        $taughtClassIds = ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('gym_class_id')
            ->where(fn ($q) => $q->whereNotNull('trainer_id')->orWhereNotNull('substitute_trainer_id'))
            ->distinct()
            ->pluck('gym_class_id');

        $classes = GymClass::query()
            ->where('gym_id', $gymId)
            ->whereIn('id', $taughtClassIds)
            ->orderBy('name')
            ->get(['id', 'name'])
            ->map(fn (GymClass $class) => ['value' => (string) $class->id, 'label' => $class->name])
            ->all();

        return [
            'statuses' => $this->options(self::STATUSES),
            'specialties' => $specialties,
            'availability' => $this->options(self::AVAILABILITY),
            'classes' => $classes,
            'sorts' => $this->options(self::SORTS),
        ];
    }

    /**
     * @param  array<string, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $map): array
    {
        $options = [];
        foreach ($map as $value => $label) {
            $options[] = ['value' => $value, 'label' => $label];
        }

        return $options;
    }

    // ── Small shared helpers ────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function weekDays(CarbonImmutable $weekStart, CarbonImmutable $now): array
    {
        return collect(range(0, 6))
            ->map(function (int $offset) use ($weekStart, $now) {
                $day = $weekStart->addDays($offset);

                return [
                    'date' => $day->toDateString(),
                    'weekday' => $day->format('D'),
                    'is_today' => $day->isSameDay($now),
                ];
            })
            ->all();
    }

    private function weekLabel(CarbonImmutable $start, CarbonImmutable $end): string
    {
        if ($start->year !== $end->year) {
            return $start->format('M j, Y').' – '.$end->format('M j, Y');
        }

        return $start->format('M j').' – '.$end->format('M j, Y');
    }

    private function initials(User $trainer): string
    {
        $first = mb_substr(trim((string) $trainer->first_name), 0, 1);
        $last = mb_substr(trim((string) $trainer->last_name), 0, 1);
        $initials = mb_strtoupper($first.$last);

        if ($initials !== '') {
            return $initials;
        }

        return mb_strtoupper(mb_substr($trainer->full_name, 0, 2));
    }
}
