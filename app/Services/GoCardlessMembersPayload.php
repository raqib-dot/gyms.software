<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\MemberBillingProfile;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

/**
 * Builds the payload for the React GoCardless members page
 * (/gym/payments/gocardless).
 *
 * Everything the page shows comes from here: the headline mandate figures,
 * the filter tab counts, and one serialized row per member billing profile.
 */
class GoCardlessMembersPayload
{
    private const PER_PAGE = 15;

    /** Mandates that can no longer collect but were not cancelled by anyone. */
    private const FAILED_MANDATE_STATUSES = ['failed', 'expired', 'blocked'];

    private const STATUS_FILTERS = ['active', 'pending', 'cancelled', 'failed'];

    private string $currency = 'GBP';

    public function __construct(
        private readonly GoCardlessProfileSyncService $profileSyncService,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $query, bool $syncPage = true): array
    {
        $gym = Gym::find((int) $viewer->gym_id);
        $this->currency = strtoupper(trim((string) ($gym?->currency ?: 'GBP')));

        $gymId = (int) $viewer->gym_id;
        $storageReady = MemberBillingProfile::storageReady(false);
        $state = $this->normalizeQuery($query);

        $payload = [
            'meta' => [
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'storage_ready' => $storageReady,
                'synced_at' => Carbon::now()->format('H:i'),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('gym.payments.gocardless-members.data'),
                'export' => route('gym.payments.gocardless-members.export'),
                'back' => route('payments.index'),
            ],
            'query' => $state,
        ];

        if (! $storageReady) {
            return $payload + [
                'stats' => [],
                'tabs' => $this->tabs(null),
                'rows' => [],
                'pagination' => ['page' => 1, 'last_page' => 1, 'total' => 0, 'from' => 0, 'to' => 0, 'per_page' => self::PER_PAGE],
            ];
        }

        $profiles = $this->filteredQuery($gymId, $state)
            ->with([
                'user:id,gym_id,name,first_name,last_name,email,member_number,photo_path',
                'user.latestMembership:id,gym_id,user_id,membership_plan_id,status,auto_renew,start_date,next_billing_date',
                'user.latestMembership.membershipPlan:id,name,price,billing_period,billing_interval',
            ])
            ->paginate(self::PER_PAGE, ['*'], 'page', $state['page'])
            ->withQueryString();

        if ($syncPage && $profiles->count() > 0) {
            $this->profileSyncService->syncProfiles($profiles->getCollection());
        }

        $lastPayments = $this->latestSettledPayments($gymId, $profiles->getCollection(), $gym);

        return $payload + [
            'stats' => $this->stats($gymId),
            'tabs' => $this->tabs($gymId),
            'rows' => $profiles->getCollection()
                ->map(fn (MemberBillingProfile $profile): array => $this->row($profile, $lastPayments))
                ->all(),
            'pagination' => [
                'page' => $profiles->currentPage(),
                'last_page' => $profiles->lastPage(),
                'total' => $profiles->total(),
                'from' => (int) ($profiles->firstItem() ?? 0),
                'to' => (int) ($profiles->lastItem() ?? 0),
                'per_page' => $profiles->perPage(),
            ],
        ];
    }

