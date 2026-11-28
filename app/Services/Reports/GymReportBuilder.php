<?php

namespace App\Services\Reports;

use App\Models\AuditLog;
use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\ReportSchedule;
use App\Models\ServerNode;
use App\Models\User;
use App\Support\CsvCell;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the Gym Reports payload (/admin/reports/gyms).
 *
 * Lives outside the controller so the scheduled-report sender can produce the
 * identical figures with no HTTP request in play. Every number is aggregated
 * from the live tables — there is no sample data here.
 */
class GymReportBuilder
{
    /** Gym lifecycle states, derived from subscription_status + is_active. */
    public const STATUSES = ['active', 'trial', 'paused', 'suspended'];

    public const RANGES = ['last_7', 'last_30', 'last_90', 'this_month', 'last_month', 'this_year', 'custom'];

    public const SORTS = [
        'growth_desc', 'growth_asc', 'members_desc', 'members_asc',
        'attendance_desc', 'risk_desc', 'name_asc', 'activity_desc',
    ];

    /** Weight each state contributes to the portfolio health score. */
    private const HEALTH_WEIGHTS = [
        'active' => 100,
        'trial' => 75,
        'paused' => 40,
        'suspended' => 10,
    ];

    /** A membership with no check-in in this many days counts as dormant. */
    private const DORMANT_DAYS = 30;

    // ==================
    // FILTERS
    // ==================

    /**
     * Normalise raw query/stored input into the canonical filter set.
     *
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    public function normaliseFilters(array $input): array
    {
        // Every filter is one plain value. ?status[]=x arrives as an array and
        // used to hit a string cast and answer with a 500.
        $input = array_filter($input, static fn (mixed $value): bool => $value === null || is_scalar($value));

        $range = (string) ($input['range'] ?? 'last_30');
        if (! in_array($range, self::RANGES, true)) {
            $range = 'last_30';
        }

        [$from, $to] = $this->resolveRange($range, $input);

        $compare = (string) ($input['compare'] ?? 'previous_period');
        if (! in_array($compare, ['previous_period', 'previous_year', 'none'], true)) {
            $compare = 'previous_period';
        }

        $status = (string) ($input['status'] ?? 'all');
        if (! in_array($status, array_merge(['all'], self::STATUSES), true)) {
            $status = 'all';
        }

        $tableStatus = (string) ($input['table_status'] ?? 'all');
        if (! in_array($tableStatus, array_merge(['all'], self::STATUSES), true)) {
            $tableStatus = 'all';
        }

        $sort = (string) ($input['sort'] ?? 'growth_desc');
        if (! in_array($sort, self::SORTS, true)) {
            $sort = 'growth_desc';
        }

        $perPage = (int) ($input['per_page'] ?? 10);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 10;
        }

        return [
            'range' => $range,
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'compare' => $compare,
            'search' => trim((string) ($input['search'] ?? '')),
            'region' => (string) ($input['region'] ?? 'all'),
            'status' => $status,
            'package' => (string) ($input['package'] ?? 'all'),
            'node' => (string) ($input['node'] ?? 'all'),
            'min_members' => max(0, (int) ($input['min_members'] ?? 0)),
            'trial_ending' => $this->boolean($input['trial_ending'] ?? false),
            'table_search' => trim((string) ($input['table_search'] ?? '')),
            'table_status' => $tableStatus,
            'risk_only' => $this->boolean($input['risk_only'] ?? false),
            'sort' => $sort,
            'per_page' => $perPage,
            'page' => max(1, (int) ($input['page'] ?? 1)),
        ];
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
            'last_90' => [$today->copy()->subDays(89)->startOfDay(), $today],
            'this_month' => [$today->copy()->startOfMonth(), $today],
            'last_month' => [
                $today->copy()->subMonthNoOverflow()->startOfMonth(),
                $today->copy()->subMonthNoOverflow()->endOfMonth(),
            ],
            'this_year' => [$today->copy()->startOfYear(), $today],
            'custom' => $this->customRange($input, $today),
            default => [$today->copy()->subDays(29)->startOfDay(), $today],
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

        $gyms = $this->filteredGyms($filters);
        $rows = $this->gymRows($gyms, $from, $to, $previousFrom, $previousTo);
        $rows = $this->applyMetricFilters($rows, $filters);
        $ids = $rows->pluck('id')->all();

        return [
            'filters' => $filters,
            'options' => $this->filterOptions(),
            'comparison' => $previousFrom === null ? null : [
                'from' => $previousFrom->toDateString(),
                'to' => $previousTo->toDateString(),
            ],
            'timezone' => (string) config('app.timezone', 'UTC'),
            'generatedAt' => now()->toIso8601String(),
            'kpis' => $this->kpis($rows, $ids, $from, $to, $previousFrom, $previousTo),
            'growth' => $this->growth($ids, $from, $to),
            'health' => $this->health($rows),
            'membershipActivity' => $this->membershipActivity($ids, $from, $to),
            'topRegions' => $this->topRegions($rows),
            'table' => $this->table($rows, $filters, $exportAll),
        ];
    }

    /**
     * The report as CSV: the KPI block, then every row of the gym table.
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
        fputcsv($handle, [
            'Gym', 'Owner', 'Status', 'Package', 'Region', 'Server node',
            'Members', 'Active memberships', 'New members', 'Growth %',
            'Attendance today', 'Churn risk', 'Last activity',
        ]);
        foreach ($payload['table']['rows'] as $row) {
            // A gym on a client node has no figure for most columns: say so, not 0.
            $onNode = (bool) ($row['onClientNode'] ?? false);

            // Gym and owner names are typed in at signup.
            fputcsv($handle, CsvCell::row([
                $row['name'],
                $row['owner'],
                $row['statusLabel'],
                $row['package'],
                $row['region'],
                $row['node'],
                $row['members'] ?? 'Not available',
                $row['activeMemberships'] ?? 'Not available',
                $row['newMembers'] ?? 'Not available',
                $onNode ? 'Not available' : $row['growthPct'],
                $row['attendanceToday'] ?? 'Not available',
                $row['riskLabel'],
                $onNode ? 'Not available' : ($row['lastActivityAt'] ?? ''),
            ]));
        }

        rewind($handle);
        $csv = (string) stream_get_contents($handle);
        fclose($handle);

        return $csv;
    }

    /**
     * Short human summary of a filter set, for schedule listings and emails.
     *
     * @param  array<string, mixed>  $filters
     */
    public function describeFilters(array $filters): string
    {
        $parts = [];

        $parts[] = match ($filters['range'] ?? 'last_30') {
            'last_7' => 'Last 7 days',
            'last_90' => 'Last 90 days',
            'this_month' => 'This month',
            'last_month' => 'Last month',
            'this_year' => 'This year',
            'custom' => sprintf('%s to %s', $filters['from'] ?? '', $filters['to'] ?? ''),
            default => 'Last 30 days',
        };

        if (($filters['status'] ?? 'all') !== 'all') {
            $parts[] = ucfirst((string) $filters['status']) . ' gyms';
        }

        if (($filters['region'] ?? 'all') !== 'all') {
            $parts[] = (string) $filters['region'];
        }

        if (($filters['package'] ?? 'all') !== 'all') {
            $package = GymPackage::query()->find((int) $filters['package']);
            if ($package) {
                $parts[] = $package->name . ' package';
            }
        }

        if (($filters['node'] ?? 'all') !== 'all') {
            $node = ServerNode::query()->find((int) $filters['node']);
            if ($node) {
                $parts[] = 'Node ' . $node->name;
            }
        }

        if (! empty($filters['search'])) {
            $parts[] = 'matching "' . $filters['search'] . '"';
        }

        if (! empty($filters['risk_only'])) {
            $parts[] = 'at-risk only';
        }

        return implode(' · ', $parts);
    }

