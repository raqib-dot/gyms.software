<?php

namespace App\Services\Reports;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\User;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the User Reports payload (/admin/reports/users).
 *
 * Lives outside the controller so the same figures can be produced with no HTTP
 * request in play. Every number is aggregated from the live users, gyms,
 * memberships and check_ins tables — there is no sample data here.
 *
 * A note on the state-over-time figures: the users table keeps the account's
 * current state only, not a history of transitions. Anything plotted "as of" a
 * past date therefore buckets the accounts that hold that state *today* by their
 * created_at. That is exact for totals and new signups, and an approximation for
 * the active/suspended splits.
 */
class UserReportBuilder
{
    /** Account lifecycle states, derived from is_active + account_status. */
    public const STATUSES = ['active', 'onboarding', 'suspended'];

    /** Role buckets shown in the donut. Every role falls into exactly one. */
    public const ROLE_BUCKETS = [
        'members' => [User::ROLE_MEMBER],
        'owners' => [User::ROLE_GYM_OWNER],
        'trainers' => [User::ROLE_GYM_COACH],
        'staff' => [User::ROLE_GYM_MANAGER, User::ROLE_GYM_FRONT_DESK, User::ROLE_SOFTWARE_ADMIN],
    ];

    public const ROLE_LABELS = [
        'members' => 'Members',
        'owners' => 'Gym owners',
        'trainers' => 'Trainers',
        'staff' => 'Staff',
    ];

    public const RANGES = ['last_7', 'last_30', 'last_90', 'this_month', 'last_month', 'this_year', 'custom'];

    public const SORTS = ['users_desc', 'users_asc', 'new_desc', 'growth_desc', 'growth_asc', 'active_desc', 'name_asc'];

    /** The growth chart always plots a trailing year, whatever the date range. */
    private const GROWTH_MONTHS = 12;

    /** Rows shown in the users-by-gym table before "View all gyms". */
    private const GYM_ROWS = 10;

    /** Window used for the per-gym growth column and the retention insight. */
    private const RECENT_DAYS = 30;

    // ==================
    // FILTERS
    // ==================