    /**
     * Rows for the CSV export, honouring the same filters as the table.
     *
     * @param array<string, mixed> $query
     * @return array{header: array<int, string>, rows: array<int, array<int, string>>}
     */
    public function exportRows(User $viewer, array $query): array
    {
        $state = $this->normalizeQuery($query);
        $gymId = (int) $viewer->gym_id;

        $rows = [];

        if (MemberBillingProfile::storageReady(false)) {
            $profiles = $this->filteredQuery($gymId, $state)
                ->with([
                    'user:id,gym_id,name,first_name,last_name,email,member_number',
                    'user.latestMembership:id,gym_id,user_id,membership_plan_id,status,auto_renew,start_date,next_billing_date',
                    'user.latestMembership.membershipPlan:id,name,price,billing_period,billing_interval',
                ])
                ->get();

            foreach ($profiles as $profile) {
                $membership = $profile->user?->latestMembership;
                $plan = $membership?->membershipPlan;
                $nextBilling = $this->billedFromMandate($profile, $membership)
                    ? $membership->next_billing_date
                    : $profile->next_billing_date;

                $rows[] = [
                    (string) ($this->memberName($profile) ?: 'Member'),
                    (string) ($profile->user?->email ?? ''),
                    (string) ($plan?->name ?? ''),
                    (string) ($profile->mandate_status ?? ''),
                    (string) ($profile->subscription_status ?? ''),
                    (string) ($nextBilling?->format('Y-m-d') ?? ''),
                    (string) ($profile->last_successful_payment_at?->format('Y-m-d H:i') ?? ''),
                    (string) ($profile->last_failed_payment_at?->format('Y-m-d H:i') ?? ''),
                    $profile->action_required ? 'yes' : 'no',
                    (string) ($profile->action_reason ?? ''),
                ];
            }
        }

        return [
            'header' => [
                'Name', 'Email', 'Plan', 'Mandate status', 'Subscription status',
                'Next billing', 'Last successful payment', 'Last failed payment',
                'Action required', 'Action reason',
            ],
            'rows' => $rows,
        ];
    }

    // ── Query handling ──────────────────────────────────────────────────────

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private function normalizeQuery(array $query): array
    {
        $statuses = $query['statuses'] ?? [];
        if (is_string($statuses)) {
            $statuses = explode(',', $statuses);
        }
        $statuses = array_values(array_intersect(
            array_map(static fn ($value): string => strtolower(trim((string) $value)), array_filter((array) $statuses, 'is_scalar')),
            self::STATUS_FILTERS
        ));

        // Every other filter is a single value. One sent as an array
        // (?search[]=x) is treated as not sent; casting it answered with a 500.
        $query = array_filter($query, 'is_scalar');

        return [
            'filter' => in_array((string) ($query['filter'] ?? ''), ['action-needed', 'mandate-cancelled', 'failed-payments', 'upcoming-billing'], true)
                ? (string) $query['filter']
                : '',
            'search' => trim((string) ($query['search'] ?? '')),
            'from' => $this->normalizeDate($query['from'] ?? null),
            'to' => $this->normalizeDate($query['to'] ?? null),
            'statuses' => $statuses,
            'sort' => in_array((string) ($query['sort'] ?? ''), ['member', 'next_billing'], true) ? (string) $query['sort'] : '',
            'dir' => (string) ($query['dir'] ?? '') === 'desc' ? 'desc' : 'asc',
            'page' => max(1, (int) ($query['page'] ?? 1)),
        ];
    }

