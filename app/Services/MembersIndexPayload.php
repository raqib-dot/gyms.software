<?php

namespace App\Services;

use App\Models\CheckIn;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Builds the payload for the React members index (/gym/members).
 *
 * Everything here is scoped to one gym and assumes the gym timezone has already
 * been applied by the controller, so "Today, 7:45 AM" matches the wall clock the
 * front desk is looking at.
 */
class MembersIndexPayload
{
    public const PER_PAGE_OPTIONS = [20, 50, 100];

    /** Rolling window the ATTENDANCE column counts visits over. */
    private const ATTENDANCE_WINDOW_DAYS = 30;

    /** Bar denominator when the member's plan has no visit cap of its own. */
    private const ATTENDANCE_FALLBACK_TARGET = 20;

    /** A member this quiet counts towards "At risk". */
    private const QUIET_DAYS = 30;

    /** Renewal window that puts the amber chip on the membership cell. */
    private const RENEWAL_CHIP_DAYS = 30;

    /** Renewal window that escalates the status pill to "Expiring soon". */
    private const RENEWAL_STATUS_DAYS = 7;

    /** Points on each metric sparkline, one per week. */
    private const SPARKLINE_WEEKS = 12;

    /** How long the gym-wide metric block is reused for. */
    private const METRICS_TTL = 300;

    /** Stand-in for "no check-in" inside GREATEST, which is NULL-poisoned. */
    private const NEVER = '1000-01-01 00:00:00';

    /**
     * Membership statuses a row can land on, in the order the filter lists them.
     *
     * @var array<string, string>
     */
    private const STATUSES = [
        'active' => 'Active',
        'expiring' => 'Expiring soon',
        'overdue' => 'Overdue',
        'frozen' => 'Frozen',
        'pending' => 'Pending',
        'awaiting_payment' => 'Awaiting payment',
        'cancelled' => 'Cancelled',
        'expired' => 'Expired',
        'no_membership' => 'No membership',
    ];

    /**
     * Raw membership statuses that map onto a single filter key.
     *
     * @var array<string, string>
     */
    private const RAW_STATUS_MAP = [
        'paused' => 'frozen',
        'pending' => 'pending',
        'awaiting_reception_payment' => 'awaiting_payment',
        'cancelled' => 'cancelled',
        'expired' => 'expired',
    ];

    /**
     * The full first-paint payload.
     */
    public function build(User $viewer, array $input): array
    {
        $gymId = (int) $viewer->gym_id;
        $filters = $this->normalizeFilters($input);
        $page = $this->paginate($gymId, $filters);
        // The page actually served, so the pager and the URL agree with the rows.
        $filters['page'] = $page->currentPage();
        $importExport = $this->importExportEnabled($viewer);
        // The same gates as the routes: importing is member work, the export
        // is every member's details and stays with owners and managers.
        $canImport = $importExport && $viewer->can('manage-members');
        $canExport = $importExport && $viewer->can('manage-settings');

        return [
            'meta' => [
                'title' => 'All members',
                'subtitle' => 'Manage profiles, memberships and access',
                'attendanceWindowDays' => self::ATTENDANCE_WINDOW_DAYS,
            ],
            // Import/export sit behind a gym setting, so the URLs are withheld
            // rather than merely hidden when the feature is switched off.
            'routes' => array_filter([
                'index' => route('members.index'),
                'create' => route('members.create'),
                'import' => $canImport ? route('members.import.form') : null,
                'export' => $canExport ? route('members.export') : null,
            ]),
            'api' => [
                'data' => route('members.data'),
                'bulk' => route('members.bulk'),
            ],
            'permissions' => [
                'create' => $viewer->can('create', User::class),
                'import_export' => $importExport,
                'import' => $canImport,
                'export' => $canExport,
                // members/bulk needs manage-members; a coach would get a 403.
                'bulk_email' => $viewer->can('manage-members'),
                'bulk_sms' => $viewer->can('manage-members') && $viewer->gym?->smsAddon !== null,
                'bulk_change_plan' => $viewer->isGymOwner() || $viewer->isGymAdmin() || $viewer->isFrontDesk(),
                'bulk_delete' => $viewer->isGymOwner() || $viewer->isGymAdmin(),
            ],
            'filters' => $filters,
            'filterOptions' => $this->filterOptions($gymId),
            'metrics' => $this->metrics($gymId),
            'members' => $this->rows($page, $viewer),
            'pagination' => $this->pagination($page),
        ];
    }

