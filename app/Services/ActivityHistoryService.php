<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Terminal;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;

/**
 * Builds the payload for the Check-In History page (/dashboard/activity).
 *
 * Assumes TenantContext::applyGymTimezone() has already run for the request,
 * so PHP and the DB session share the gym's timezone and Carbon values on
 * models are already local.
 */
class ActivityHistoryService
{
    public const METHODS = ['pin', 'fingerprint', 'qr_code', 'manual', 'card', 'guest'];
    public const STATUSES = ['success', 'denied', 'override'];
    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];
    public const EXPORT_ROW_LIMIT = 20000;
    protected const EXPORT_BATCH_SIZE = 500;

    private const POLICY_REASONS = ['visit_limit_reached', 'access_restricted', 'gym_at_capacity', 'already_checked_in'];
    private const MAX_RANGE_DAYS = 366;
    private const MEMBER_OPTION_LIMIT = 200;

    /** @var Collection<int, Terminal>|null */
    private ?Collection $terminalDirectory = null;

    public function normaliseFilters(array $query, string $timezone): array
    {
        $today = Carbon::now($timezone)->startOfDay();

        $from = $this->parseDate($query['from'] ?? null, $timezone) ?? $today->copy();
        $to = $this->parseDate($query['to'] ?? null, $timezone) ?? $today->copy();

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        if ($from->diffInDays($to) > self::MAX_RANGE_DAYS) {
            $from = $to->copy()->subDays(self::MAX_RANGE_DAYS);
        }

        $method = (string) ($query['method'] ?? '');
        if (!in_array($method, self::METHODS, true)) {
            $method = '';
        }

        $status = (string) ($query['status'] ?? '');
        if (!in_array($status, self::STATUSES, true)) {
            $status = '';
        }

        $perPage = (int) ($query['per_page'] ?? 10);
        if (!in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = 10;
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'search' => trim((string) ($query['search'] ?? '')),
            'member' => max(0, (int) ($query['member'] ?? 0)),
            'terminal' => trim((string) ($query['terminal'] ?? '')),
            'method' => $method,
            'status' => $status,
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'per_page' => $perPage,
        ];
    }

    public function build(int $gymId, User $viewer, array $filters, string $timezone): array
    {
        $now = Carbon::now($timezone);
        $canSeeCaptures = $viewer->isSoftwareAdmin() || $viewer->canManageGym();

        return array_merge(
            [
                'generated_at' => $now->toIso8601String(),
                'timezone' => $timezone,
                'filters' => $filters,
                'stats' => $this->stats($gymId, $now),
                'filter_options' => $this->filterOptions($gymId, $filters),
                'widgets' => [
                    'busiest_hours' => $this->busiestHours($gymId, $now),
                    'repeat_visitors' => $this->repeatVisitors($gymId, $now),
                    'access_exceptions' => $this->accessExceptions($gymId, $now),
                ],
            ],
            $this->records($gymId, $filters, $timezone, $canSeeCaptures),
        );
    }

    /**
     * Rows for the CSV export, respecting the current filters.
     *
     * @return \Generator<int, array<int, string>>
     */
    public function exportRows(int $gymId, array $filters, string $timezone): \Generator
    {
        yield [
            'Date', 'Time', 'Member', 'Member #', 'Plan', 'Method', 'Terminal', 'Location',
            'Status', 'Reason', 'Checked out', 'Duration', 'Override by', 'Note',
        ];

        $query = $this->filteredQuery($gymId, $filters, $timezone)
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->limit(self::EXPORT_ROW_LIMIT);

        // cursor() reads the rows with one query, so a check-in that lands
        // while the file downloads cannot shift a page and repeat a row. But
        // it skips with(), and loading the member, plan and override user one
        // row at a time ran tens of thousands of queries on a busy month:
        // long enough to time out and leave the owner a cut-off file. So the
        // relations are loaded once per batch of rows instead.
        foreach ($query->cursor()->chunk(static::EXPORT_BATCH_SIZE) as $batch) {
            // Owners an admin set up and trainers are saved with only a name,
            // and full_name falls back to it, so name is loaded as well.
            $checkIns = (new EloquentCollection($batch->values()->all()))->load([
                'user' => $this->memberIncludingDeleted('id,first_name,last_name,name,email,gym_id,photo_path,member_number,role,deleted_at'),
                'membership.membershipPlan:id,name,billing_period,billing_interval',
                'overrideByUser:id,first_name,last_name,name,email',
            ]);

            foreach ($checkIns as $checkIn) {
                yield $this->exportRow($checkIn);
            }
        }
    }

    /**
     * @return array<int, string>
     */
    private function exportRow(CheckIn $checkIn): array
    {
        $checkedIn = $checkIn->checked_in_at;
        $checkedOut = $this->resolveCheckOut($checkIn);
        $status = $this->statusFor($checkIn);
        $plan = $checkIn->membership?->membershipPlan;

        return [
            $checkedIn?->toDateString() ?? '',
            $checkedIn?->format('H:i:s') ?? '',
            $this->memberName($checkIn),
            (string) ($checkIn->user?->member_number ?? ''),
            (string) ($plan?->name ?? ''),
            $this->methodLabel($checkIn->check_in_method),
            $this->terminalName($checkIn),
            trim((string) ($checkIn->location ?? '')),
            $status['label'],
            (string) ($status['reason'] ?? ''),
            $checkedOut?->format('Y-m-d H:i:s') ?? '',
            $this->durationLabel($checkIn, $checkedOut) ?? '',
            (string) ($checkIn->overrideByUser?->full_name ?? ''),
            trim((string) ($checkIn->override_reason ?? $checkIn->validation_message ?? '')),
        ];
    }

    private function stats(int $gymId, Carbon $now): array
    {
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $yesterdayStart = $todayStart->copy()->subDay();
        $yesterdayEnd = $todayStart->copy()->subSecond();

        $counts = function (Carbon $start, Carbon $end) use ($gymId): array {
            $base = CheckIn::query()
                ->where('gym_id', $gymId)
                ->whereBetween('checked_in_at', [$start, $end]);

            $avgDuration = (clone $base)
                ->successful()
                ->whereNotNull('checked_out_at')
                ->whereColumn('checked_out_at', '>', 'checked_in_at')
                ->where('checked_out_at', '<=', Carbon::now())
                ->selectRaw('AVG(TIMESTAMPDIFF(SECOND, checked_in_at, checked_out_at)) as avg_seconds')
                ->value('avg_seconds');

            return [
                'total' => (clone $base)->successful()->count(),
                'unique_members' => (clone $base)->successful()->whereNotNull('user_id')->distinct('user_id')->count('user_id'),
                'denied' => (clone $base)->failed()->count(),
                'avg_duration_seconds' => $avgDuration !== null ? (int) round((float) $avgDuration) : null,
            ];
        };

        $today = $counts($todayStart, $todayEnd);
        $yesterday = $counts($yesterdayStart, $yesterdayEnd);

        return [
            'total' => ['value' => $today['total'], 'previous' => $yesterday['total']],
            'unique_members' => ['value' => $today['unique_members'], 'previous' => $yesterday['unique_members']],
            'denied' => ['value' => $today['denied'], 'previous' => $yesterday['denied']],
            'avg_duration_seconds' => ['value' => $today['avg_duration_seconds'], 'previous' => $yesterday['avg_duration_seconds']],
        ];
    }

    private function records(int $gymId, array $filters, string $timezone, bool $canSeeCaptures): array
    {
        $paginator = $this->filteredQuery($gymId, $filters, $timezone)
            ->with([
                'user' => $this->memberIncludingDeleted('id,first_name,last_name,name,email,gym_id,photo_path,member_number,date_of_birth,gender,role,deleted_at'),
                'user.activeMembership.membershipPlan:id,name,billing_period,billing_interval',
                'membership.membershipPlan:id,name,billing_period,billing_interval',
                'webcamCapture.terminal',
                'overrideByUser:id,first_name,last_name,name,email',
            ])
            ->orderByDesc('checked_in_at')
            ->orderByDesc('id')
            ->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        $records = collect($paginator->items())
            ->map(fn (CheckIn $checkIn) => $this->record($checkIn, $gymId, $canSeeCaptures))
            ->values()
            ->all();

        $dayCounts = $this->filteredQuery($gymId, $filters, $timezone)
            ->selectRaw('DATE(checked_in_at) as day, COUNT(*) as total')
            ->groupBy('day')
            ->orderByDesc('day')
            ->limit(self::MAX_RANGE_DAYS + 1)
            ->pluck('total', 'day')
            ->map(fn ($total) => (int) $total)
            ->toArray();

        return [
            'records' => $records,
            'day_counts' => $dayCounts,
            'pagination' => [
                'page' => $paginator->currentPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
                'last_page' => $paginator->lastPage(),
                'from' => $paginator->firstItem(),
                'to' => $paginator->lastItem(),
            ],
        ];
    }

    private function record(CheckIn $checkIn, int $gymId, bool $canSeeCaptures): array
    {
        $checkedIn = $checkIn->checked_in_at;
        $checkedOut = $this->resolveCheckOut($checkIn);
        $status = $this->statusFor($checkIn);
        $user = $checkIn->user;
        $plan = $checkIn->membership?->membershipPlan ?? $user?->activeMembership?->membershipPlan;
        $activeMembership = $user?->activeMembership;
        $terminal = $this->matchTerminal($checkIn, $gymId);
        $name = $this->memberName($checkIn);
        $durationLabel = $this->durationLabel($checkIn, $checkedOut);

        $captureUrl = $canSeeCaptures && $checkIn->webcamCapture
            ? route('webcam-captures.image', ['webcamCapture' => $checkIn->webcam_capture_id], false)
            : null;

        // A failed PIN attempt does not prove who was at the terminal, so never
        // pair it with the member's profile photo (matches the live snapshot rule).
        $identityUnreliable = $checkIn->isFailed()
            && in_array($checkIn->failure_reason, ['invalid_pin', 'rate_limited'], true);
        // A deleted member's profile page and photo both 404.
        $isDeleted = (bool) $user?->trashed();
        $profilePhotoUrl = $identityUnreliable || $isDeleted ? null : $user?->photo_url;

        return [
            'id' => $checkIn->id,
            'date_key' => $checkedIn?->toDateString(),
            'day_label' => $checkedIn?->isoFormat('ddd DD MMM YYYY'),
            'time' => $checkedIn?->format('h:i A'),
            'checked_in_at' => $checkedIn?->toIso8601String(),
            'checked_out_at' => $checkedOut?->toIso8601String(),
            'checked_out_time' => $checkedOut?->format('h:i A'),
            'duration_label' => $durationLabel,
            'still_in_gym' => $checkIn->isSuccessful() && $checkedOut === null,
            'member' => [
                'id' => $user?->id,
                'name' => $name,
                'number' => $user?->member_number,
                'initials' => $this->initials($name, $user),
                'is_guest' => (bool) $checkIn->is_guest,
                'age' => $user?->date_of_birth?->age,
                'gender' => $user?->gender ? ucfirst((string) $user->gender) : null,
                'profile_url' => $user && !$isDeleted ? route('members.show', ['member' => $user->id], false) : null,
                'photo_url' => $profilePhotoUrl,
            ],
            'plan' => $plan ? [
                'name' => $plan->name,
                'cadence' => $this->planCadence($plan->billing_period, (int) $plan->billing_interval),
            ] : null,
            'membership_expires' => $activeMembership?->end_date
                ? Carbon::parse($activeMembership->end_date)->isoFormat('MMM D, YYYY')
                : null,
            'method' => [
                'key' => $this->methodKey($checkIn->check_in_method),
                'label' => $this->methodLabel($checkIn->check_in_method),
            ],
            'terminal' => [
                'name' => $this->terminalName($checkIn),
                'location' => trim((string) ($checkIn->location ?? '')) ?: null,
            ],
            'status' => $status,
            'photos' => [
                'signup' => $profilePhotoUrl,
                'capture' => $captureUrl,
            ],
            'details' => [
                'timeline' => $this->timeline($checkIn, $checkedIn, $checkedOut, $status),
                'terminal' => $terminal ? [
                    'name' => $terminal->name,
                    'location' => $terminal->location,
                    'device_id' => $terminal->uuid,
                    'ip_address' => $terminal->ip_address,
                    'firmware' => $terminal->firmware_version,
                    'status' => $terminal->status,
                ] : null,
                'note' => trim((string) ($checkIn->override_reason ?? '')) ?: (trim((string) ($checkIn->validation_message ?? '')) ?: null),
                'override_by' => $checkIn->overrideByUser?->full_name,
            ],
        ];
    }

    private function timeline(CheckIn $checkIn, ?Carbon $checkedIn, ?Carbon $checkedOut, array $status): array
    {
        $events = [];
        $time = $checkedIn?->format('h:i:s A');

        if ($checkIn->isFailed()) {
            $events[] = [
                'time' => $time,
                'title' => 'Access denied',
                'subtitle' => $status['reason'] ?? 'Check-in failed',
                'tone' => 'denied',
            ];
        } else {
            $events[] = [
                'time' => $time,
                'title' => 'Checked in',
                'subtitle' => $this->methodLabel($checkIn->check_in_method),
                'tone' => 'success',
            ];
        }

        if ($checkIn->is_manual_override) {
            $by = $checkIn->overrideByUser?->full_name;
            $events[] = [
                'time' => $time,
                'title' => 'Manual override',
                'subtitle' => $by ? "By {$by}" : null,
                'tone' => 'override',
            ];
        }

        if ($checkedOut) {
            $events[] = [
                'time' => $checkedOut->format('h:i:s A'),
                'title' => 'Checked out',
                'subtitle' => null,
                'tone' => 'neutral',
            ];
        }

        return $events;
    }

    private function filteredQuery(int $gymId, array $filters, string $timezone): Builder
    {
        $from = Carbon::parse($filters['from'], $timezone)->startOfDay();
        $to = Carbon::parse($filters['to'], $timezone)->endOfDay();

        $query = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereBetween('checked_in_at', [$from, $to]);

        if ($filters['member'] > 0) {
            $query->where('user_id', $filters['member']);
        }

        if ($filters['search'] !== '') {
            $like = '%' . $this->escapeLike($filters['search']) . '%';
            $query->where(function (Builder $q) use ($like) {
                $q->whereHas('user', function (Builder $userQuery) use ($like) {
                    $userQuery->withTrashed()->where(function (Builder $inner) use ($like) {
                        $inner->whereRaw("CONCAT_WS(' ', first_name, last_name) LIKE ?", [$like])
                            ->orWhere('email', 'like', $like)
                            ->orWhere('member_number', 'like', $like);
                    });
                })->orWhere('guest_name', 'like', $like);
            });
        }

        if ($filters['terminal'] !== '') {
            $terminal = $filters['terminal'];
            $query->where(function (Builder $q) use ($terminal) {
                $q->where('location', $terminal)->orWhere('terminal_id', $terminal);
            });
        }

        if ($filters['method'] !== '') {
            if ($filters['method'] === 'fingerprint') {
                $query->whereIn('check_in_method', ['fingerprint', 'biometric']);
            } else {
                $query->where('check_in_method', $filters['method']);
            }
        }

        if ($filters['status'] === 'success') {
            $query->successful()->where('is_manual_override', false);
        } elseif ($filters['status'] === 'denied') {
            $query->failed();
        } elseif ($filters['status'] === 'override') {
            $query->where('is_manual_override', true);
        }

        return $query;
    }

    private function filterOptions(int $gymId, array $filters): array
    {
        // Locations used in the last 90 days, asked as each location's latest
        // check-in. Grouped from the gym down, MySQL reads that off the end of
        // each location's run in the (gym_id, location, checked_in_at) index. A
        // plain 90-day DISTINCT read every check-in the gym has ever had.
        $terminalStrings = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->groupBy('gym_id', 'location')
            ->havingRaw('max(checked_in_at) >= ?', [Carbon::now()->subDays(90)])
            ->pluck('location');

        $terminalNames = $this->terminals($gymId)->pluck('name')->filter();

        $terminals = $terminalStrings->merge($terminalNames)
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->map(fn (string $value) => ['value' => $value, 'label' => $value])
            ->all();

        $memberRows = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereBetween('checked_in_at', [
                Carbon::parse($filters['from'])->startOfDay(),
                Carbon::parse($filters['to'])->endOfDay(),
            ])
            ->whereNotNull('user_id')
            ->distinct()
            ->pluck('user_id');

        $members = User::withTrashed()
            ->whereIn('id', $memberRows)
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->limit(self::MEMBER_OPTION_LIMIT)
            ->get(['id', 'first_name', 'last_name', 'name', 'member_number'])
            ->map(fn (User $user) => [
                'value' => $user->id,
                'label' => $user->full_name,
                'number' => $user->member_number,
            ])
            ->all();

        return [
            'methods' => [
                ['value' => 'pin', 'label' => 'PIN'],
                ['value' => 'fingerprint', 'label' => 'Fingerprint'],
                ['value' => 'qr_code', 'label' => 'QR Code'],
                ['value' => 'manual', 'label' => 'Manual Entry'],
                ['value' => 'card', 'label' => 'Access Card'],
                ['value' => 'guest', 'label' => 'Guest'],
            ],
            'statuses' => [
                ['value' => 'success', 'label' => 'Successful'],
                ['value' => 'denied', 'label' => 'Denied'],
                ['value' => 'override', 'label' => 'Manual Override'],
            ],
            'terminals' => $terminals,
            'members' => $members,
            'per_page' => self::PER_PAGE_OPTIONS,
        ];
    }

    private function busiestHours(int $gymId, Carbon $now): array
    {
        $start = $now->copy()->subDays(6)->startOfDay();
        $end = $now->copy()->endOfDay();

        $rows = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$start, $end])
            ->selectRaw('DATE(checked_in_at) as day, HOUR(checked_in_at) as hour, COUNT(*) as total')
            ->groupBy('day', 'hour')
            ->get();

        $byDay = [];
        foreach ($rows as $row) {
            $byDay[(string) $row->day][(int) $row->hour] = (int) $row->total;
        }

        $days = [];
        $max = 0;
        for ($i = 0; $i < 7; $i++) {
            $date = $start->copy()->addDays($i);
            $key = $date->toDateString();
            $hours = [];
            for ($hour = 0; $hour < 24; $hour++) {
                $count = $byDay[$key][$hour] ?? 0;
                $hours[] = $count;
                $max = max($max, $count);
            }
            $days[] = [
                'date' => $key,
                'label' => $date->isoFormat('ddd'),
                'hours' => $hours,
            ];
        }

        return ['days' => $days, 'max' => $max];
    }

    private function repeatVisitors(int $gymId, Carbon $now): array
    {
        $start = $now->copy()->subDays(6)->startOfDay();

        $rows = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereNotNull('user_id')
            ->where('checked_in_at', '>=', $start)
            ->selectRaw('user_id, COUNT(*) as visits')
            ->groupBy('user_id')
            ->orderByDesc('visits')
            ->limit(5)
            ->get();

        $users = User::withTrashed()
            ->whereIn('id', $rows->pluck('user_id'))
            ->get(['id', 'first_name', 'last_name', 'name', 'gym_id', 'photo_path', 'deleted_at'])
            ->keyBy('id');

        return $rows->map(function ($row) use ($users) {
            $user = $users->get($row->user_id);
            $name = $user?->full_name ?? 'Unknown member';
            $isDeleted = (bool) $user?->trashed();

            return [
                'id' => (int) $row->user_id,
                'name' => $name,
                'initials' => $this->initials($name, $user),
                'photo_url' => $isDeleted ? null : $user?->photo_url,
                'profile_url' => $user && !$isDeleted ? route('members.show', ['member' => $user->id], false) : null,
                'visits' => (int) $row->visits,
            ];
        })->values()->all();
    }

    private function accessExceptions(int $gymId, Carbon $now): array
    {
        $start = $now->copy()->subDays(6)->startOfDay();

        $base = CheckIn::query()
            ->where('gym_id', $gymId)
            ->where('checked_in_at', '>=', $start);

        return [
            'denied' => (clone $base)->failed()->count(),
            'overrides' => (clone $base)->where('is_manual_override', true)->count(),
            'policy' => (clone $base)->failed()->whereIn('failure_reason', self::POLICY_REASONS)->count(),
        ];
    }

    private function statusFor(CheckIn $checkIn): array
    {
        if ($checkIn->isHeldAtDeskAttempt()) {
            return [
                'key' => 'denied',
                'label' => 'Held at desk',
                'reason' => 'The front desk stopped this sign-in.',
            ];
        }

        if ($checkIn->isFailed()) {
            return [
                'key' => 'denied',
                'label' => 'Denied',
                'reason' => $checkIn->failure_reason_display,
            ];
        }

        if ($checkIn->is_manual_override) {
            return [
                'key' => 'override',
                'label' => 'Manual Override',
                'reason' => trim((string) ($checkIn->override_reason ?? '')) ?: null,
            ];
        }

        return ['key' => 'success', 'label' => 'Successful', 'reason' => null];
    }

    private function resolveCheckOut(CheckIn $checkIn): ?Carbon
    {
        $checkedOut = $checkIn->checked_out_at;
        if (!$checkedOut || $checkedOut->isFuture()) {
            // Some seed datasets pre-populate a future expected departure; treat as still inside.
            return null;
        }

        return $checkedOut;
    }

    private function durationLabel(CheckIn $checkIn, ?Carbon $checkedOut): ?string
    {
        $checkedIn = $checkIn->checked_in_at;
        if (!$checkedIn || !$checkedOut || $checkedOut->lte($checkedIn)) {
            return null;
        }

        $seconds = (int) $checkedIn->diffInSeconds($checkedOut);

        return sprintf('%02d:%02d:%02d', intdiv($seconds, 3600), intdiv($seconds % 3600, 60), $seconds % 60);
    }

    private function matchTerminal(CheckIn $checkIn, int $gymId): ?Terminal
    {
        $capture = $checkIn->webcamCapture;
        if ($capture && $capture->terminal) {
            return $capture->terminal;
        }

        $directory = $this->terminals($gymId);
        $location = mb_strtolower(trim((string) ($checkIn->location ?? '')));
        $terminalId = trim((string) ($checkIn->terminal_id ?? ''));

        return $directory->first(function (Terminal $terminal) use ($location, $terminalId) {
            if ($terminalId !== '' && ($terminal->uuid === $terminalId || (string) $terminal->id === $terminalId)) {
                return true;
            }

            return $location !== '' && mb_strtolower(trim((string) $terminal->name)) === $location;
        });
    }

    /** @return Collection<int, Terminal> */
    private function terminals(int $gymId): Collection
    {
        if ($this->terminalDirectory === null) {
            $this->terminalDirectory = Terminal::query()
                ->where('gym_id', $gymId)
                ->get(['id', 'gym_id', 'uuid', 'name', 'location', 'status', 'ip_address', 'firmware_version']);
        }

        return $this->terminalDirectory;
    }

    private function terminalName(CheckIn $checkIn): string
    {
        $location = trim((string) ($checkIn->location ?? ''));
        if ($location !== '') {
            return $location;
        }

        $terminal = trim((string) ($checkIn->terminal_id ?? ''));
        if ($terminal !== '') {
            return $terminal;
        }

        return $this->methodLabel($checkIn->check_in_method);
    }

    /**
     * Eager load for a check-in's member that still finds a deleted one.
     * Their check-ins stay until the account is purged, and the history has
     * to keep saying who was in the building. Only the history reads it this
     * way: CheckIn::user() itself must go on hiding deleted members.
     */
    private function memberIncludingDeleted(string $columns): \Closure
    {
        return fn ($query) => $query->withTrashed()->select(explode(',', $columns));
    }

    private function memberName(CheckIn $checkIn): string
    {
        if ($checkIn->user) {
            return $checkIn->user->full_name;
        }

        if ($checkIn->is_guest) {
            return trim((string) ($checkIn->guest_name ?? '')) ?: 'Guest';
        }

        if ($checkIn->isFailed()) {
            return match ($checkIn->failure_reason) {
                'invalid_pin', 'rate_limited' => 'Incorrect PIN Entry',
                'fingerprint_not_recognized' => 'Invalid Fingerprint',
                'fingerprint_ambiguous' => 'Fingerprint Mismatch',
                'fingerprint_service_offline' => 'Fingerprint Unavailable',
                'invalid_qr_code' => 'Invalid QR Entry',
                default => 'Failed Attempt',
            };
        }

        return 'Unknown';
    }

    private function methodKey(?string $method): string
    {
        return match ($method) {
            'biometric', 'fingerprint' => 'fingerprint',
            'pin', 'qr_code', 'manual', 'card', 'guest' => $method,
            default => 'other',
        };
    }

    private function methodLabel(?string $method): string
    {
        return match ($method) {
            'pin' => 'PIN',
            'biometric', 'fingerprint' => 'Fingerprint',
            'qr_code' => 'QR Code',
            'manual' => 'Manual Entry',
            'card' => 'Access Card',
            'guest' => 'Guest',
            default => ucfirst(str_replace('_', ' ', (string) $method)) ?: 'Unknown',
        };
    }

    private function planCadence(?string $billingPeriod, int $interval): ?string
    {
        $period = trim((string) $billingPeriod);
        if ($period === '') {
            return null;
        }

        $label = match ($period) {
            'monthly' => 'Monthly',
            'quarterly' => 'Quarterly',
            'yearly', 'annual', 'annually' => 'Annual',
            'weekly' => 'Weekly',
            'daily' => 'Daily',
            'per_session' => 'Day Pass',
            default => ucfirst(str_replace('_', ' ', $period)),
        };

        return $interval > 1 ? "Every {$interval} " . mb_strtolower($label) : $label;
    }

    private function initials(string $name, ?User $user = null): string
    {
        if ($user?->first_name || $user?->last_name) {
            $first = $user->first_name ? mb_substr($user->first_name, 0, 1) : '';
            $last = $user->last_name ? mb_substr($user->last_name, 0, 1) : '';
            $initials = trim($first . $last);
            if ($initials !== '') {
                return mb_strtoupper($initials);
            }
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : '';
        $last = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';
        $initials = trim($first . $last);

        return $initials !== '' ? mb_strtoupper($initials) : '?';
    }

    private function parseDate(mixed $value, string $timezone): ?Carbon
    {
        if (!is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse(trim($value), $timezone)->startOfDay();
        } catch (\Throwable) {
            return null;
        }
    }

    private function escapeLike(string $value): string
    {
        return addcslashes($value, '\\%_');
    }
}