    private function normalizeDate(mixed $value): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        try {
            return Carbon::parse($value)->toDateString();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * @param array<string, mixed> $state
     */
    private function filteredQuery(int $gymId, array $state): Builder
    {
        $query = $this->baseQuery($gymId);

        match ($state['filter']) {
            'action-needed' => $query->where('action_required', true),
            'mandate-cancelled' => $query->where('mandate_status', 'cancelled'),
            'failed-payments' => $this->scopeCurrentlyFailing($query),
            'upcoming-billing' => $this->scopeUpcomingBilling($query),
            default => null,
        };

        if ($state['search'] !== '') {
            $search = $state['search'];
            $query->whereHas('user', function (Builder $userQuery) use ($search): void {
                $userQuery->where('name', 'like', '%'.$search.'%')
                    ->orWhere('first_name', 'like', '%'.$search.'%')
                    ->orWhere('last_name', 'like', '%'.$search.'%')
                    ->orWhere('email', 'like', '%'.$search.'%');
            });
        }

        if ($state['from'] !== null || $state['to'] !== null) {
            $this->scopeNextBillingBetween($query, $state['from'], $state['to']);
        }

        if ($state['statuses'] !== []) {
            $query->where(function (Builder $statusQuery) use ($state): void {
                foreach ($state['statuses'] as $status) {
                    match ($status) {
                        'active' => $statusQuery->orWhere('mandate_status', 'active'),
                        'pending' => $statusQuery->orWhereIn('mandate_status', GoCardlessStatusLabels::PENDING_MANDATE_STATUSES),
                        'cancelled' => $statusQuery->orWhere('mandate_status', 'cancelled'),
                        'failed' => $statusQuery->orWhereIn('mandate_status', self::FAILED_MANDATE_STATUSES),
                        default => null,
                    };
                }
            });
        }

        match ($state['sort']) {
            'member' => $query->orderBy(
                User::query()->select('first_name')->whereColumn('users.id', 'member_billing_profiles.user_id'),
                $state['dir']
            )->orderBy('id'),
            'next_billing' => $query
                ->orderByRaw('next_billing_date IS NULL')
                ->orderBy('next_billing_date', $state['dir'])
                ->orderBy('id'),
            default => $query
                ->orderByDesc('action_required')
                ->orderByRaw('next_billing_date IS NULL')
                ->orderBy('next_billing_date')
                ->orderBy('id'),
        };

        return $query;
    }

    private function baseQuery(int $gymId): Builder
    {
        return MemberBillingProfile::query()
            ->where('gym_id', $gymId)
            ->where('provider', 'gocardless');
    }

    private function scopeCurrentlyFailing(Builder $query): void
    {
        $query->whereNotNull('last_failed_payment_at')
            ->where(function (Builder $inner): void {
                $inner->whereNull('last_successful_payment_at')
                    ->orWhereColumn('last_failed_payment_at', '>=', 'last_successful_payment_at');
            });
    }

    private function scopeUpcomingBilling(Builder $query): void
    {
        $this->scopeNextBillingBetween(
            $query,
            Carbon::today()->toDateString(),
            Carbon::today()->addDays(7)->toDateString(),
        );
    }

    /**
     * Profiles next billed between two dates (either end may be open). A
     * member charged from the mandate has no date on the profile, so the
     * membership's own due date counts for them.
     */
    private function scopeNextBillingBetween(Builder $query, ?string $from, ?string $to): void
    {
        $query->where(function (Builder $either) use ($from, $to): void {
            $either
                ->where(function (Builder $profile) use ($from, $to): void {
                    if ($from !== null) {
                        $profile->whereDate('next_billing_date', '>=', $from);
                    }
                    if ($to !== null) {
                        $profile->whereDate('next_billing_date', '<=', $to);
                    }
                })
                ->orWhere(function (Builder $mandate) use ($from, $to): void {
                    $mandate
                        ->whereNotNull('provider_subscription_id')
                        ->where('provider_subscription_id', '!=', '')
                        ->whereIn('subscription_status', GoCardlessStatusLabels::ENDED_SUBSCRIPTION_STATUSES)
                        ->whereIn('mandate_status', GoCardlessStatusLabels::COLLECTABLE_MANDATE_STATUSES);
                    if ($from !== null) {
                        $mandate->where($this->mandateBillingDate(), '>=', $from);
                    }
                    if ($to !== null) {
                        $mandate->where($this->mandateBillingDate(), '<=', $to);
                    }
                });
        });
    }

    /**
     * The due date of the member's latest membership while the nightly run
     * charges it (active and renewing by itself), as a subquery on a
     * billing profile row. The same membership row() reads.
     */
    private function mandateBillingDate(): Builder
    {
        return Membership::query()
            ->selectRaw('CASE WHEN memberships.status = ? AND memberships.auto_renew = 1 THEN memberships.next_billing_date END', [Membership::STATUS_ACTIVE])
            ->whereColumn('memberships.user_id', 'member_billing_profiles.user_id')
            ->orderByDesc('memberships.start_date')
            ->orderByDesc('memberships.id')
            ->limit(1);
    }

    // ── Header stats ────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function stats(int $gymId): array
    {
        $activeMandates = (int) $this->baseQuery($gymId)->where('mandate_status', 'active')->count();
        $activeThisMonth = (int) $this->baseQuery($gymId)
            ->where('mandate_status', 'active')
            ->where('created_at', '>=', Carbon::now()->startOfMonth())
            ->count();
        $actionNeeded = (int) $this->baseQuery($gymId)->where('action_required', true)->count();

        $failedLast30 = $this->failedPaymentsCount($gymId, 30);
        $failedLast7 = $this->failedPaymentsCount($gymId, 7);

        $upcoming = $this->upcomingBilling($gymId);

        [$rate, $collections] = $this->successRate($gymId, Carbon::now()->subDays(30), Carbon::now());
        [$previousRate] = $this->successRate($gymId, Carbon::now()->subDays(60), Carbon::now()->subDays(30));
        $rateDelta = $rate !== null && $previousRate !== null ? round($rate - $previousRate, 1) : null;

        return [
            [
                'key' => 'active-mandates',
                'label' => 'Active mandates',
                'value' => number_format($activeMandates),
                'sub' => $activeThisMonth.' added this month',
                'sub_tone' => $activeThisMonth > 0 ? 'good' : 'muted',
                'icon' => 'members',
                'tone' => 'good',
            ],
            [
                'key' => 'action-needed',
                'label' => 'Action needed',
                'value' => number_format($actionNeeded),
                'sub' => $actionNeeded === 1 ? 'member to follow up' : 'members to follow up',
                'sub_tone' => $actionNeeded > 0 ? 'warn' : 'muted',
                'icon' => 'alert',
                'tone' => 'warn',
            ],
            [
                'key' => 'failed-collections',
                'label' => 'Failed collections',
                'value' => number_format($failedLast30),
                'sub' => $failedLast7.' in the last week',
                'sub_tone' => $failedLast7 > 0 ? 'bad' : 'muted',
                'icon' => 'shield',
                'tone' => 'bad',
            ],
            [
                'key' => 'upcoming-billing',
                'label' => 'Next 7 days billing',
                'value' => $this->money($upcoming['amount']),
                'sub' => $upcoming['members'].($upcoming['members'] === 1 ? ' member' : ' members'),
                'sub_tone' => 'info',
                'icon' => 'calendar',
                'tone' => 'info',
            ],
            [
                'key' => 'success-rate',
                'label' => 'Success rate',
                'value' => $rate === null ? '—' : $rate.'%',
                'sub' => $rate === null
                    ? 'No collections in the last 30 days'
                    : ($rateDelta === null
                        ? $collections.' collections in 30 days'
                        : ($rateDelta >= 0 ? '+' : '').$rateDelta.'% vs previous 30 days'),
                'sub_tone' => $rateDelta !== null && $rateDelta < 0 ? 'bad' : 'good',
                'icon' => 'trend',
                'tone' => 'good',
            ],
        ];
    }

    private function failedPaymentsCount(int $gymId, int $days): int
    {
        $cutoff = Carbon::now()->subDays($days);

        return (int) Payment::query()
            ->where('gym_id', $gymId)
            ->where('payment_provider', 'gocardless')
            ->where('status', 'failed')
            ->where(function (Builder $query) use ($cutoff): void {
                $query->where('processed_at', '>=', $cutoff)
                    ->orWhere(function (Builder $inner) use ($cutoff): void {
                        $inner->whereNull('processed_at')->where('created_at', '>=', $cutoff);
                    });
            })
            ->count();
    }

    /**
     * @return array{amount: float, members: int}
     */
    private function upcomingBilling(int $gymId): array
    {
        $profiles = tap($this->baseQuery($gymId), fn (Builder $query) => $this->scopeUpcomingBilling($query))
            ->with([
                'user:id,gym_id',
                'user.latestMembership:id,gym_id,user_id,membership_plan_id',
                'user.latestMembership.membershipPlan:id,price',
            ])
            ->get();

        $amount = $profiles->sum(
            fn (MemberBillingProfile $profile): float => (float) ($profile->user?->latestMembership?->membershipPlan?->price ?? 0)
        );

        return ['amount' => round($amount, 2), 'members' => $profiles->count()];
    }

    /**
     * @return array{0: float|null, 1: int}
     */
    private function successRate(int $gymId, Carbon $from, Carbon $to): array
    {
        $counts = Payment::query()
            ->where('gym_id', $gymId)
            ->where('payment_provider', 'gocardless')
            ->whereIn('status', ['succeeded', 'refunded', 'failed'])
            ->whereBetween('created_at', [$from, $to])
            ->selectRaw("SUM(CASE WHEN status = 'failed' THEN 1 ELSE 0 END) as failed, COUNT(*) as total")
            ->first();

        $total = (int) ($counts->total ?? 0);
        if ($total === 0) {
            return [null, 0];
        }

        $failed = (int) ($counts->failed ?? 0);

        return [round((($total - $failed) / $total) * 100, 1), $total];
    }

    // ── Filter tabs ─────────────────────────────────────────────────────────

    /**
     * @return array<int, array<string, mixed>>
     */
    private function tabs(?int $gymId): array
    {
        $count = fn (callable $scope): int => $gymId === null
            ? 0
            : (int) tap($this->baseQuery($gymId), $scope)->count();

        return [
            ['key' => '', 'label' => 'All members', 'count' => $count(static function (): void {})],
            ['key' => 'action-needed', 'label' => 'Action needed', 'count' => $count(static function (Builder $query): void {
                $query->where('action_required', true);
            }), 'tone' => 'warn'],
            ['key' => 'mandate-cancelled', 'label' => 'Mandate cancelled', 'count' => $count(static function (Builder $query): void {
                $query->where('mandate_status', 'cancelled');
            }), 'tone' => 'bad'],
            ['key' => 'failed-payments', 'label' => 'Failed payments', 'count' => $count(function (Builder $query): void {
                $this->scopeCurrentlyFailing($query);
            }), 'tone' => 'bad'],
            ['key' => 'upcoming-billing', 'label' => 'Upcoming billing', 'count' => $count(function (Builder $query): void {
                $this->scopeUpcomingBilling($query);
            }), 'tone' => 'info'],
        ];
    }

    // ── Rows ────────────────────────────────────────────────────────────────

    /**
     * Latest settled (succeeded/failed/refunded) GoCardless payment per member
     * on this page, keyed by user id.
     *
     * @return Collection<int, Payment>
     */
    private function latestSettledPayments(int $gymId, Collection $profiles, ?Gym $gym): Collection
    {
        $userIds = $profiles->pluck('user_id')->filter()->map(fn ($id): int => (int) $id)->values();
        if ($userIds->isEmpty()) {
            return collect();
        }

        $ranked = Payment::query()
            ->select('*')
            ->selectRaw('ROW_NUMBER() OVER (PARTITION BY user_id ORDER BY COALESCE(processed_at, scheduled_date, created_at) DESC, id DESC) AS latest_rank')
            ->where('gym_id', $gymId)
            ->where('payment_provider', 'gocardless')
            ->whereIn('status', ['succeeded', 'failed', 'refunded'])
            ->whereIn('user_id', $userIds->all());

        $payments = Payment::query()
            ->fromSub($ranked, 'payments')
            ->where('latest_rank', 1)
            ->get();

        if ($gym !== null) {
            // One shared gym instance so canBeRetried() does not lazy-load it per row.
            $payments->each(fn (Payment $payment) => $payment->setRelation('gym', $gym));
        }

        return $payments->keyBy(fn (Payment $payment): int => (int) $payment->user_id);
    }

    /**
     * @param Collection<int, Payment> $lastPayments
     * @return array<string, mixed>
     */
    private function row(MemberBillingProfile $profile, Collection $lastPayments): array
    {
        $member = $profile->user;
        $membership = $member?->latestMembership;
        $plan = $membership?->membershipPlan;
        $name = $this->memberName($profile) ?: 'Member';
        $lastPayment = $lastPayments->get((int) $profile->user_id);
        $billedFromMandate = $this->billedFromMandate($profile, $membership);
        $subscriptionCancelled = ! $billedFromMandate
            && ((string) $profile->subscription_status === 'cancelled'
                || in_array((string) $profile->mandate_status, GoCardlessStatusLabels::DEAD_MANDATE_STATUSES, true));

        return [
            'id' => (int) $profile->id,
            'member' => [
                'name' => $name,
                'email' => (string) ($member?->email ?? ''),
                'initials' => $this->initials($name),
                'photo_url' => $member !== null && trim((string) ($member->photo_path ?? '')) !== ''
                    ? route('members.photo', $member)
                    : null,
                'url' => $member !== null ? route('members.show', $member) : null,
            ],
            'plan' => [
                'name' => $plan?->name ?? 'No membership plan',
                'price' => $plan !== null ? $this->money((float) $plan->price).' / '.$this->periodNoun($plan) : null,
            ],
            'mandate' => $this->mandateBadge($profile),
            'subscription' => $this->subscriptionCell($profile, $billedFromMandate),
            'next_billing' => $this->nextBillingCell(
                $billedFromMandate ? $membership->next_billing_date : $profile->next_billing_date,
                $subscriptionCancelled,
            ),
            'last_payment' => $this->lastPaymentCell($lastPayment),
            'billing_amount' => $subscriptionCancelled || $plan === null
                ? $this->money(0.0)
                : $this->money((float) $plan->price),
            'action' => $this->rowAction($profile, $lastPayment),
            'urls' => [
                'show' => route('gym.payments.gocardless-members.show', $profile),
                'payments' => $member !== null
                    ? route('payments.index', ['search' => $member->email, 'provider' => 'gocardless'])
                    : null,
            ],
        ];
    }

    /**
     * The GoCardless subscription has stopped (the app cancels it when a
     * member moves to a plan with another price or cycle) and the nightly
     * run charges the mandate on the membership's own due date instead. The
     * profile keeps the old subscription as cancelled with no next date, so
     * the page said Cancelled, 0.00 and "No upcoming" for a member who is
     * charged every period.
     */
    private function billedFromMandate(MemberBillingProfile $profile, ?Membership $membership): bool
    {
        return $membership !== null
            && $membership->status === Membership::STATUS_ACTIVE
            && (bool) $membership->auto_renew
            && trim((string) $profile->provider_subscription_id) !== ''
            && in_array(strtolower(trim((string) $profile->subscription_status)), GoCardlessStatusLabels::ENDED_SUBSCRIPTION_STATUSES, true)
            && in_array((string) $profile->mandate_status, GoCardlessStatusLabels::COLLECTABLE_MANDATE_STATUSES, true);
    }

    private function memberName(MemberBillingProfile $profile): string
    {
        $member = $profile->user;
        if ($member === null) {
            return '';
        }

        $name = trim(trim((string) $member->first_name).' '.trim((string) $member->last_name));

        return $name !== '' ? $name : trim((string) $member->name);
    }

    /**
     * @return array<string, string>
     */
    private function mandateBadge(MemberBillingProfile $profile): array
    {
        return GoCardlessStatusLabels::mandate($profile->mandate_status, (bool) $profile->action_required);
    }

    /**
     * @return array<string, string|null>
     */
    private function subscriptionCell(MemberBillingProfile $profile, bool $billedFromMandate): array
    {
        if (! $billedFromMandate && (string) $profile->subscription_status === 'cancelled') {
            return [
                'label' => 'Cancelled',
                'sub' => 'Ended '.$profile->updated_at?->format('d M Y'),
            ];
        }

        $plan = $profile->user?->latestMembership?->membershipPlan;
        $since = $profile->user?->latestMembership?->start_date ?? $profile->created_at;

        return [
            'label' => trim($this->periodAdjective($plan).' Direct Debit'),
            'sub' => $since !== null ? 'Since '.$since->format('d M Y') : null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private function nextBillingCell(?Carbon $date, bool $subscriptionCancelled): array
    {
        if ($date === null) {
            return [
                'label' => '—',
                'sub' => $subscriptionCancelled ? 'No upcoming' : 'Not scheduled',
                'sub_tone' => 'muted',
                'sort' => null,
            ];
        }

        $days = (int) Carbon::today()->diffInDays($date->copy()->startOfDay(), false);

        return [
            'label' => $date->format('d M Y'),
            'sub' => match (true) {
                $days < 0 => abs($days).($days === -1 ? ' day' : ' days').' overdue',
                $days === 0 => 'Today',
                $days === 1 => 'Tomorrow',
                default => 'In '.$days.' days',
            },
            'sub_tone' => $days < 0 ? 'bad' : ($days <= 7 ? 'info' : 'muted'),
            'sort' => $date->toDateString(),
        ];
    }

    /**
     * @return array<string, mixed>|null
     */
    private function lastPaymentCell(?Payment $payment): ?array
    {
        if ($payment === null) {
            return null;
        }

        $status = (string) $payment->status;
        $when = $payment->processed_at ?? $payment->scheduled_date ?? $payment->created_at;

        return [
            'date' => $when?->format('d M Y'),
            'amount' => $this->money((float) $payment->amount),
            'status' => match ($status) {
                'succeeded' => 'Paid',
                'failed' => 'Failed',
                'refunded' => 'Refunded',
                default => ucfirst($status),
            },
            'tone' => match ($status) {
                'succeeded' => 'good',
                'failed' => 'bad',
                default => 'muted',
            },
            // Where GoCardless has the collection while ours still says pending.
            'gocardless_status' => $status === 'pending' ? GoCardlessStatusLabels::payment($payment) : null,
            'url' => route('payments.show', $payment),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    private function rowAction(MemberBillingProfile $profile, ?Payment $lastPayment): array
    {
        if ($lastPayment !== null && $lastPayment->isFailed() && $lastPayment->canBeRetried()) {
            return [
                'type' => 'retry',
                'label' => 'Retry',
                'retry_url' => route('payments.retry', $lastPayment),
            ];
        }

        if ($profile->action_required) {
            return [
                'type' => 'follow-up',
                'label' => 'Follow up',
                'retry_url' => null,
            ];
        }

        return ['type' => 'view', 'label' => 'View', 'retry_url' => null];
    }

    // ── Small helpers ───────────────────────────────────────────────────────

    private function periodNoun(?object $plan): string
    {
        $period = strtolower(trim((string) ($plan?->billing_period ?? '')));
        $interval = max(1, (int) ($plan?->billing_interval ?? 1));

        $noun = match ($period) {
            'monthly', 'month' => 'month',
            'yearly', 'annual', 'annually', 'year' => 'year',
            'weekly', 'week' => 'week',
            'quarterly', 'quarter' => 'quarter',
            'daily', 'day' => 'day',
            default => $period !== '' ? $period : 'month',
        };

        return $interval > 1 ? $interval.' '.str($noun)->plural() : $noun;
    }

    private function periodAdjective(?object $plan): string
    {
        $period = strtolower(trim((string) ($plan?->billing_period ?? '')));

        return match ($period) {
            'monthly', 'month' => 'Monthly',
            'yearly', 'annual', 'annually', 'year' => 'Yearly',
            'weekly', 'week' => 'Weekly',
            'quarterly', 'quarter' => 'Quarterly',
            'daily', 'day' => 'Daily',
            default => 'Monthly',
        };
    }

    private function money(float $amount): string
    {
        $formatted = $this->symbol().number_format(abs($amount), 2);

        return $amount < 0 ? '-'.$formatted : $formatted;
    }

    private function symbol(): string
    {
        return match ($this->currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $this->currency.' ',
        };
    }

    private function initials(string $name): string
    {
        $parts = array_values(array_filter(preg_split('/\s+/', trim($name)) ?: []));

        if ($parts === []) {
            return '—';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