    /**
     * The slice a filter/sort/page change needs. Metrics are gym-wide and do not
     * move with the filters, so they are only sent when the page asks for them
     * with `with_metrics`: after a bulk action or a check-in, which do move them.
     */
    public function table(User $viewer, array $input): array
    {
        $filters = $this->normalizeFilters($input);
        $page = $this->paginate((int) $viewer->gym_id, $filters);
        $filters['page'] = $page->currentPage();

        $table = [
            'filters' => $filters,
            'members' => $this->rows($page, $viewer),
            'pagination' => $this->pagination($page),
        ];

        if (filter_var($input['with_metrics'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            $table['metrics'] = $this->metrics((int) $viewer->gym_id);
        }

        return $table;
    }

    // ── Filters ─────────────────────────────────────────────────────────────

    /**
     * @return array<string, mixed>
     */
    public function normalizeFilters(array $input): array
    {
        $perPage = (int) ($input['per_page'] ?? self::PER_PAGE_OPTIONS[0]);

        return [
            'search' => trim((string) ($input['search'] ?? '')),
            'status' => $this->pick($input['status'] ?? '', array_keys(self::STATUSES)),
            'plan' => ($planId = (int) ($input['plan'] ?? 0)) > 0 ? $planId : '',
            'access' => $this->pick($input['access'] ?? '', ['fingerprint_pin', 'fingerprint_only', 'pin_only', 'none']),
            'attendance' => $this->pick($input['attendance'] ?? '', ['none', 'low', 'regular', 'frequent']),
            'renewal' => $this->pick($input['renewal'] ?? '', ['overdue', 'next_7', 'soon', 'no_renewal']),
            'joined' => $this->pick($input['joined'] ?? '', ['last_7', 'last_30', 'last_90', 'this_year']),
            'sort' => $this->pick(
                $input['sort'] ?? '',
                ['recently_active', 'name_asc', 'name_desc', 'joined_desc', 'joined_asc', 'renewal_asc', 'visits_desc'],
                'recently_active'
            ),
            'page' => max(1, (int) ($input['page'] ?? 1)),
            'per_page' => in_array($perPage, self::PER_PAGE_OPTIONS, true) ? $perPage : self::PER_PAGE_OPTIONS[0],
        ];
    }

    private function pick(mixed $value, array $allowed, string $fallback = ''): string
    {
        $value = is_string($value) ? trim($value) : '';

        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    /**
     * Everything the dropdowns need. Only plans come from the database; the rest
     * are fixed vocabularies that the query builder below understands.
     */
    private function filterOptions(int $gymId): array
    {
        $statuses = [];
        foreach (self::STATUSES as $key => $label) {
            $statuses[] = ['value' => $key, 'label' => $label];
        }

        $plans = MembershipPlan::query()
            ->where('gym_id', $gymId)
            ->where('is_active', true)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get(['id', 'name'])
            ->map(fn (MembershipPlan $plan) => ['value' => (string) $plan->id, 'label' => $plan->name])
            ->all();

        return [
            'statuses' => $statuses,
            'plans' => $plans,
            'access' => [
                ['value' => 'fingerprint_pin', 'label' => 'Fingerprint + PIN'],
                ['value' => 'fingerprint_only', 'label' => 'Fingerprint only'],
                ['value' => 'pin_only', 'label' => 'PIN only'],
                ['value' => 'none', 'label' => 'No credentials'],
            ],
            'attendance' => [
                ['value' => 'none', 'label' => 'No visits'],
                ['value' => 'low', 'label' => '1–4 visits'],
                ['value' => 'regular', 'label' => '5–11 visits'],
                ['value' => 'frequent', 'label' => '12+ visits'],
            ],
            'renewal' => [
                ['value' => 'overdue', 'label' => 'Overdue'],
                ['value' => 'next_7', 'label' => 'Next 7 days'],
                ['value' => 'soon', 'label' => 'Renewing soon'],
                ['value' => 'no_renewal', 'label' => 'No renewal date'],
            ],
            'joined' => [
                ['value' => 'last_7', 'label' => 'Last 7 days'],
                ['value' => 'last_30', 'label' => 'Last 30 days'],
                ['value' => 'last_90', 'label' => 'Last 90 days'],
                ['value' => 'this_year', 'label' => 'This year'],
            ],
            'sorts' => [
                ['value' => 'recently_active', 'label' => 'Recently active'],
                ['value' => 'name_asc', 'label' => 'Name A–Z'],
                ['value' => 'name_desc', 'label' => 'Name Z–A'],
                ['value' => 'joined_desc', 'label' => 'Newest first'],
                ['value' => 'joined_asc', 'label' => 'Oldest first'],
                ['value' => 'renewal_asc', 'label' => 'Renewal date'],
                ['value' => 'visits_desc', 'label' => 'Most visits'],
            ],
            'rowsPerPage' => self::PER_PAGE_OPTIONS,
        ];
    }

    // ── Query ───────────────────────────────────────────────────────────────

    private function paginate(int $gymId, array $filters): LengthAwarePaginator
    {
        $since = now()->subDays(self::ATTENDANCE_WINDOW_DAYS);

        $query = User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            // `role` and `deleted_at` are not shown anywhere, but the policies
            // read them — leaving them out silently denies every row action.
            ->select([
                'id', 'uuid', 'gym_id', 'role', 'first_name', 'last_name', 'name', 'email', 'phone',
                'member_number', 'photo_path', 'pin_code', 'has_biometric_enrolled',
                'fingerprint_enrolled_at', 'last_check_in_at', 'created_at', 'deleted_at',
            ])
            ->addSelect(['visits_30d' => $this->visitCountSubquery($gymId, $since)])
            ->addSelect(['renewal_sort' => $this->renewalDateSubquery($gymId)])
            // Either source can be ahead: users.last_check_in_at is a
            // convenience column that imported and seeded datasets leave empty,
            // while a manual check-in updates the column first. Take the later
            // of the two, with a sentinel standing in for NULL so GREATEST does
            // not swallow the row when only one side has a value.
            ->selectRaw(
                "nullif(greatest("
                . " coalesce((select max(ci.checked_in_at) from check_ins ci"
                . " where ci.user_id = users.id and ci.gym_id = ? and ci.is_valid = 1), ?),"
                . " coalesce(users.last_check_in_at, ?)"
                . "), ?) as last_visit_at",
                [$gymId, self::NEVER, self::NEVER, self::NEVER]
            )
            ->with([
                'activeMembership.membershipPlan:id,name,visit_limit_per_period',
                'latestMembership.membershipPlan:id,name,visit_limit_per_period',
            ]);

        $this->applySearch($query, $filters['search']);
        $this->applyStatus($query, $filters['status']);
        $this->applyPlan($query, $filters['plan']);
        $this->applyAccess($query, $filters['access']);
        $this->applyAttendance($query, $gymId, $since, $filters['attendance']);
        $this->applyRenewal($query, $gymId, $filters['renewal']);
        $this->applyJoined($query, $filters['joined']);
        $this->applySort($query, $filters['sort']);

        $page = $query->paginate($filters['per_page'], ['*'], 'page', $filters['page']);

        // Deleting the last rows of the last page, or an old link, asks for a
        // page past the end. That came back empty and the list read "No members
        // yet" with members still in the gym, so the last real page is served.
        if ($page->currentPage() > $page->lastPage()) {
            $page = $query->paginate($filters['per_page'], ['*'], 'page', $page->lastPage());
        }

        return $page;
    }

    private function visitCountSubquery(int $gymId, Carbon $since): \Illuminate\Database\Query\Builder
    {
        return DB::table('check_ins')
            ->selectRaw('count(*)')
            ->whereColumn('check_ins.user_id', 'users.id')
            ->where('check_ins.gym_id', $gymId)
            ->where('check_ins.is_valid', true)
            ->where('check_ins.checked_in_at', '>=', $since);
    }

    /**
     * The date the member's current membership next bills (or ends), matching
     * Membership::getRenewalDateAttribute() so the column and the sort agree.
     */
    private function renewalDateSubquery(int $gymId): \Illuminate\Database\Query\Builder
    {
        return DB::table('memberships')
            ->selectRaw('coalesce(case when memberships.auto_renew = 1 then memberships.next_billing_date end, memberships.end_date)')
            ->whereColumn('memberships.user_id', 'users.id')
            ->where('memberships.gym_id', $gymId)
            ->whereNull('memberships.deleted_at')
            ->orderByRaw("case when memberships.status = 'active' then 0 else 1 end")
            ->orderByDesc('memberships.start_date')
            ->orderByDesc('memberships.id')
            ->limit(1);
    }

    private function applySearch(Builder $query, string $search): void
    {
        if ($search === '') {
            return;
        }

        $like = '%' . str_replace(['%', '_'], ['\%', '\_'], $search) . '%';

        $query->where(function (Builder $q) use ($like) {
            $q->where('first_name', 'like', $like)
                ->orWhere('last_name', 'like', $like)
                ->orWhere('name', 'like', $like)
                ->orWhere('email', 'like', $like)
                ->orWhere('phone', 'like', $like)
                ->orWhere('member_number', 'like', $like)
                ->orWhereRaw("concat(coalesce(first_name, ''), ' ', coalesce(last_name, '')) like ?", [$like]);
        });
    }

    private function applyStatus(Builder $query, string $status): void
    {
        if ($status === '') {
            return;
        }

        if ($status === 'no_membership') {
            // A pass that ran out without renewing is shown as no membership,
            // even though nothing has moved it off `active` yet.
            $query->where(function (Builder $q) {
                $q->whereDoesntHave('latestMembership')
                    ->orWhere(function (Builder $lapsed) {
                        $lapsed->whereHas('activeMembership', fn (Builder $a) => $this->whereLapsed($a))
                            ->whereDoesntHave('activeMembership', fn (Builder $a) => $this->whereNotLapsed($a));
                    });
            });

            return;
        }

        $rawStatus = array_search($status, self::RAW_STATUS_MAP, true);
        if (is_string($rawStatus)) {
            // Non-active states only count when there is no active membership
            // shadowing them, which is how the table picks the row to display.
            $query->whereDoesntHave('activeMembership')
                ->whereHas('latestMembership', fn (Builder $q) => $q->where('status', $rawStatus));

            return;
        }

        // active / expiring / overdue all need an active membership, split by
        // where its renewal date falls.
        $query->whereHas('activeMembership', function (Builder $q) use ($status) {
            $renewal = "coalesce(case when memberships.auto_renew = 1 then memberships.next_billing_date end, memberships.end_date)";

            $today = now()->startOfDay();
            $soon = $today->copy()->addDays(self::RENEWAL_STATUS_DAYS);

            match ($status) {
                // Only a rebilling membership can be overdue; one that simply
                // ran out is shown as no membership.
                'overdue' => $q->where('auto_renew', true)->whereRaw("{$renewal} < ?", [$today]),
                // Mirrors statusFor(): only a membership that is not set to
                // rebill can be counted as running out.
                'expiring' => $q->where('auto_renew', false)
                    ->whereRaw("{$renewal} between ? and ?", [$today, $soon]),
                default => $q->where(function ($active) use ($renewal, $today, $soon) {
                    $active->whereRaw("{$renewal} is null")
                        ->orWhereRaw("{$renewal} > ?", [$soon])
                        ->orWhere(function ($rebilling) use ($renewal, $today) {
                            $rebilling->where('auto_renew', true)
                                ->whereRaw("{$renewal} >= ?", [$today]);
                        });
                }),
            };
        });
    }

    /**
     * An active membership that does not rebill and whose end date has passed.
     * Mirrors isLapsed().
     */
    private function whereLapsed(Builder $query): Builder
    {
        return $query->where('auto_renew', false)
            ->whereNotNull('end_date')
            ->where('end_date', '<', now()->startOfDay());
    }

    private function whereNotLapsed(Builder $query): Builder
    {
        return $query->where(fn (Builder $q) => $q->where('auto_renew', true)
            ->orWhereNull('end_date')
            ->orWhere('end_date', '>=', now()->startOfDay()));
    }

    private function isLapsed(Membership $membership): bool
    {
        $daysLeft = $membership->renewal_days_left;

        return $membership->status === Membership::STATUS_ACTIVE
            && !$membership->auto_renew
            && is_int($daysLeft)
            && $daysLeft < 0;
    }

    private function applyPlan(Builder $query, int|string $planId): void
    {
        if ($planId === '') {
            return;
        }

        $query->where(function (Builder $q) use ($planId) {
            $q->whereHas('activeMembership', fn (Builder $a) => $a->where('membership_plan_id', $planId))
                ->orWhere(function (Builder $fallback) use ($planId) {
                    $fallback->whereDoesntHave('activeMembership')
                        ->whereHas('latestMembership', fn (Builder $l) => $l->where('membership_plan_id', $planId));
                });
        });
    }

    private function applyAccess(Builder $query, string $access): void
    {
        if ($access === '') {
            return;
        }

        $wantsFingerprint = in_array($access, ['fingerprint_pin', 'fingerprint_only'], true);
        $wantsPin = in_array($access, ['fingerprint_pin', 'pin_only'], true);

        if ($wantsFingerprint) {
            $query->where(function (Builder $q) {
                $q->where('has_biometric_enrolled', true)->orWhereNotNull('fingerprint_enrolled_at');
            });
        } else {
            $query->where(function (Builder $q) {
                $q->where('has_biometric_enrolled', false)->orWhereNull('has_biometric_enrolled');
            })->whereNull('fingerprint_enrolled_at');
        }

        if ($wantsPin) {
            $query->whereNotNull('pin_code')->where('pin_code', '!=', '');
        } else {
            $query->where(function (Builder $q) {
                $q->whereNull('pin_code')->orWhere('pin_code', '');
            });
        }
    }

    private function applyAttendance(Builder $query, int $gymId, Carbon $since, string $bucket): void
    {
        if ($bucket === '') {
            return;
        }

        $sql = '(select count(*) from `check_ins` where `check_ins`.`user_id` = `users`.`id`'
            . ' and `check_ins`.`gym_id` = ? and `check_ins`.`is_valid` = 1 and `check_ins`.`checked_in_at` >= ?)';

        match ($bucket) {
            'none' => $query->whereRaw("{$sql} = 0", [$gymId, $since]),
            'low' => $query->whereRaw("{$sql} between 1 and 4", [$gymId, $since]),
            'regular' => $query->whereRaw("{$sql} between 5 and 11", [$gymId, $since]),
            default => $query->whereRaw("{$sql} >= 12", [$gymId, $since]),
        };
    }

    private function applyRenewal(Builder $query, int $gymId, string $window): void
    {
        if ($window === '') {
            return;
        }

        $renewal = "coalesce(case when memberships.auto_renew = 1 then memberships.next_billing_date end, memberships.end_date)";
        $today = now()->startOfDay();

        if ($window === 'no_renewal') {
            $query->where(function (Builder $q) use ($renewal) {
                $q->whereDoesntHave('activeMembership')
                    ->orWhereHas('activeMembership', fn (Builder $a) => $a->whereRaw("{$renewal} is null"));
            });

            return;
        }

        $query->whereHas('activeMembership', function (Builder $q) use ($window, $renewal, $today) {
            match ($window) {
                'overdue' => $q->where('auto_renew', true)->whereRaw("{$renewal} < ?", [$today]),
                'next_7' => $q->whereRaw("{$renewal} between ? and ?", [$today, $today->copy()->addDays(7)]),
                default => $q->whereRaw("{$renewal} between ? and ?", [$today, $today->copy()->addDays(self::RENEWAL_CHIP_DAYS)]),
            };
        });
    }

    private function applyJoined(Builder $query, string $window): void
    {
        if ($window === '') {
            return;
        }

        $query->where('created_at', '>=', match ($window) {
            'last_7' => now()->subDays(7),
            'last_30' => now()->subDays(30),
            'last_90' => now()->subDays(90),
            default => now()->startOfYear(),
        });
    }

    private function applySort(Builder $query, string $sort): void
    {
        match ($sort) {
            'name_asc' => $query->orderBy('first_name')->orderBy('last_name')->orderBy('id'),
            'name_desc' => $query->orderByDesc('first_name')->orderByDesc('last_name')->orderByDesc('id'),
            'joined_asc' => $query->orderBy('created_at')->orderBy('id'),
            'joined_desc' => $query->orderByDesc('created_at')->orderByDesc('id'),
            // Members with nothing to renew sort last rather than leading with NULLs.
            'renewal_asc' => $query->orderByRaw('renewal_sort is null, renewal_sort asc')->orderBy('id'),
            'visits_desc' => $query->orderByDesc('visits_30d')->orderBy('first_name')->orderBy('id'),
            default => $query->orderByRaw('last_visit_at is null, last_visit_at desc')->orderByDesc('id'),
        };
    }

    // ── Rows ────────────────────────────────────────────────────────────────

    private function rows(LengthAwarePaginator $page, User $viewer): array
    {
        return collect($page->items())
            ->map(fn (User $member) => $this->row($member, $viewer))
            ->all();
    }

    private function row(User $member, User $viewer): array
    {
        $membership = $member->activeMembership ?? $member->latestMembership;
        $status = $this->statusFor($membership);
        $visits = (int) ($member->visits_30d ?? 0);
        $target = $this->attendanceTarget($membership);
        $lastVisit = $member->last_visit_at !== null ? Carbon::parse($member->last_visit_at) : null;

        return [
            'id' => $member->id,
            'name' => $member->full_name,
            'initials' => $this->initials($member),
            'email' => $member->email,
            'photo_url' => $member->photo_url,
            'member_number' => $member->member_number ?: (string) $member->id,
            'membership' => $this->membershipCell($membership, $status),
            'access' => $this->accessCell($member),
            'last_check_in' => [
                'iso' => $lastVisit?->toIso8601String(),
                'label' => $this->momentLabel($lastVisit),
            ],
            'attendance' => [
                'visits' => $visits,
                'target' => $target,
                'percent' => $target > 0 ? min(100, (int) round(($visits / $target) * 100)) : 0,
                'window_days' => self::ATTENDANCE_WINDOW_DAYS,
            ],
            'joined' => [
                'iso' => $member->created_at?->toIso8601String(),
                'label' => $member->created_at?->format('M j, Y') ?? '—',
            ],
            'status' => $status,
            'can' => [
                'edit' => $viewer->can('update', $member),
                'delete' => $viewer->can('delete', $member),
                // MemberController::checkIn asks for 'update' (a manual check-in
                // lets an unpaid or held member in), which a coach does not
                // have. Offered on 'checkIn' alone, coaches got the button and
                // then a 403.
                'check_in' => $viewer->can('update', $member)
                    && $viewer->can('checkIn', $member)
                    && $this->checkInAllowed($member),
            ],
            'urls' => [
                'show' => route('members.show', $member),
                'edit' => route('members.edit', $member),
                'check_in' => route('members.check-in', $member),
                'membership' => $membership ? route('memberships.show', $membership) : null,
            ],
        ];
    }

    /**
     * @return array{key: string, label: string}
     */
    private function statusFor(?Membership $membership): array
    {
        if (!$membership instanceof Membership) {
            return ['key' => 'no_membership', 'label' => self::STATUSES['no_membership']];
        }

        if ($membership->status !== Membership::STATUS_ACTIVE) {
            $key = self::RAW_STATUS_MAP[$membership->status] ?? 'expired';

            return ['key' => $key, 'label' => self::STATUSES[$key]];
        }

        if ($this->isLapsed($membership)) {
            return ['key' => 'no_membership', 'label' => self::STATUSES['no_membership']];
        }

        $daysLeft = $membership->renewal_days_left;

        // A membership set to auto-renew rebills rather than expiring, so only
        // the ones with renewal switched off are counted as running out.
        $key = match (true) {
            is_int($daysLeft) && $daysLeft < 0 => 'overdue',
            !$membership->auto_renew && is_int($daysLeft) && $daysLeft <= self::RENEWAL_STATUS_DAYS => 'expiring',
            default => 'active',
        };

        return ['key' => $key, 'label' => self::STATUSES[$key]];
    }

    private function membershipCell(?Membership $membership, array $status): array
    {
        if (!$membership instanceof Membership) {
            return ['plan' => null, 'renewal_label' => null, 'chip' => null];
        }

        $renewalDate = $membership->renewal_date;
        $daysLeft = $membership->renewal_days_left;

        // The amber chip flags a membership that is about to run out. It stays
        // off auto-renewing plans, which rebill instead, and off rows whose
        // STATUS already says the important thing (overdue, frozen, cancelled).
        $chip = $renewalDate
            && !$membership->auto_renew
            && is_int($daysLeft)
            && $daysLeft >= 0
            && $daysLeft <= self::RENEWAL_CHIP_DAYS
            && in_array($status['key'], ['active', 'expiring'], true)
                ? 'Expiring soon'
                : null;

        $plan = $membership->membershipPlan?->name ?? 'Unknown plan';

        if ($this->isLapsed($membership)) {
            return [
                'plan' => $plan . ' - Expired',
                'renewal_label' => 'Ended ' . $renewalDate->format('M j, Y'),
                'chip' => null,
            ];
        }

        return [
            'plan' => $plan,
            'renewal_label' => $renewalDate
                ? ($membership->auto_renew ? 'Renews ' : 'Ends ') . $renewalDate->format('M j, Y')
                : null,
            'chip' => $chip,
        ];
    }

    private function accessCell(User $member): array
    {
        $fingerprint = (bool) $member->has_biometric_enrolled || $member->fingerprint_enrolled_at !== null;
        $pin = is_string($member->pin_code) && $member->pin_code !== '';

        return match (true) {
            $fingerprint && $pin => ['key' => 'fingerprint_pin', 'label' => 'Fingerprint + PIN'],
            $fingerprint => ['key' => 'fingerprint_only', 'label' => 'Fingerprint only'],
            $pin => ['key' => 'pin_only', 'label' => 'PIN only'],
            default => ['key' => 'none', 'label' => 'No credentials'],
        };
    }

    /**
     * The member's plan sets the bar's full mark where it caps visits; otherwise
     * we scale against a steady four-visits-a-week habit.
     */
    private function attendanceTarget(?Membership $membership): int
    {
        $limit = (int) ($membership?->membershipPlan?->visit_limit_per_period ?? 0);

        return $limit > 0 ? $limit : self::ATTENDANCE_FALLBACK_TARGET;
    }

    private function checkInAllowed(User $member): bool
    {
        $active = $member->activeMembership;
        if (!$active instanceof Membership) {
            return false;
        }

        $daysLeft = $active->renewal_days_left;

        return !(is_int($daysLeft) && $daysLeft < 0);
    }

    private function initials(User $member): string
    {
        $first = mb_substr(trim((string) $member->first_name), 0, 1);
        $last = mb_substr(trim((string) $member->last_name), 0, 1);
        $initials = mb_strtoupper($first . $last);

        return $initials !== '' ? $initials : mb_strtoupper(mb_substr($member->full_name, 0, 1));
    }

    private function momentLabel(?Carbon $moment): string
    {
        if (!$moment instanceof Carbon) {
            return 'Never';
        }

        return match (true) {
            $moment->isToday() => 'Today, ' . $moment->format('g:i A'),
            $moment->isYesterday() => 'Yesterday, ' . $moment->format('g:i A'),
            $moment->isCurrentYear() => $moment->format('M j, g:i A'),
            default => $moment->format('M j, Y'),
        };
    }

    private function pagination(LengthAwarePaginator $page): array
    {
        return [
            'current_page' => $page->currentPage(),
            'last_page' => $page->lastPage(),
            'per_page' => $page->perPage(),
            'total' => $page->total(),
            'from' => $page->firstItem() ?? 0,
            'to' => $page->lastItem() ?? 0,
        ];
    }

    private function importExportEnabled(User $viewer): bool
    {
        return (bool) data_get($viewer->gym?->settings, 'features.member_import_enabled', false);
    }

    // ── Metrics ─────────────────────────────────────────────────────────────

    /**
     * The five gym-wide tiles. Each carries a 12-week weekly series so the
     * sparkline and the "vs last month" delta come from the same numbers.
     */
    public function metrics(int $gymId): array
    {
        // Only the sparklines and their deltas are cached: they rebuild twelve
        // weeks of history. The headline numbers are cheap live counts, worked
        // out every time, so members staff have just deleted or moved leave
        // the tiles at once instead of up to five minutes later.
        $tiles = Cache::remember(
            "members:metrics:{$gymId}:" . now()->format('Y-m-d-H'),
            self::METRICS_TTL,
            fn () => $this->buildMetrics($gymId)
        );

        $live = [
            'total' => $this->liveTotalMembers($gymId),
            'active' => $this->liveActiveQuery($gymId)->count(),
            'expiring' => $this->applyExpiringWindow($this->liveActiveQuery($gymId), now())->count(),
            'at_risk' => $this->applyAtRiskWindow($this->liveActiveQuery($gymId), $gymId, now())->count(),
            'no_membership' => $this->liveWithoutMembership($gymId),
        ];

        $joinedThisMonth = User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            ->where('created_at', '>=', now()->startOfMonth())
            ->count();

        foreach ($tiles as $index => $tile) {
            $id = (string) ($tile['id'] ?? '');

            if (array_key_exists($id, $live)) {
                $tiles[$index]['value'] = $live[$id];
            }

            if ($id === 'total') {
                $tiles[$index]['delta'] = [
                    'direction' => $joinedThisMonth > 0 ? 'up' : 'flat',
                    'label' => number_format($joinedThisMonth) . ' this month',
                ];
            }
        }

        return $tiles;
    }

    /**
     * The headline number is a live count so it agrees with the table (filled
     * in by metrics()), while the sparkline and the delta come from one
     * reconstruction method applied to every mark — mixing the two would put a
     * fake step on the last point.
     */
    private function buildMetrics(int $gymId): array
    {
        $weeks = $this->weekMarks();

        $total = $this->series($weeks, fn (Carbon $at) => $this->totalMembersAsOf($gymId, $at));
        $active = $this->series($weeks, fn (Carbon $at) => $this->activeMembershipsAsOf($gymId, $at));
        $expiring = $this->series($weeks, fn (Carbon $at) => $this->expiringAsOf($gymId, $at));
        $atRisk = $this->series($weeks, fn (Carbon $at) => $this->atRiskAsOf($gymId, $at));
        $noMembership = $this->series($weeks, fn (Carbon $at) => $this->withoutMembershipAsOf($gymId, $at));

        return [
            [
                'id' => 'total',
                'label' => 'Total members',
                'tone' => 'blue',
                'value' => 0,
                'series' => $total,
                'delta' => ['direction' => 'flat', 'label' => ''],
            ],
            [
                'id' => 'active',
                'label' => 'Active memberships',
                'tone' => 'green',
                'value' => 0,
                'series' => $active,
                'delta' => $this->monthDelta($active),
            ],
            [
                'id' => 'expiring',
                'label' => 'Expiring in 30 days',
                'tone' => 'amber',
                'value' => 0,
                'series' => $expiring,
                'delta' => $this->monthDelta($expiring),
            ],
            [
                'id' => 'at_risk',
                'label' => 'At risk',
                'tone' => 'red',
                'value' => 0,
                'series' => $atRisk,
                'delta' => $this->monthDelta($atRisk),
            ],
            [
                'id' => 'no_membership',
                'label' => 'No membership',
                'tone' => 'slate',
                'value' => 0,
                'series' => $noMembership,
                'delta' => $this->monthDelta($noMembership),
            ],
        ];
    }

    private function liveTotalMembers(int $gymId): int
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            ->count();
    }

    private function liveActiveQuery(int $gymId): Builder
    {
        return Membership::query()
            ->where('gym_id', $gymId)
            ->where('status', Membership::STATUS_ACTIVE);
    }

    private function liveWithoutMembership(int $gymId): int
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            ->whereDoesntHave('memberships')
            ->count();
    }

    /**
     * Week-ending dates, oldest first, with the last mark being right now.
     *
     * @return array<int, Carbon>
     */
    private function weekMarks(): array
    {
        $marks = [];
        for ($i = self::SPARKLINE_WEEKS - 1; $i >= 0; $i--) {
            $marks[] = $i === 0 ? now() : now()->subWeeks($i)->endOfDay();
        }

        return $marks;
    }

    /**
     * @param  array<int, Carbon>  $weeks
     * @return array<int, int>
     */
    private function series(array $weeks, callable $countAt): array
    {
        return array_map(static fn (Carbon $at) => $countAt($at), $weeks);
    }

    /**
     * Percentage move against the mark four weeks back.
     *
     * @param  array<int, int>  $series
     */
    private function monthDelta(array $series): array
    {
        $now = (int) end($series);
        $then = (int) ($series[count($series) - 5] ?? $series[0] ?? 0);

        if ($then === 0) {
            return [
                'direction' => $now > 0 ? 'up' : 'flat',
                'label' => $now > 0 ? 'New this month' : 'No change',
            ];
        }

        $change = (int) round((($now - $then) / $then) * 100);

        return [
            'direction' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'),
            'label' => abs($change) . '% vs last month',
        ];
    }

    private function totalMembersAsOf(int $gymId, Carbon $at): int
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            ->where('created_at', '<=', $at)
            ->count();
    }