    /**
     * @return array{0: ?Carbon, 1: ?Carbon}
     */
    private function comparisonRange(string $compare, Carbon $from, Carbon $to): array
    {
        if ($compare === 'none') {
            return [null, null];
        }

        if ($compare === 'previous_year') {
            return [$from->copy()->subYear(), $to->copy()->subYear()];
        }

        $days = max(1, (int) $from->diffInDays($to) + 1);

        return [$from->copy()->subDays($days)->startOfDay(), $from->copy()->subSecond()];
    }

    /**
     * Gyms matching the page-level filters, with the relations the rows need.
     *
     * @param  array<string, mixed>  $filters
     */
    private function filteredGyms(array $filters): Collection
    {
        $query = Gym::query()
            ->select([
                'id', 'uuid', 'name', 'slug', 'city', 'county', 'gym_package_id',
                'server_node_id', 'subscription_status', 'trial_ends_at', 'is_active', 'created_at',
            ])
            ->with([
                'gymPackage:id,name',
                'serverNode:id,name,region,is_admin_node,stats',
            ]);

        if ($filters['search'] !== '') {
            $term = '%' . str_replace(['%', '_'], ['\%', '\_'], $filters['search']) . '%';
            $query->where(function ($builder) use ($term): void {
                $builder->where('name', 'like', $term)
                    ->orWhere('slug', 'like', $term)
                    ->orWhere('city', 'like', $term)
                    ->orWhere('county', 'like', $term)
                    ->orWhereIn('id', User::query()
                        ->where('role', User::ROLE_GYM_OWNER)
                        ->whereNotNull('gym_id')
                        ->where(fn ($owner) => $owner->where('name', 'like', $term)->orWhere('email', 'like', $term))
                        ->select('gym_id'));
            });
        }

        if ($filters['package'] !== 'all') {
            $query->where('gym_package_id', (int) $filters['package']);
        }

        if ($filters['node'] !== 'all') {
            $query->where('server_node_id', (int) $filters['node']);
        }

        if ($filters['trial_ending']) {
            $query->whereNotNull('trial_ends_at')
                ->whereBetween('trial_ends_at', [now(), now()->addDays(30)]);
        }

        $gyms = $query->orderBy('name')->get();

        // Region and status are derived values, so they are filtered in PHP
        // against the same helpers the rows and charts use.
        if ($filters['region'] !== 'all') {
            $gyms = $gyms->filter(fn (Gym $gym) => $this->regionOf($gym) === $filters['region']);
        }

        if ($filters['status'] !== 'all') {
            $gyms = $gyms->filter(fn (Gym $gym) => $this->deriveStatus($gym) === $filters['status']);
        }

        return $gyms->values();
    }