    /**
     * Normalise raw query input into the canonical filter set.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normaliseFilters(array $input): array
    {
        // Every filter is one plain value. ?role[]=x arrives as an array and
        // used to hit a string cast and answer with a 500.
        $input = array_filter($input, static fn (mixed $value): bool => $value === null || is_scalar($value));

        $range = (string) ($input['range'] ?? 'this_month');
        if (! in_array($range, self::RANGES, true)) {
            $range = 'this_month';
        }

        [$from, $to] = $this->resolveRange($range, $input);

        $role = (string) ($input['role'] ?? 'all');
        if (! in_array($role, array_merge(['all'], array_keys(self::ROLE_BUCKETS)), true)) {
            $role = 'all';
        }

        $status = (string) ($input['status'] ?? 'all');
        if (! in_array($status, array_merge(['all'], self::STATUSES), true)) {
            $status = 'all';
        }

        $sort = (string) ($input['sort'] ?? 'users_desc');
        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'users_desc';
        }

        return [
            'range' => $range,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'compare' => $this->boolean($input['compare'] ?? true),
            'gym' => $this->gymFilter($input['gym'] ?? 'all'),
            'role' => $role,
            'status' => $status,
            'gym_search' => trim((string) ($input['gym_search'] ?? '')),
            'sort' => $sort,
        ];
    }

    private function gymFilter(mixed $value): string
    {
        $value = (string) $value;

        return ($value === '' || $value === 'all' || ! ctype_digit($value)) ? 'all' : $value;
    }

    private function boolean(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? false;
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon}
     */
    private function resolveRange(string $range, array $input): array
    {
        $today = now()->endOfDay();

        return match ($range) {
            'last_7' => [$today->copy()->subDays(6)->startOfDay(), $today],
            'last_30' => [$today->copy()->subDays(29)->startOfDay(), $today],
            'last_90' => [$today->copy()->subDays(89)->startOfDay(), $today],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            'this_year' => [$today->copy()->startOfYear(), $today],
            'custom' => $this->customRange($input, $today),
            default => [$today->copy()->startOfMonth(), $today],
        };
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array{0: Carbon, 1: Carbon}
     */
    private function customRange(array $input, Carbon $today): array
    {
        $to = $this->parseDate($input['to'] ?? null) ?? $today;
        $from = $this->parseDate($input['from'] ?? null) ?? $to->copy()->subDays(29);

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [$from->startOfDay(), $to->endOfDay()];
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || $value === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    // ==================
    // PAYLOAD
    // ==================

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    public function build(array $filters, bool $exportAll = false): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        [$previousFrom, $previousTo] = $this->comparisonRange($filters['compare'], $from, $to);

        $counts = $this->counts($filters, $from, $to, $previousFrom, $previousTo);
        $gymRows = $this->gymRows($filters, $from, $to);

        return [
            'filters' => $filters,
            'options' => $this->filterOptions(),
            'comparison' => $previousFrom === null ? null : [
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
            ],
            'timezone' => (string) config('app.timezone', 'UTC'),
            'generatedAt' => now()->toIso8601String(),
            'kpis' => $this->kpis($filters, $counts, $from, $to),
            'growth' => $this->growth($filters),
            'roles' => $this->roles($filters),
            'gyms' => $this->gymTable($gymRows, $filters, $exportAll),
            'health' => $this->health($filters),
            'insights' => $this->insights($filters, $gymRows),
        ];
    }

    /**
     * The report as CSV: the KPI block, the role split, then every gym row.
     *
     * @param  array<string, mixed>  $payload
     */
    public function toCsv(array $payload): string
    {
        $handle = fopen('php://temp', 'r+');
        if (! $handle) {
            return '';
        }

        fputcsv($handle, ['Metric', 'Value', 'Change vs previous period']);
        foreach ($payload['kpis'] as $kpi) {
            fputcsv($handle, [
                $kpi['label'],
                $kpi['value'],
                $kpi['trendPct'] === null ? 'Not compared' : $kpi['trendPct'] . '%',
            ]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Role', 'Users', 'Share %']);
        foreach ($payload['roles']['segments'] as $segment) {
            fputcsv($handle, [$segment['label'], $segment['count'], $segment['pct']]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Account health', 'Users', 'Share %']);
        foreach ($payload['health']['metrics'] as $metric) {
            fputcsv($handle, [$metric['label'], $metric['count'], $metric['pct']]);
        }

        fputcsv($handle, []);
        fputcsv($handle, ['Gym', 'Total users', 'Active users', 'Active %', 'New users', '30-day growth %', 'Share %']);
        foreach ($payload['gyms']['rows'] as $row) {
            // Gym names are typed in at signup.
            fputcsv($handle, CsvCell::row([
                $row['name'],
                $row['users'],
                $row['active'],
                $row['activePct'],
                $row['newUsers'],
                $row['growthPct'] ?? '',
                $row['sharePct'],
            ]));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Short human summary of a filter set.
     *
     * @param  array<string, mixed>  $filters
     */
    public function describeFilters(array $filters): string
    {
        $parts = [];

        $parts[] = match ($filters['range'] ?? 'this_month') {
            'last_7' => 'Last 7 days',
            'last_30' => 'Last 30 days',
            'last_90' => 'Last 90 days',
            'last_month' => 'Last month',
            'this_year' => 'This year',
            'custom' => sprintf('%s to %s', $filters['from'] ?? '', $filters['to'] ?? ''),
            default => 'This month',
        };

        if (($filters['gym'] ?? 'all') !== 'all') {
            $gym = Gym::query()->find((int) $filters['gym']);
            if ($gym) {
                $parts[] = (string) $gym->name;
            }
        }

        if (($filters['role'] ?? 'all') !== 'all') {
            $parts[] = self::ROLE_LABELS[$filters['role']] ?? (string) $filters['role'];
        }

        if (($filters['status'] ?? 'all') !== 'all') {
            $parts[] = ucfirst((string) $filters['status']) . ' accounts';
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function comparisonRange(bool $compare, Carbon $from, Carbon $to): array
    {
        if (! $compare) {
            return [null, null];
        }

        $days = max(1, (int) $from->diffInDays($to) + 1);

        return [$from->copy()->subDays($days)->startOfDay(), $from->copy()->subSecond()];
    }

    // ==================
    // BASE QUERY
    // ==================

    /**
     * Every user matching the page filters, before any date bucketing.
     *
     * @param  array<string, mixed>  $filters
     */
    private function baseQuery(array $filters): Builder
    {
        $query = User::withoutGymScope();

        if ($filters['gym'] !== 'all') {
            $query->where('gym_id', (int) $filters['gym']);
        }

        if ($filters['role'] !== 'all') {
            $query->whereIn('role', self::ROLE_BUCKETS[$filters['role']]);
        }

        if ($filters['status'] !== 'all') {
            $this->constrainStatus($query, $filters['status']);
        }

        return $query;
    }

    private function constrainStatus(Builder $query, string $status): Builder
    {
        $onboarding = [User::ACCOUNT_STATUS_PRE_ONBOARDING, User::ACCOUNT_STATUS_ONBOARDING];

        return match ($status) {
            'suspended' => $query->where('is_active', false),
            'onboarding' => $query->where('is_active', true)->whereIn('account_status', $onboarding),
            'active' => $query->where('is_active', true)->whereNotIn('account_status', $onboarding),
            default => $query,
        };
    }

    /**
     * Counts the KPI row needs, current period and the comparison point.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, int>
     */
    private function counts(array $filters, Carbon $from, Carbon $to, ?Carbon $previousFrom, ?Carbon $previousTo): array
    {
        $asOf = fn (?string $status, Carbon $at) => $this->constrainStatus($this->baseQuery($filters), $status ?? 'any')
            ->where('created_at', '<=', $at)
            ->count();

        $counts = [
            'total' => $asOf(null, $to),
            'active' => $asOf('active', $to),
            'onboarding' => $asOf('onboarding', $to),
            'suspended' => $asOf('suspended', $to),
            'new' => (clone $this->baseQuery($filters))->whereBetween('created_at', [$from, $to])->count(),
            'newPrevious' => 0,
            'totalPrevious' => 0,
            'activePrevious' => 0,
            'suspendedPrevious' => 0,
        ];

        if ($previousFrom !== null) {
            $counts['newPrevious'] = (clone $this->baseQuery($filters))
                ->whereBetween('created_at', [$previousFrom, $previousTo])->count();
            $counts['totalPrevious'] = $asOf(null, $previousTo);
            $counts['activePrevious'] = $asOf('active', $previousTo);
            $counts['suspendedPrevious'] = $asOf('suspended', $previousTo);
        }

        return $counts;
    }

    // ==================
    // SECTIONS
    // ==================

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, int>  $counts
     * @return array<int, array<string, mixed>>
     */
    private function kpis(array $filters, array $counts, Carbon $from, Carbon $to): array
    {
        $compared = $filters['compare'];
        $sparks = $this->kpiSparklines($filters, $from, $to);
        $gyms = $this->distinctGymCount($filters);

        return [
            [
                'key' => 'totalUsers',
                'label' => 'Total users',
                'hint' => 'All accounts matching the current filters, counted up to the end of the date range.',
                'value' => $counts['total'],
                'badge' => $compared ? $this->signedPct($counts['total'], $counts['totalPrevious']) : null,
                'badgeTone' => $this->tone($counts['total'], $counts['totalPrevious']),
                'note' => $gyms === 1 ? 'Across 1 gym' : sprintf('Across %s gyms', number_format($gyms)),
                'trendPct' => $compared ? $this->trendPercent($counts['total'], $counts['totalPrevious']) : null,
                'direction' => $compared ? $this->direction($counts['total'], $counts['totalPrevious']) : 'flat',
                'spark' => $sparks['total'],
            ],
            [
                'key' => 'activeUsers',
                'label' => 'Active users',
                'hint' => 'Accounts that are enabled and past onboarding.',
                'value' => $counts['active'],
                'badge' => $counts['total'] > 0 ? sprintf('%s%% of total', $this->pct($counts['active'], $counts['total'])) : null,
                'badgeTone' => 'green',
                'note' => sprintf(
                    '%s onboarding, %s suspended',
                    number_format($counts['onboarding']),
                    number_format($counts['suspended'])
                ),
                'trendPct' => $compared ? $this->trendPercent($counts['active'], $counts['activePrevious']) : null,
                'direction' => $compared ? $this->direction($counts['active'], $counts['activePrevious']) : 'flat',
                'spark' => $sparks['active'],
            ],
            [
                'key' => 'newUsers',
                'label' => $filters['range'] === 'this_month' ? 'New this month' : 'New in this period',
                'hint' => 'Accounts created inside the selected date range.',
                'value' => $counts['new'],
                'badge' => $compared ? $this->signedPct($counts['new'], $counts['newPrevious']) : null,
                'badgeTone' => $this->tone($counts['new'], $counts['newPrevious']),
                'note' => $compared
                    ? sprintf('%s in the previous period', number_format($counts['newPrevious']))
                    : sprintf('%s – %s', $from->format('j M'), $to->format('j M')),
                'trendPct' => $compared ? $this->trendPercent($counts['new'], $counts['newPrevious']) : null,
                'direction' => $compared ? $this->direction($counts['new'], $counts['newPrevious']) : 'flat',
                'spark' => $sparks['new'],
            ],
            [
                'key' => 'suspendedUsers',
                'label' => 'Suspended / inactive',
                'hint' => 'Accounts that have been disabled and can no longer sign in.',
                'value' => $counts['suspended'],
                'badge' => $compared ? $this->signedPct($counts['suspended'], $counts['suspendedPrevious']) : null,
                // Fewer suspended accounts is the good direction, so the tone is inverted.
                'badgeTone' => $this->tone($counts['suspendedPrevious'], $counts['suspended']),
                'note' => $counts['total'] > 0
                    ? sprintf('%s%% of all accounts', $this->pct($counts['suspended'], $counts['total']))
                    : 'No accounts in range',
                'trendPct' => $compared ? $this->trendPercent($counts['suspended'], $counts['suspendedPrevious']) : null,
                'direction' => $compared ? $this->direction($counts['suspended'], $counts['suspendedPrevious']) : 'flat',
                'spark' => $sparks['suspended'],
            ],
        ];
    }

    /**
     * Cumulative day-by-day counts across the selected range for the sparklines.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, array<int, int>>
     */
    private function kpiSparklines(array $filters, Carbon $from, Carbon $to): array
    {
        $dates = $this->dateRange($from, $to);

        return [
            'total' => $this->cumulativeByDay($this->baseQuery($filters), $dates, $from),
            'active' => $this->cumulativeByDay($this->constrainStatus($this->baseQuery($filters), 'active'), $dates, $from),
            'suspended' => $this->cumulativeByDay($this->constrainStatus($this->baseQuery($filters), 'suspended'), $dates, $from),
            // New signups are a per-day figure, not a running total.
            'new' => $this->perDay($this->baseQuery($filters), $dates, $from, $to),
        ];
    }

    /**
     * A trailing year of signups, with the year before it as the comparison
     * line. Deliberately independent of the date range so the chart always
     * shows the long-run shape.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function growth(array $filters): array
    {
        $end = now()->endOfMonth();
        $start = $end->copy()->subMonthsNoOverflow(self::GROWTH_MONTHS - 1)->startOfMonth();
        $previousStart = $start->copy()->subMonthsNoOverflow(self::GROWTH_MONTHS);

        $perMonth = $this->countByMonth($this->baseQuery($filters), $previousStart, $end);
        $before = (clone $this->baseQuery($filters))->where('created_at', '<', $previousStart)->count();

        $labels = [];
        $currentNew = [];
        $currentTotal = [];
        $previousNew = [];
        $previousTotal = [];

        // Walk both years in one pass so the running total carries across.
        $cursor = $previousStart->copy();
        $running = $before;
        $index = 0;
        while ($cursor->lte($end)) {
            $key = $cursor->format('Y-m');
            $new = (int) ($perMonth[$key] ?? 0);
            $running += $new;

            if ($index < self::GROWTH_MONTHS) {
                $previousNew[] = $new;
                $previousTotal[] = $running;
            } else {
                $labels[] = $cursor->format('M Y');
                $currentNew[] = $new;
                $currentTotal[] = $running;
            }

            $cursor->addMonthNoOverflow();
            $index++;
        }

        $addedThisYear = array_sum($currentNew);
        $addedLastYear = array_sum($previousNew);
        $peakIndex = $currentNew === [] ? null : array_search(max($currentNew), $currentNew, true);

        return [
            'months' => self::GROWTH_MONTHS,
            'labels' => $labels,
            'series' => ['new' => $currentNew, 'total' => $currentTotal],
            'previous' => ['new' => $previousNew, 'total' => $previousTotal],
            'compare' => (bool) $filters['compare'],
            'summary' => [
                'added' => $addedThisYear,
                'addedPrevious' => $addedLastYear,
                'trendPct' => $this->trendPercent($addedThisYear, $addedLastYear),
                'label' => sprintf('users in %d months', self::GROWTH_MONTHS),
            ],
            'peak' => ($peakIndex === false || $peakIndex === null || max($currentNew) === 0) ? null : [
                'label' => $labels[$peakIndex],
                'newUsers' => max($currentNew),
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function roles(array $filters): array
    {
        $byRole = (clone $this->baseQuery($filters))
            ->selectRaw('role, COUNT(*) as aggregate')
            ->groupBy('role')
            ->pluck('aggregate', 'role');

        $segments = [];
        $total = 0;

        foreach (self::ROLE_BUCKETS as $key => $roles) {
            $count = 0;
            foreach ($roles as $role) {
                $count += (int) ($byRole[$role] ?? 0);
            }
            $total += $count;
            $segments[] = ['key' => $key, 'label' => self::ROLE_LABELS[$key], 'count' => $count];
        }

        return [
            'total' => $total,
            'segments' => array_map(
                fn (array $segment) => $segment + ['pct' => $this->pct($segment['count'], $total)],
                $segments
            ),
        ];
    }

    /**
     * One row of live metrics per gym. Every aggregate is fetched in bulk and
     * keyed by gym id rather than queried per gym.
     *
     * @param  array<string, mixed>  $filters
     */
    private function gymRows(array $filters, Carbon $from, Carbon $to): Collection
    {
        $gyms = Gym::query()
            ->when($filters['gym'] !== 'all', fn ($query) => $query->where('id', (int) $filters['gym']))
            ->orderBy('name')
            ->get(['id', 'name', 'slug', 'city', 'county']);

        if ($gyms->isEmpty()) {
            return collect();
        }

        $ids = $gyms->pluck('id')->all();
        $recentFrom = now()->subDays(self::RECENT_DAYS)->startOfDay();
        $priorFrom = now()->subDays(self::RECENT_DAYS * 2)->startOfDay();

        $users = $this->countByGym($this->baseQuery($filters)->whereIn('gym_id', $ids));
        $active = $this->countByGym($this->constrainStatus($this->baseQuery($filters), 'active')->whereIn('gym_id', $ids));
        $new = $this->countByGym(
            $this->baseQuery($filters)->whereIn('gym_id', $ids)->whereBetween('created_at', [$from, $to])
        );
        $recent = $this->countByGym(
            $this->baseQuery($filters)->whereIn('gym_id', $ids)->where('created_at', '>=', $recentFrom)
        );
        $prior = $this->countByGym(
            $this->baseQuery($filters)->whereIn('gym_id', $ids)
                ->whereBetween('created_at', [$priorFrom, $recentFrom->copy()->subSecond()])
        );

        $totalUsers = (int) $users->sum();

        return $gyms->map(fn (Gym $gym): array => [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'initials' => $this->initials((string) $gym->name),
            'href' => url('/admin/gyms/' . $gym->slug),
            'region' => trim((string) ($gym->county ?: $gym->city)) ?: 'Unassigned',
            'users' => (int) ($users[$gym->id] ?? 0),
            'active' => (int) ($active[$gym->id] ?? 0),
            'activePct' => $this->pct((int) ($active[$gym->id] ?? 0), (int) ($users[$gym->id] ?? 0)),
            'newUsers' => (int) ($new[$gym->id] ?? 0),
            'recentUsers' => (int) ($recent[$gym->id] ?? 0),
            'priorUsers' => (int) ($prior[$gym->id] ?? 0),
            'growthPct' => $this->trendPercent((int) ($recent[$gym->id] ?? 0), (int) ($prior[$gym->id] ?? 0)),
            'growthDirection' => $this->direction((int) ($recent[$gym->id] ?? 0), (int) ($prior[$gym->id] ?? 0)),
            'sharePct' => $this->pct((int) ($users[$gym->id] ?? 0), $totalUsers),
        ])->values();
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function gymTable(Collection $rows, array $filters, bool $exportAll): array
    {
        $matched = $rows;

        if ($filters['gym_search'] !== '') {
            $needle = mb_strtolower($filters['gym_search']);
            $matched = $matched->filter(fn (array $row) => str_contains(mb_strtolower($row['name']), $needle)
                || str_contains(mb_strtolower($row['region']), $needle));
        }

        $matched = $this->sortGymRows($matched->values(), $filters['sort']);
        $shown = $exportAll ? $matched : $matched->take(self::GYM_ROWS);

        return [
            'rows' => $shown->values()->all(),
            'shown' => $shown->count(),
            'total' => $matched->count(),
            'allGyms' => $rows->count(),
            'limit' => self::GYM_ROWS,
        ];
    }

    private function sortGymRows(Collection $rows, string $sort): Collection
    {
        return match ($sort) {
            'users_asc' => $rows->sortBy('users')->values(),
            'new_desc' => $rows->sortByDesc('newUsers')->values(),
            'growth_desc' => $rows->sortByDesc('growthPct')->values(),
            'growth_asc' => $rows->sortBy('growthPct')->values(),
            'active_desc' => $rows->sortByDesc('active')->values(),
            'name_asc' => $rows->sortBy(fn (array $row) => mb_strtolower($row['name']))->values(),
            default => $rows->sortByDesc('users')->values(),
        };
    }

    /**
     * Profile completeness across the filtered accounts.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function health(array $filters): array
    {
        $total = (clone $this->baseQuery($filters))->count();

        $verified = (clone $this->baseQuery($filters))->whereNotNull('email_verified_at')->count();
        $pin = (clone $this->baseQuery($filters))->whereNotNull('pin_code')->count();
        $fingerprint = (clone $this->baseQuery($filters))->whereNotNull('fingerprint_enrolled_at')->count();

        $withMembership = $total === 0 ? 0 : (clone $this->baseQuery($filters))
            ->whereIn('id', Membership::withoutGymScope()
                ->where('status', Membership::STATUS_ACTIVE)
                ->select('user_id'))
            ->count();

        // Accounts an admin would want to look at: unverified email, or disabled.
        $attention = (clone $this->baseQuery($filters))
            ->where(fn (Builder $query) => $query->whereNull('email_verified_at')->orWhere('is_active', false))
            ->count();

        return [
            'total' => $total,
            'metrics' => [
                $this->healthMetric('emailVerified', 'Email verified', $verified, $total),
                $this->healthMetric('pinEnrolled', 'PIN enrolled', $pin, $total),
                $this->healthMetric('fingerprintEnrolled', 'Fingerprint enrolled', $fingerprint, $total),
                $this->healthMetric('membershipActive', 'Membership active', $withMembership, $total),
            ],
            'attention' => [
                'count' => $attention,
                'label' => $attention === 1
                    ? '1 profile needs attention'
                    : sprintf('%s profiles need attention', number_format($attention)),
                'hint' => 'Accounts with an unverified email address, and accounts that have been disabled.',
                'href' => url('/admin/users'),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function healthMetric(string $key, string $label, int $count, int $total): array
    {
        return ['key' => $key, 'label' => $label, 'count' => $count, 'total' => $total, 'pct' => $this->pct($count, $total)];
    }

    /**
     * Three plain-language reads on the data, each backed by a live figure.
     *
     * @param  array<string, mixed>  $filters
     * @return array<int, array<string, mixed>>
     */
    private function insights(array $filters, Collection $gymRows): array
    {
        return array_values(array_filter([
            $this->fastestGrowingInsight($gymRows),
            $this->busiestSignupDayInsight($filters),
            $this->checkInActivityInsight($filters),
        ]));
    }

    /**
     * @return array<string, mixed>|null
     */
    private function fastestGrowingInsight(Collection $gymRows): ?array
    {
        $candidates = $gymRows->filter(fn (array $row) => $row['recentUsers'] > 0);
        if ($candidates->isEmpty()) {
            return [
                'key' => 'fastestGrowth',
                'icon' => 'growth',
                'title' => 'No signups in the last 30 days',
                'detail' => 'No gym has added a user in that time.',
                'href' => null,
                'tone' => 'flat',
            ];
        }

        // With no signups in the previous window there is no percentage to quote,
        // so those gyms are ranked and described by their raw signup count.
        $top = $candidates->sortByDesc(fn (array $row) => [$row['growthPct'], $row['recentUsers']])->first();

        return [
            'key' => 'fastestGrowth',
            'icon' => 'growth',
            'title' => sprintf('%s has the fastest growth', $top['name']),
            'detail' => $top['priorUsers'] === 0
                ? sprintf(
                    '%s new %s in the last %d days, up from none',
                    number_format($top['recentUsers']),
                    $top['recentUsers'] === 1 ? 'user' : 'users',
                    self::RECENT_DAYS
                )
                : sprintf(
                    '%s%% new users in the last %d days',
                    $this->signed($top['growthPct']),
                    self::RECENT_DAYS
                ),
            'href' => $top['href'],
            'tone' => $top['growthDirection'],
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    private function busiestSignupDayInsight(array $filters): ?array
    {
        $since = now()->subDays(90)->startOfDay();
        $rows = (clone $this->baseQuery($filters))
            ->where('created_at', '>=', $since)
            ->selectRaw('DAYOFWEEK(created_at) as weekday, COUNT(*) as aggregate')
            ->groupBy('weekday')
            ->pluck('aggregate', 'weekday');

        $signups = (int) $rows->sum();
        if ($signups === 0) {
            return [
                'key' => 'signupDay',
                'icon' => 'calendar',
                'title' => 'No signups in the last 90 days',
                'detail' => 'There is nothing to compare yet.',
                'href' => null,
                'tone' => 'flat',
            ];
        }

        $best = (int) $rows->sortDesc()->keys()->first();
        $bestCount = (int) $rows[$best];
        $average = $signups / 7;
        // MySQL DAYOFWEEK is 1 = Sunday.
        $names = [1 => 'Sunday', 'Monday', 'Tuesday', 'Wednesday', 'Thursday', 'Friday', 'Saturday'];
        $above = $average > 0 ? (int) round((($bestCount - $average) / $average) * 100) : 0;

        return [
            'key' => 'signupDay',
            'icon' => 'calendar',
            'title' => sprintf('%s is the busiest signup day', $names[$best] ?? 'Unknown'),
            'detail' => $above > 0
                ? sprintf('%d%% more signups than an average day, over the last 90 days', $above)
                : sprintf('%s signups over the last 90 days', number_format($bestCount)),
            'href' => null,
            'tone' => 'up',
        ];
    }

    /**
     * Share of members who checked in during the last 30 days, against the 30
     * days before that.
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>|null
     */
    private function checkInActivityInsight(array $filters): ?array
    {
        $memberIds = (clone $this->baseQuery($filters))->where('role', User::ROLE_MEMBER)->pluck('id');
        $members = $memberIds->count();

        if ($members === 0) {
            return [
                'key' => 'memberActivity',
                'icon' => 'members',
                'title' => 'No members match these filters',
                'detail' => 'Widen the filters to see member activity.',
                'href' => null,
                'tone' => 'flat',
            ];
        }

        $recentFrom = now()->subDays(self::RECENT_DAYS)->startOfDay();
        $priorFrom = now()->subDays(self::RECENT_DAYS * 2)->startOfDay();

        $checkedIn = fn (Carbon $start, Carbon $end) => CheckIn::withoutGymScope()
            ->whereIn('user_id', $memberIds)
            ->whereBetween('checked_in_at', [$start, $end])
            ->distinct()
            ->count('user_id');

        $recent = $checkedIn($recentFrom, now());
        $prior = $checkedIn($priorFrom, $recentFrom->copy()->subSecond());

        $recentPct = $this->pct($recent, $members);
        $priorPct = $this->pct($prior, $members);
        $change = round($recentPct - $priorPct, 1);

        return [
            'key' => 'memberActivity',
            'icon' => 'members',
            'title' => match (true) {
                $change > 0 => sprintf('Member activity is up %s points', $this->signed($change)),
                $change < 0 => sprintf('Member activity is down %s points', number_format(abs($change), 1)),
                default => 'Member activity is unchanged',
            },
            'detail' => sprintf(
                '%s%% of members checked in over the last %d days, compared with %s%% in the %d days before',
                $recentPct,
                self::RECENT_DAYS,
                $priorPct,
                self::RECENT_DAYS
            ),
            'href' => null,
            'tone' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'),
        ];
    }

    /**
     * Filter dropdown contents, built from what actually exists in the data.
     *
     * @return array<string, mixed>
     */
    private function filterOptions(): array
    {
        return [
            'gyms' => Gym::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (Gym $gym) => ['value' => (string) $gym->id, 'label' => (string) $gym->name])->all(),
            'roles' => array_map(
                fn (string $key) => ['value' => $key, 'label' => self::ROLE_LABELS[$key]],
                array_keys(self::ROLE_BUCKETS)
            ),
            'statuses' => array_map(
                fn (string $status) => ['value' => $status, 'label' => ucfirst($status)],
                self::STATUSES
            ),
        ];
    }

    // ==================
    // HELPERS
    // ==================

    /**
     * @param  array<string, mixed>  $filters
     */
    private function distinctGymCount(array $filters): int
    {
        return (clone $this->baseQuery($filters))->whereNotNull('gym_id')->distinct()->count('gym_id');
    }

    /**
     * @return Collection<int, int>
     */
    private function countByGym(Builder $query): Collection
    {
        return $query->selectRaw('gym_id, COUNT(*) as aggregate')->groupBy('gym_id')->pluck('aggregate', 'gym_id');
    }

    /**
     * @return Collection<string, int>
     */
    private function countByDay(Builder $query, Carbon $from, Carbon $to): Collection
    {
        return $query->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE(created_at) as bucket, COUNT(*) as aggregate')
            ->groupBy('bucket')
            ->pluck('aggregate', 'bucket');
    }

    /**
     * @return Collection<string, int>
     */
    private function countByMonth(Builder $query, Carbon $from, Carbon $to): Collection
    {
        return $query->whereBetween('created_at', [$from, $to])
            ->selectRaw('DATE_FORMAT(created_at, "%Y-%m") as bucket, COUNT(*) as aggregate')
            ->groupBy('bucket')
            ->pluck('aggregate', 'bucket');
    }

    /**
     * @param  array<int, string>  $dates
     * @return array<int, int>
     */
    private function cumulativeByDay(Builder $query, array $dates, Carbon $from): array
    {
        $base = (clone $query)->where('created_at', '<', $from)->count();
        $perDay = $this->countByDay(clone $query, $from, Carbon::parse(end($dates))->endOfDay());

        $series = [];
        $running = $base;
        foreach ($dates as $date) {
            $running += (int) ($perDay[$date] ?? 0);
            $series[] = $running;
        }

        return $series;
    }

    /**
     * @param  array<int, string>  $dates
     * @return array<int, int>
     */
    private function perDay(Builder $query, array $dates, Carbon $from, Carbon $to): array
    {
        $perDay = $this->countByDay(clone $query, $from, $to);

        return array_map(fn (string $date) => (int) ($perDay[$date] ?? 0), $dates);
    }

    /**
     * @return array<int, string>
     */
    private function dateRange(Carbon $from, Carbon $to): array
    {
        $dates = [];
        $cursor = $from->copy()->startOfDay();
        $limit = $to->copy()->startOfDay();
        while ($cursor->lte($limit)) {
            $dates[] = $cursor->toDateString();
            $cursor->addDay();
        }

        return $dates === [] ? [$from->toDateString()] : $dates;
    }

    private function pct(int|float $part, int|float $whole): float
    {
        if ($whole <= 0) {
            return 0.0;
        }

        return round(($part / $whole) * 100, 1);
    }

    private function signed(float $value): string
    {
        return ($value > 0 ? '+' : '') . $value;
    }

    /**
     * Badge text for a change. A move away from zero has no meaningful percentage,
     * so it is labelled rather than shown as "+100%".
     */
    private function signedPct(int|float $current, int|float $previous): string
    {
        if ($previous == 0) {
            return $current == 0 ? 'No change' : 'New';
        }

        return $this->signed($this->trendPercent($current, $previous)) . '%';
    }

    private function tone(int|float $current, int|float $previous): string
    {
        return $this->direction($current, $previous) === 'down' ? 'rose' : 'green';
    }

    private function trendPercent(int|float $current, int|float $previous): float
    {
        if ($previous == 0) {
            return $current == 0 ? 0.0 : 100.0;
        }

        return round((($current - $previous) / abs($previous)) * 100, 1);
    }

    private function direction(int|float $current, int|float $previous): string
    {
        return match (true) {
            $current > $previous => 'up',
            $current < $previous => 'down',
            default => 'flat',
        };
    }

    private function initials(string $name): string
    {
        $words = preg_split('/\s+/', trim($name)) ?: [];
        $letters = array_map(fn (string $word) => mb_strtoupper(mb_substr($word, 0, 1)), array_slice($words, 0, 2));

        return implode('', $letters) ?: '?';
    }
}