    /**
     * Memberships that were running on a given date. Reconstructed from the
     * lifecycle timestamps rather than the current `status` column, which only
     * describes today.
     */
    private function activeAsOfQuery(int $gymId, Carbon $at): Builder
    {
        return Membership::query()
            ->where('gym_id', $gymId)
            ->where('created_at', '<=', $at)
            ->whereDate('start_date', '<=', $at)
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $at))
            ->where(fn (Builder $q) => $q->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $at))
            ->where(fn (Builder $q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', $at))
            ->where(fn (Builder $q) => $q->whereNull('paused_at')->orWhere('paused_at', '>', $at));
    }

    private function activeMembershipsAsOf(int $gymId, Carbon $at): int
    {
        return $this->activeAsOfQuery($gymId, $at)->count();
    }

    private function expiringAsOf(int $gymId, Carbon $at): int
    {
        return $this->applyExpiringWindow($this->activeAsOfQuery($gymId, $at), $at)->count();
    }

    private function atRiskAsOf(int $gymId, Carbon $at): int
    {
        return $this->applyAtRiskWindow($this->activeAsOfQuery($gymId, $at), $gymId, $at)->count();
    }

    /**
     * Memberships that will genuinely lapse inside the window. Auto-renewing
     * memberships rebill on their next billing date and are left out.
     */
    private function applyExpiringWindow(Builder $query, Carbon $at): Builder
    {
        return $query
            ->where('auto_renew', false)
            ->whereNotNull('end_date')
            ->whereBetween('end_date', [
                $at->copy()->startOfDay(),
                $at->copy()->startOfDay()->addDays(30),
            ]);
    }

    /**
     * A running membership is "at risk" when its renewal date has already passed
     * or the member has not been through the door in 30 days.
     */
    private function applyAtRiskWindow(Builder $query, int $gymId, Carbon $at): Builder
    {
        $renewal = "coalesce(case when memberships.auto_renew = 1 then memberships.next_billing_date end, memberships.end_date)";

        return $query->where(function (Builder $q) use ($renewal, $gymId, $at) {
            $q->whereRaw("{$renewal} < ?", [$at->copy()->startOfDay()])
                ->orWhereNotExists(function ($visit) use ($gymId, $at) {
                    $visit->from('check_ins')
                        ->selectRaw('1')
                        ->whereColumn('check_ins.user_id', 'memberships.user_id')
                        ->where('check_ins.gym_id', $gymId)
                        ->where('check_ins.is_valid', true)
                        ->whereBetween('check_ins.checked_in_at', [
                            $at->copy()->subDays(self::QUIET_DAYS),
                            $at,
                        ]);
                });
        });
    }

    private function withoutMembershipAsOf(int $gymId, Carbon $at): int
    {
        return User::query()
            ->where('gym_id', $gymId)
            ->where('role', User::ROLE_MEMBER)
            ->when(!$at->isToday(), fn (Builder $q) => $q->where('created_at', '<=', $at))
            // start_date is the business fact about when the member was on a
            // plan; created_at only records when the row was written, which
            // imports and migrations routinely stamp out of order.
            ->whereNotExists(function ($membership) use ($gymId, $at) {
                $membership->from('memberships')
                    ->selectRaw('1')
                    ->whereColumn('memberships.user_id', 'users.id')
                    ->where('memberships.gym_id', $gymId)
                    ->whereNull('memberships.deleted_at')
                    ->whereDate('memberships.start_date', '<=', $at);
            })
            ->count();
    }
}