    /**
     * One row of live metrics per gym. All aggregates are fetched in bulk and
     * keyed by gym id rather than queried per gym.
     */
    private function gymRows(Collection $gyms, Carbon $from, Carbon $to, ?Carbon $previousFrom, ?Carbon $previousTo): Collection
    {
        $ids = $gyms->pluck('id')->all();
        if ($ids === []) {
            return collect();
        }

        $members = $this->countBy(User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids));

        $activeMemberships = $this->countBy(
            Membership::withoutGymScope()->where('status', Membership::STATUS_ACTIVE)->whereIn('gym_id', $ids)
        );

        $newMembers = $this->countBy(
            User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids)->whereBetween('created_at', [$from, $to])
        );

        $previousMembers = $previousFrom === null ? collect() : $this->countBy(
            User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids)->whereBetween('created_at', [$previousFrom, $previousTo])
        );

        $attendance = $this->countBy(
            CheckIn::withoutGymScope()->whereIn('gym_id', $ids)->whereBetween('checked_in_at', [now()->startOfDay(), now()->endOfDay()])
        );

        // Dormant = active membership with no check-in inside the dormancy window.
        $dormant = $this->countBy(
            Membership::withoutGymScope()
                ->where('status', Membership::STATUS_ACTIVE)
                ->whereIn('gym_id', $ids)
                ->where(function ($builder): void {
                    $builder->whereNull('last_check_in_at')
                        ->orWhere('last_check_in_at', '<', now()->subDays(self::DORMANT_DAYS));
                })
        );

        $lost = $this->countBy(
            Membership::withoutGymScope()
                ->whereIn('gym_id', $ids)
                ->whereIn('status', [Membership::STATUS_CANCELLED, Membership::STATUS_EXPIRED])
                ->where('updated_at', '>=', now()->subDays(self::DORMANT_DAYS))
        );

        $lastCheckIn = CheckIn::withoutGymScope()
            ->whereIn('gym_id', $ids)
            ->selectRaw('gym_id, MAX(checked_in_at) as last_at')
            ->groupBy('gym_id')
            ->pluck('last_at', 'gym_id');

        $lastAudit = AuditLog::withoutGymScope()
            ->whereIn('gym_id', $ids)
            ->selectRaw('gym_id, MAX(created_at) as last_at')
            ->groupBy('gym_id')
            ->pluck('last_at', 'gym_id');

        $owners = User::query()
            ->where('role', User::ROLE_GYM_OWNER)
            ->whereIn('gym_id', $ids)
            ->orderBy('id')
            ->get(['gym_id', 'name'])
            ->groupBy('gym_id')
            ->map(fn ($group) => (string) $group->first()->name);

        return $gyms->map(function (Gym $gym) use (
            $members, $activeMemberships, $newMembers, $previousMembers, $attendance,
            $dormant, $lost, $lastCheckIn, $lastAudit, $owners, $previousFrom
        ): array {
            $status = $this->deriveStatus($gym);

            // A gym on a client node keeps its members, memberships and check-ins
            // in that node's database; the tables here hold nothing for it, or an
            // old copy from before it moved. The node's heartbeat reports the two
            // totals. Everything else is unknown here, so it is left empty and the
            // gym gets no churn score, rather than being scored as an empty gym.
            if ($gym->serverNode !== null && ! $gym->serverNode->is_admin_node) {
                return $this->clientNodeGymRow($gym, $status, $owners[$gym->id] ?? null);
            }

            $active = (int) ($activeMemberships[$gym->id] ?? 0);
            $current = (int) ($newMembers[$gym->id] ?? 0);
            $previous = (int) ($previousMembers[$gym->id] ?? 0);
            $risk = $this->churnRisk($status, $active, (int) ($dormant[$gym->id] ?? 0), (int) ($lost[$gym->id] ?? 0));
            $lastActivity = $this->latestOf($lastCheckIn[$gym->id] ?? null, $lastAudit[$gym->id] ?? null);

            return [
                'id' => (int) $gym->id,
                'name' => (string) $gym->name,
                'initials' => $this->initials((string) $gym->name),
                'owner' => $owners[$gym->id] ?? 'No owner assigned',
                'onClientNode' => false,
                'href' => url('/admin/gyms/' . $gym->slug),
                'status' => $status,
                'statusLabel' => ucfirst($status),
                'package' => $gym->gymPackage?->name ?? 'No package',
                'region' => $this->regionOf($gym),
                'node' => $gym->serverNode?->name ?? 'Unassigned',
                'members' => (int) ($members[$gym->id] ?? 0),
                'activeMemberships' => $active,
                'newMembers' => $current,
                'previousMembers' => $previous,
                'growthPct' => $previousFrom === null ? null : $this->trendPercent($current, $previous),
                'growthDirection' => $previousFrom === null ? 'flat' : $this->direction($current, $previous),
                'attendanceToday' => (int) ($attendance[$gym->id] ?? 0),
                'dormantMemberships' => (int) ($dormant[$gym->id] ?? 0),
                'riskScore' => $risk['score'],
                'risk' => $risk['level'],
                'riskLabel' => ucfirst($risk['level']),
                'lastActivityAt' => $lastActivity?->toIso8601String(),
                'createdAt' => $gym->created_at?->toIso8601String(),
            ];
        })->values();
    }

    /**
     * The row for a gym hosted on a client node: the member and active
     * membership totals from the node's last heartbeat, and null for every
     * figure the heartbeat does not carry.
     *
     * @return array<string, mixed>
     */
    private function clientNodeGymRow(Gym $gym, string $status, ?string $owner): array
    {
        $reported = $gym->uuid ? $gym->serverNode->getGymStatsByUuid((string) $gym->uuid) : null;
        $count = fn (string $key): ?int => is_numeric($reported[$key] ?? null) ? (int) $reported[$key] : null;

        return [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'initials' => $this->initials((string) $gym->name),
            // The owner's account is on the client node too.
            'owner' => $owner ?? 'Not available',
            'onClientNode' => true,
            'href' => url('/admin/gyms/' . $gym->slug),
            'status' => $status,
            'statusLabel' => ucfirst($status),
            'package' => $gym->gymPackage?->name ?? 'No package',
            'region' => $this->regionOf($gym),
            'node' => (string) $gym->serverNode->name,
            'members' => $count('member_count'),
            'activeMemberships' => $count('active_membership_count'),
            'newMembers' => null,
            'previousMembers' => null,
            'growthPct' => null,
            'growthDirection' => 'flat',
            'attendanceToday' => null,
            'dormantMemberships' => null,
            'riskScore' => null,
            'risk' => 'unknown',
            'riskLabel' => 'Not available',
            'lastActivityAt' => null,
            'createdAt' => $gym->created_at?->toIso8601String(),
        ];
    }

    /**
     * Filters that depend on computed metrics rather than columns.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyMetricFilters(Collection $rows, array $filters): Collection
    {
        if ($filters['min_members'] > 0) {
            $rows = $rows->filter(fn (array $row) => $row['members'] >= $filters['min_members']);
        }

        return $rows->values();
    }

    // ==================
    // SECTIONS
    // ==================

    /**
     * @return array<int, array<string, mixed>>
     */
    private function kpis(Collection $rows, array $ids, Carbon $from, Carbon $to, ?Carbon $previousFrom, ?Carbon $previousTo): array
    {
        $totalGyms = $rows->count();
        $activeGyms = $rows->where('status', 'active')->count();
        $totalMembers = (int) $rows->sum('members');
        $activeMemberships = (int) $rows->sum('activeMemberships');
        $atRisk = $rows->where('risk', 'high')->count();

        $newGyms = $ids === [] ? 0 : Gym::query()->whereIn('id', $ids)->whereBetween('created_at', [$from, $to])->count();
        $newGymsPrev = ($ids === [] || $previousFrom === null) ? 0 : Gym::query()->whereIn('id', $ids)->whereBetween('created_at', [$previousFrom, $previousTo])->count();

        $newMembers = (int) $rows->sum('newMembers');
        $newMembersPrev = (int) $rows->sum('previousMembers');

        $sparks = $this->kpiSparklines($rows, $ids, $from, $to);

        return [
            [
                'key' => 'totalGyms',
                'label' => 'Total gyms',
                'hint' => 'Every gym matching the current filters.',
                'value' => $totalGyms,
                'badge' => $newGyms > 0 ? sprintf('+%d in this period', $newGyms) : null,
                'badgeTone' => 'blue',
                'note' => $this->regionNote($rows),
                'trendPct' => $this->trendPercent($newGyms, $newGymsPrev),
                'direction' => $this->direction($newGyms, $newGymsPrev),
                'spark' => $sparks['gyms'],
            ],
            [
                'key' => 'activeGyms',
                'label' => 'Active gyms',
                'hint' => 'Gyms on a paid subscription that is up to date.',
                'value' => $activeGyms,
                'badge' => $totalGyms > 0 ? sprintf('%s%% of total', $this->pct($activeGyms, $totalGyms)) : null,
                'badgeTone' => 'green',
                'note' => sprintf('%d on trial, %d paused', $rows->where('status', 'trial')->count(), $rows->where('status', 'paused')->count()),
                'trendPct' => null,
                'direction' => 'flat',
                'spark' => $sparks['activeGyms'],
            ],
            [
                'key' => 'totalMembers',
                'label' => 'Total members',
                'hint' => 'Member accounts across the filtered gyms.',
                'value' => $totalMembers,
                'badge' => $previousFrom === null ? null : sprintf('%s%%', $this->signed($this->trendPercent($newMembers, $newMembersPrev))),
                'badgeTone' => $this->direction($newMembers, $newMembersPrev) === 'down' ? 'rose' : 'green',
                'note' => sprintf('%s joined in this period', number_format($newMembers)),
                'trendPct' => $this->trendPercent($newMembers, $newMembersPrev),
                'direction' => $this->direction($newMembers, $newMembersPrev),
                'spark' => $sparks['members'],
            ],
            [
                'key' => 'activeMemberships',
                'label' => 'Active memberships',
                'hint' => 'Memberships currently in the active state.',
                'value' => $activeMemberships,
                'badge' => $totalMembers > 0 ? sprintf('%s%% of members', $this->pct($activeMemberships, $totalMembers)) : null,
                'badgeTone' => 'blue',
                'note' => sprintf('%s dormant for %d+ days', number_format((int) $rows->sum('dormantMemberships')), self::DORMANT_DAYS),
                'trendPct' => null,
                'direction' => 'flat',
                'spark' => $sparks['memberships'],
            ],
            [
                'key' => 'atRiskGyms',
                'label' => 'At-risk gyms',
                'hint' => 'Gyms scoring high on members who stopped coming in, recent cancellations and unpaid billing.',
                'value' => $atRisk,
                'badge' => $atRisk > 0 ? 'Needs attention' : 'All clear',
                'badgeTone' => $atRisk > 0 ? 'rose' : 'green',
                'note' => $totalGyms > 0 ? sprintf('%s%% of total', $this->pct($atRisk, $totalGyms)) : 'No gyms in range',
                'trendPct' => null,
                'direction' => 'flat',
                'spark' => $sparks['atRisk'],
            ],
        ];
    }

    /**
     * Cumulative day-by-day counts across the selected range, used for the KPI
     * sparklines. Counts are bucketed by created_at for the records that hold
     * each state today — historical state transitions are not retained.
     *
     * @return array<string, array<int, int>>
     */
    private function kpiSparklines(Collection $rows, array $ids, Carbon $from, Carbon $to): array
    {
        $dates = $this->dateRange($from, $to);
        if ($ids === []) {
            $zeros = array_fill(0, count($dates), 0);

            return ['gyms' => $zeros, 'activeGyms' => $zeros, 'members' => $zeros, 'memberships' => $zeros, 'atRisk' => $zeros];
        }

        $activeIds = $rows->where('status', 'active')->pluck('id')->all();
        $riskIds = $rows->where('risk', 'high')->pluck('id')->all();

        return [
            'gyms' => $this->cumulativeByDay(Gym::query()->whereIn('id', $ids), 'created_at', $dates, $from),
            'activeGyms' => $activeIds === []
                ? array_fill(0, count($dates), 0)
                : $this->cumulativeByDay(Gym::query()->whereIn('id', $activeIds), 'created_at', $dates, $from),
            'members' => $this->cumulativeByDay(
                User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids),
                'created_at',
                $dates,
                $from
            ),
            'memberships' => $this->cumulativeByDay(
                Membership::withoutGymScope()->where('status', Membership::STATUS_ACTIVE)->whereIn('gym_id', $ids),
                'created_at',
                $dates,
                $from
            ),
            'atRisk' => $riskIds === []
                ? array_fill(0, count($dates), 0)
                : $this->cumulativeByDay(Gym::query()->whereIn('id', $riskIds), 'created_at', $dates, $from),
        ];
    }

    /**
     * Gym and member growth over the range, bucketed to keep the axis readable.
     *
     * @return array<string, mixed>
     */
    private function growth(array $ids, Carbon $from, Carbon $to): array
    {
        $dates = $this->dateRange($from, $to);
        $granularity = $this->granularityFor(count($dates));

        if ($ids === []) {
            return [
                'granularity' => $granularity,
                'labels' => [],
                'series' => ['gyms' => ['total' => [], 'new' => []], 'members' => ['total' => [], 'new' => []]],
                'peak' => null,
            ];
        }

        $gymsPerDay = $this->countByDay(Gym::query()->whereIn('id', $ids), 'created_at', $from, $to);
        $membersPerDay = $this->countByDay(
            User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids),
            'created_at',
            $from,
            $to
        );

        $gymsBefore = Gym::query()->whereIn('id', $ids)->where('created_at', '<', $from)->count();
        $membersBefore = User::query()->where('role', User::ROLE_MEMBER)->whereIn('gym_id', $ids)->where('created_at', '<', $from)->count();

        $labels = [];
        $gymTotals = [];
        $gymNew = [];
        $memberTotals = [];
        $memberNew = [];
        $currentBucket = null;
        $gymRunning = $gymsBefore;
        $memberRunning = $membersBefore;

        foreach ($dates as $date) {
            $bucket = $this->bucketOf($date, $granularity);
            if ($bucket !== $currentBucket) {
                $currentBucket = $bucket;
                $labels[] = $this->bucketLabel($bucket, $granularity);
                $gymNew[] = 0;
                $memberNew[] = 0;
                $gymTotals[] = 0;
                $memberTotals[] = 0;
            }

            $last = count($labels) - 1;
            $gymRunning += (int) ($gymsPerDay[$date] ?? 0);
            $memberRunning += (int) ($membersPerDay[$date] ?? 0);
            $gymNew[$last] += (int) ($gymsPerDay[$date] ?? 0);
            $memberNew[$last] += (int) ($membersPerDay[$date] ?? 0);
            $gymTotals[$last] = $gymRunning;
            $memberTotals[$last] = $memberRunning;
        }

        $peakIndex = $memberNew === [] ? null : array_search(max($memberNew), $memberNew, true);

        return [
            'granularity' => $granularity,
            'labels' => $labels,
            'series' => [
                'gyms' => ['total' => $gymTotals, 'new' => $gymNew],
                'members' => ['total' => $memberTotals, 'new' => $memberNew],
            ],
            'peak' => ($peakIndex === false || $peakIndex === null || max($memberNew) === 0) ? null : [
                'index' => (int) $peakIndex,
                'label' => $labels[$peakIndex],
                'newMembers' => max($memberNew),
            ],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function health(Collection $rows): array
    {
        $total = $rows->count();
        $segments = [];
        $weighted = 0;

        foreach (self::STATUSES as $status) {
            $count = $rows->where('status', $status)->count();
            $weighted += $count * self::HEALTH_WEIGHTS[$status];
            $segments[] = [
                'key' => $status,
                'label' => ucfirst($status),
                'count' => $count,
                'pct' => $this->pct($count, $total),
            ];
        }

        return [
            'total' => $total,
            'segments' => $segments,
            'score' => $total === 0 ? 0 : (int) round($weighted / $total),
        ];
    }

    /**
     * Membership activity per bucket, with each membership counted once in its
     * most severe state: overdue beats expiring, expiring beats active.
     *
     * @return array<string, mixed>
     */
    private function membershipActivity(array $ids, Carbon $from, Carbon $to): array
    {
        $buckets = $this->activityBuckets($from, $to);

        if ($ids === []) {
            return ['labels' => [], 'series' => ['active' => [], 'expiring' => [], 'overdue' => []]];
        }

        $memberships = Membership::withoutGymScope()
            ->whereIn('gym_id', $ids)
            ->whereNotIn('status', [Membership::STATUS_CANCELLED])
            ->where(function ($builder) use ($to): void {
                $builder->whereNull('start_date')->orWhere('start_date', '<=', $to);
            })
            ->get(['id', 'status', 'start_date', 'end_date', 'next_billing_date', 'last_payment_date']);

        $labels = [];
        $active = [];
        $expiring = [];
        $overdue = [];

        foreach ($buckets as $bucket) {
            $labels[] = $bucket['label'];
            $activeCount = 0;
            $expiringCount = 0;
            $overdueCount = 0;

            foreach ($memberships as $membership) {
                $start = $membership->start_date;
                $end = $membership->end_date;

                $started = $start === null || $start->lte($bucket['end']);
                $notEnded = $end === null || $end->gte($bucket['start']);
                if (! $started || ! $notEnded) {
                    continue;
                }

                $billing = $membership->next_billing_date;
                $lastPaid = $membership->last_payment_date;
                $isOverdue = $billing !== null
                    && $billing->lte($bucket['end'])
                    && ($lastPaid === null || $lastPaid->lt($billing));

                if ($isOverdue) {
                    $overdueCount++;

                    continue;
                }

                if ($end !== null && $end->between($bucket['start'], $bucket['end'])) {
                    $expiringCount++;

                    continue;
                }

                $activeCount++;
            }

            $active[] = $activeCount;
            $expiring[] = $expiringCount;
            $overdue[] = $overdueCount;
        }

        return [
            'labels' => $labels,
            'series' => ['active' => $active, 'expiring' => $expiring, 'overdue' => $overdue],
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function topRegions(Collection $rows): array
    {
        $total = $rows->count();
        $grouped = $rows->groupBy('region')
            ->map(fn (Collection $group, string $region) => [
                'name' => $region,
                'count' => $group->count(),
                'members' => (int) $group->sum('members'),
                'pct' => $this->pct($group->count(), $total),
            ])
            ->sortByDesc('count')
            ->values();

        return [
            'total' => $total,
            'rows' => $grouped->take(6)->all(),
        ];
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function table(Collection $rows, array $filters, bool $exportAll): array
    {
        if ($filters['table_search'] !== '') {
            $needle = mb_strtolower($filters['table_search']);
            $rows = $rows->filter(fn (array $row) => str_contains(mb_strtolower($row['name']), $needle)
                || str_contains(mb_strtolower($row['owner']), $needle));
        }

        if ($filters['table_status'] !== 'all') {
            $rows = $rows->filter(fn (array $row) => $row['status'] === $filters['table_status']);
        }

        if ($filters['risk_only']) {
            $rows = $rows->filter(fn (array $row) => in_array($row['risk'], ['medium', 'high'], true));
        }

        $rows = $this->sortRows($rows->values(), $filters['sort']);

        $total = $rows->count();
        $perPage = $exportAll ? max(1, $total) : $filters['per_page'];
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
        $page = min($filters['page'], $lastPage);
        $slice = $rows->slice(($page - 1) * $perPage, $perPage)->values();

        return [
            'rows' => $slice->all(),
            'total' => $total,
            'page' => $page,
            'perPage' => $perPage,
            'lastPage' => $lastPage,
            'from' => $total === 0 ? 0 : (($page - 1) * $perPage) + 1,
            'to' => $total === 0 ? 0 : (($page - 1) * $perPage) + $slice->count(),
        ];
    }

    private function sortRows(Collection $rows, string $sort): Collection
    {
        $riskOrder = ['high' => 3, 'medium' => 2, 'low' => 1, 'unknown' => 0];

        return match ($sort) {
            'growth_asc' => $rows->sortBy(fn (array $row) => $row['growthPct'] ?? 0)->values(),
            'members_desc' => $rows->sortByDesc('members')->values(),
            'members_asc' => $rows->sortBy('members')->values(),
            'attendance_desc' => $rows->sortByDesc('attendanceToday')->values(),
            'risk_desc' => $rows->sortByDesc(fn (array $row) => [$riskOrder[$row['risk']], $row['riskScore']])->values(),
            'name_asc' => $rows->sortBy(fn (array $row) => mb_strtolower($row['name']))->values(),
            'activity_desc' => $rows->sortByDesc(fn (array $row) => $row['lastActivityAt'] ?? '')->values(),
            default => $rows->sortByDesc(fn (array $row) => $row['growthPct'] ?? 0)->values(),
        };
    }

    /**
     * Filter dropdown contents, built from what actually exists in the data.
     *
     * @return array<string, mixed>
     */
    private function filterOptions(): array
    {
        $regions = Gym::query()
            ->get(['city', 'county'])
            ->map(fn (Gym $gym) => $this->regionOf($gym))
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [
            'regions' => $regions,
            'statuses' => array_map(fn (string $status) => ['value' => $status, 'label' => ucfirst($status)], self::STATUSES),
            'packages' => GymPackage::query()->orderBy('name')->get(['id', 'name'])
                ->map(fn (GymPackage $package) => ['value' => (string) $package->id, 'label' => (string) $package->name])->all(),
            'nodes' => ServerNode::query()->orderBy('name')->get(['id', 'name', 'region'])
                ->map(fn (ServerNode $node) => ['value' => (string) $node->id, 'label' => (string) $node->name])->all(),
        ];
    }

    // ==================
    // HELPERS
    // ==================

    /**
     * @return Collection<int, int>
     */
    private function countBy($query): Collection
    {
        return $query->selectRaw('gym_id, COUNT(*) as aggregate')->groupBy('gym_id')->pluck('aggregate', 'gym_id');
    }

    /**
     * @return Collection<string, int>
     */
    private function countByDay($query, string $column, Carbon $from, Carbon $to): Collection
    {
        return $query->whereBetween($column, [$from, $to])
            ->selectRaw("DATE({$column}) as bucket, COUNT(*) as aggregate")
            ->groupBy('bucket')
            ->pluck('aggregate', 'bucket');
    }

    /**
     * @param  array<int, string>  $dates
     * @return array<int, int>
     */
    private function cumulativeByDay($query, string $column, array $dates, Carbon $from): array
    {
        $base = (clone $query)->where($column, '<', $from)->count();
        $perDay = $this->countByDay($query, $column, $from, Carbon::parse(end($dates))->endOfDay());

        $series = [];
        $running = $base;
        foreach ($dates as $date) {
            $running += (int) ($perDay[$date] ?? 0);
            $series[] = $running;
        }

        return $series;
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

    private function granularityFor(int $days): string
    {
        return match (true) {
            $days <= 31 => 'daily',
            $days <= 182 => 'weekly',
            default => 'monthly',
        };
    }

    private function bucketOf(string $date, string $granularity): string
    {
        $day = Carbon::parse($date);

        return match ($granularity) {
            'weekly' => $day->startOfWeek()->toDateString(),
            'monthly' => $day->startOfMonth()->toDateString(),
            default => $date,
        };
    }

    private function bucketLabel(string $bucket, string $granularity): string
    {
        $day = Carbon::parse($bucket);

        return match ($granularity) {
            'monthly' => $day->format('M Y'),
            default => $day->format('M j'),
        };
    }

    /**
     * Between 4 and 8 buckets across the range for the membership activity bars.
     *
     * @return array<int, array{label: string, start: Carbon, end: Carbon}>
     */
    private function activityBuckets(Carbon $from, Carbon $to): array
    {
        $days = max(1, (int) $from->diffInDays($to) + 1);
        $size = max(1, (int) ceil($days / 6));

        $buckets = [];
        $cursor = $from->copy()->startOfDay();
        while ($cursor->lte($to)) {
            $end = $cursor->copy()->addDays($size - 1)->endOfDay();
            if ($end->gt($to)) {
                $end = $to->copy();
            }

            $buckets[] = [
                'label' => $size === 1
                    ? $cursor->format('M j')
                    : sprintf('%s – %s', $cursor->format('M j'), $end->format('M j')),
                'start' => $cursor->copy()->startOfDay(),
                'end' => $end->copy(),
            ];

            $cursor = $end->copy()->addDay()->startOfDay();
        }

        return $buckets;
    }

    private function deriveStatus(Gym $gym): string
    {
        if (! $gym->is_active) {
            return 'suspended';
        }

        return match ((string) $gym->subscription_status) {
            'trial', 'active_trial' => 'trial',
            'active' => 'active',
            'past_due', 'paused', 'unpaid', 'incomplete' => 'paused',
            default => 'suspended',
        };
    }

    private function regionOf(Gym $gym): string
    {
        $region = trim((string) ($gym->county ?? ''));
        if ($region !== '') {
            return $region;
        }

        $city = trim((string) ($gym->city ?? ''));

        return $city !== '' ? $city : 'Unassigned';
    }

    /**
     * Churn risk from three live signals: how many active members have stopped
     * turning up, how many memberships were lost recently, and whether the gym's
     * own subscription is lapsing.
     *
     * @return array{score: int, level: string}
     */
    private function churnRisk(string $status, int $activeMemberships, int $dormant, int $lost): array
    {
        $score = 0;

        if ($activeMemberships > 0) {
            $score += (int) round(min(1, $dormant / $activeMemberships) * 50);
            $score += (int) round(min(1, $lost / max(1, $activeMemberships + $lost)) * 30);
        } else {
            // No active memberships is the strongest churn signal there is.
            $score += 45;
        }

        $score += match ($status) {
            'paused' => 20,
            'suspended' => 35,
            default => 0,
        };

        $score = min(100, $score);

        return [
            'score' => $score,
            'level' => match (true) {
                $score >= 60 => 'high',
                $score >= 30 => 'medium',
                default => 'low',
            },
        ];
    }

    private function latestOf(?string $first, ?string $second): ?Carbon
    {
        $dates = array_filter([
            $first ? Carbon::parse($first) : null,
            $second ? Carbon::parse($second) : null,
        ]);

        if ($dates === []) {
            return null;
        }

        return collect($dates)->sortDesc()->first();
    }

    private function regionNote(Collection $rows): string
    {
        $regions = $rows->pluck('region')->unique()->count();

        return match (true) {
            $regions === 0 => 'No gyms in range',
            $regions === 1 => sprintf('In %s', $rows->first()['region']),
            default => sprintf('Across %d regions', $regions),
        };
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
