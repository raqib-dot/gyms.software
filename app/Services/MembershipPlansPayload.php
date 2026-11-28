<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\MembershipPlan;
use App\Models\User;
use App\Support\Billing\MembershipPlanCurrencySync;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Builds the payload for the React membership plans page (/gym/memberships).
 *
 * Every figure on the page is read from a table the app already writes to:
 * membership_plans for the plans themselves, memberships for who is on each one
 * and what they pay, and audit_logs for the change history. There is no freeze
 * policy, notice period or guest pass table in this codebase, so the page does
 * not report any of those.
 */
class MembershipPlansPayload
{
    /** Memberships in these states count as someone currently on the plan. */
    private const LIVE_STATUSES = [
        Membership::STATUS_ACTIVE,
        Membership::STATUS_PAUSED,
    ];

    /** Memberships that never started, so they are left out of every figure. */
    private const UNSTARTED_STATUSES = [
        Membership::STATUS_PENDING,
        Membership::STATUS_AWAITING_RECEPTION_PAYMENT,
    ];

    /** Month-ends drawn in the member trend line on each card. */
    private const TREND_MONTHS = 6;

    /** A joiner has to be this many days in before they count towards retention. */
    private const RETENTION_MIN_DAYS = 90;

    /** How far back the growth figures on the metric tiles compare against. */
    private const COMPARE_DAYS = 30;

    /** Entries listed under "Recent changes". */
    private const CHANGE_LIMIT = 8;

    /** How many months of pay each billing period covers. */
    private const PERIOD_MONTHS = [
        'daily' => 12 / 365,
        'weekly' => 12 / 52,
        'monthly' => 1.0,
        'quarterly' => 3.0,
        'bi_annual' => 6.0,
        'yearly' => 12.0,
    ];

    /** Status filter options, in the order the dropdown lists them. */
    private const STATUSES = [
        'active' => 'Active',
        'inactive' => 'Inactive',
    ];

    /** Sort options, in the order the dropdown lists them. */
    private const SORTS = [
        'order' => 'Your order',
        'members' => 'Most members',
        'revenue' => 'Most income',
        'price_desc' => 'Price high to low',
        'price' => 'Price low to high',
        'name' => 'Name A–Z',
    ];

    /** Billing periods the plan form offers. */
    public const BILLING_PERIODS = [
        'daily' => 'Daily',
        'weekly' => 'Weekly',
        'monthly' => 'Monthly',
        'quarterly' => 'Quarterly',
        'bi_annual' => 'Every 6 months',
        'yearly' => 'Yearly',
        'per_session' => 'Day Pass & Single Session',
    ];

    /** Commitment types the plan form offers. */
    private const COMMITMENT_TYPES = [
        'rolling' => 'Rolling — cancel anytime',
        'contract' => 'Contract — minimum term',
        'one_off' => 'Day Pass & Single Session — no renewal',
    ];

    /** What happens to a contract once its minimum term is up. */
    public const CONTRACT_END_BEHAVIOURS = [
        'roll_monthly' => 'Carry on month to month',
        'end' => 'End the membership',
    ];

    /** How a rolling plan is paid each period. */
    public const RENEWAL_COLLECTIONS = [
        'member_choice' => 'Member chooses: automatic or at the gym',
        'automatic' => 'Always automatic (card or Direct Debit)',
        'at_gym' => 'Always at the gym (kiosk or reception)',
    ];

    /** Who the plan is sold to. Gyms that charge one price leave this alone. */
    public const AUDIENCES = [
        'anyone' => 'Anyone',
        'women' => 'Women only',
        'men' => 'Men only',
    ];

    /** Plan fields worth naming in the change history, and what to call them. */
    private const CHANGE_LABELS = [
        'name' => 'Name',
        'description' => 'Description',
        'price' => 'Price',
        'joining_fee' => 'Joining fee',
        'billing_period' => 'Billing period',
        'billing_interval' => 'Billing interval',
        'duration_days' => 'Duration',
        'auto_renew' => 'Auto-renew',
        'commitment_type' => 'Membership type',
        'minimum_contract_months' => 'Minimum term',
        'contract_end_behaviour' => 'When the contract ends',
        'renewal_collection' => 'How members pay each period',
        'allows_linked_gym_access' => 'Linked gym access',
        'has_class_access' => 'Class access',
        'class_bookings_per_period' => 'Class bookings',
        'visit_limit_per_period' => 'Visit limit',
        'max_access_per_day' => 'Visits per day',
        'has_trainer_access' => 'Trainer access',
        'trainer_sessions_per_period' => 'Trainer sessions',
        'has_epos_discount' => 'Shop discount',
        'epos_discount_percentage' => 'Discount rate',
        'has_24_7_access' => '24/7 access',
        'max_members' => 'Place limit',
        'is_featured' => 'Featured',
        'is_active' => 'Status',
        'is_visible' => 'Shown on website',
        'display_order' => 'Position',
        'audience' => 'Available to',
    ];

    /** Fields shown as money in the change history. */
    private const MONEY_FIELDS = ['price', 'joining_fee'];

    /** Fields shown as yes/no in the change history. */
    private const BOOLEAN_FIELDS = [
        'auto_renew',
        'allows_linked_gym_access',
        'has_class_access',
        'has_trainer_access',
        'has_epos_discount',
        'has_24_7_access',
        'is_featured',
        'is_active',
        'is_visible',
    ];

    /** Bar colours for the plan breakdown, reused in order. */
    private const BAR_COLORS = ['#006bff', '#f97316', '#10b981', '#8b5cf6', '#ec4899', '#0ea5e9'];

    private string $currency = 'GBP';

    private bool $gymTakesAutomaticPayments = true;

    /**
     * The full first-paint payload.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(User $viewer, array $query = []): array
    {
        $gym = Gym::query()->findOrFail((int) $viewer->gym_id);
        $this->currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));

        return [
            'meta' => [
                'title' => 'Membership plans',
                'subtitle' => 'What you sell, who is on each plan and what it brings in each month.',
                'gym_name' => $gym->name,
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
            ],
            'routes' => [
                'index' => route('memberships.index'),
                'data' => route('memberships.plans.data'),
                'store' => route('memberships.plans.store'),
                'members' => route('members.index'),
            ],
            'csrf' => csrf_token(),
            'permissions' => [
                // Same gate as the plan routes: prices are set by the owner or
                // a manager, so the desk gets a read-only page.
                'manage' => $viewer->can('manage-settings'),
            ],
            'formOptions' => [
                'billing_periods' => $this->options(self::BILLING_PERIODS),
                'commitment_types' => $this->options(self::COMMITMENT_TYPES),
                'contract_end_behaviours' => $this->options(self::CONTRACT_END_BEHAVIOURS),
                'renewal_collections' => $this->options(self::RENEWAL_COLLECTIONS),
                'audiences' => $this->options(self::AUDIENCES),
                'has_automatic_payment_provider' => $this->hasAutomaticPaymentProvider($gym),
                'linked_gyms' => $this->linkedGyms($gym),
            ],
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
        $gym = Gym::query()->findOrFail((int) $viewer->gym_id);
        $gymId = (int) $gym->id;
        $this->currency = strtoupper(trim((string) ($gym->currency ?: 'GBP')));
        $this->gymTakesAutomaticPayments = $gym->takesAutomaticPayments();

        $filters = $this->filters($query);
        $now = CarbonImmutable::now();

        $plans = MembershipPlan::query()
            ->where('gym_id', $gymId)
            ->orderBy('display_order')
            ->orderBy('id')
            ->get();

        $ids = $plans->pluck('id')->map(fn ($id) => (int) $id)->all();

        $counts = $this->membershipCounts($gymId, $ids);
        $income = $this->monthlyIncome($gymId, $ids, $plans);
        $trends = $this->memberTrends($gymId, $ids, $now);
        $retention = $this->retention($gymId, $ids, $now);

        $liveTotal = array_sum(array_map(fn (array $row) => $row['live'], $counts));

        // A plan kept in its old currency after the gym changed charges in
        // that one, and amounts in two currencies cannot be added up. So
        // totals, and each plan's share of them, are kept per currency.
        $planCurrencies = [];
        $incomeByCurrency = [];
        $liveByCurrency = [];
        foreach ($plans as $plan) {
            $currency = $this->planCurrency($plan);
            $planCurrencies[(int) $plan->id] = $currency;
            $incomeByCurrency[$currency] = ($incomeByCurrency[$currency] ?? 0.0) + (float) ($income[$plan->id] ?? 0.0);
            $liveByCurrency[$currency] = ($liveByCurrency[$currency] ?? 0) + (int) (($counts[$plan->id] ?? $this->emptyCounts())['live']);
        }

        $order = array_flip($ids);

        $rows = $plans
            ->map(fn (MembershipPlan $plan) => $this->planRow(
                $plan,
                $counts[$plan->id] ?? $this->emptyCounts(),
                (float) ($income[$plan->id] ?? 0.0),
                (float) ($incomeByCurrency[$planCurrencies[(int) $plan->id]] ?? 0.0),
                $trends[$plan->id] ?? [],
                $retention[$plan->id] ?? null,
                (int) ($order[$plan->id] ?? 0),
                count($ids)
            ))
            ->values();

        $visible = $this->sort($this->search($rows, $filters), $filters['sort']);

        return [
            'filters' => $filters,
            'options' => [
                'statuses' => $this->options(self::STATUSES),
                'billings' => $this->billingOptions($plans),
                'sorts' => $this->options(self::SORTS),
            ],
            'metrics' => $this->metrics($gymId, $plans, $liveTotal, $incomeByCurrency, $liveByCurrency, $now),
            'plans' => $visible->all(),
            'total' => $rows->count(),
            'showing' => $visible->count(),
            'breakdown' => $this->breakdown($rows),
            'top' => $this->topPlan($rows),
            'changes' => $this->changes($gymId, $plans, $planCurrencies),
        ];
    }

    // =====================================================================
    // Filters
    // =====================================================================

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, string>
     */
    private function filters(array $input): array
    {
        $status = strtolower(trim((string) ($input['status'] ?? '')));
        $billing = MembershipPlan::normalizeBillingPeriod((string) ($input['billing'] ?? '')) ?? '';
        $sort = strtolower(trim((string) ($input['sort'] ?? '')));

        return [
            'search' => trim((string) ($input['search'] ?? '')),
            'status' => isset(self::STATUSES[$status]) ? $status : '',
            'billing' => isset(self::BILLING_PERIODS[$billing]) ? $billing : '',
            'sort' => isset(self::SORTS[$sort]) ? $sort : 'order',
        ];
    }

    /**
     * Search and the two dropdowns run over the built rows: the set is one
     * gym's plans, so there is nothing to gain from a second round trip.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @param  array<string, string>  $filters
     * @return Collection<int, array<string, mixed>>
     */
    private function search(Collection $rows, array $filters): Collection
    {
        $term = mb_strtolower($filters['search']);

        return $rows->filter(function (array $row) use ($filters, $term) {
            if ($filters['status'] !== '' && $row['status']['key'] !== $filters['status']) {
                return false;
            }

            if ($filters['billing'] !== '' && $row['billing']['key'] !== $filters['billing']) {
                return false;
            }

            if ($term === '') {
                return true;
            }

            $haystack = mb_strtolower($row['name'].' '.($row['description'] ?? '').' '.$row['billing']['label']);

            return str_contains($haystack, $term);
        });
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return Collection<int, array<string, mixed>>
     */
    private function sort(Collection $rows, string $sort): Collection
    {
        return match ($sort) {
            'members' => $rows->sortByDesc(fn (array $r) => $r['members']['live'])->values(),
            'revenue' => $rows->sortByDesc(fn (array $r) => $r['income']['monthly'])->values(),
            'price' => $rows->sortBy(fn (array $r) => $r['price']['amount'])->values(),
            'price_desc' => $rows->sortByDesc(fn (array $r) => $r['price']['amount'])->values(),
            'name' => $rows->sortBy(fn (array $r) => mb_strtolower($r['name']))->values(),
            default => $rows->values(),
        };
    }

    /**
     * Only the periods this gym actually sells on, so the dropdown never offers
     * a filter that returns nothing.
     *
     * @param  EloquentCollection<int, MembershipPlan>  $plans
     * @return array<int, array{value: string, label: string}>
     */
    private function billingOptions(EloquentCollection $plans): array
    {
        $used = $plans
            ->map(fn (MembershipPlan $plan) => MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period))
            ->filter()
            ->unique()
            ->all();

        $options = [];
        foreach (self::BILLING_PERIODS as $value => $label) {
            if (in_array($value, $used, true)) {
                $options[] = ['value' => $value, 'label' => $label];
            }
        }

        return $options;
    }

    // =====================================================================
    // Plan rows
    // =====================================================================

    /**
     * Money on the row is in the plan's own currency. $currencyIncome is the
     * monthly income of every plan charging in that currency, which the
     * plan's share of income is worked out from.
     *
     * @param  array{live: int, active: int, paused: int, pending: int, cancelled: int}  $counts
     * @param  array<int, array{label: string, value: int}>  $trend
     * @return array<string, mixed>
     */
    private function planRow(
        MembershipPlan $plan,
        array $counts,
        float $monthlyIncome,
        float $currencyIncome,
        array $trend,
        ?array $retention,
        int $position,
        int $planTotal
    ): array {
        $billingKey = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period) ?? 'monthly';
        $interval = max(1, (int) ($plan->billing_interval ?? 1));
        $isOneOff = $billingKey === 'per_session';
        $joiningFee = (float) ($plan->joining_fee ?? 0);
        $maxMembers = $plan->max_members === null ? null : (int) $plan->max_members;
        $currency = $this->planCurrency($plan);

        $series = array_map(fn (array $point) => $point['value'], $trend);
        $first = $series === [] ? 0 : (int) $series[0];
        $last = $series === [] ? $counts['live'] : (int) end($series);

        return [
            'id' => (int) $plan->id,
            'name' => (string) $plan->name,
            'description' => $plan->description ? (string) $plan->description : null,
            'status' => [
                'key' => $plan->is_active ? 'active' : 'inactive',
                'label' => $plan->is_active ? 'Active' : 'Inactive',
            ],
            'sale' => $this->saleState($plan),
            'audience' => [
                'key' => $plan->audience,
                'label' => $plan->audienceLabel(),
            ],
            'is_featured' => (bool) $plan->is_featured,
            'is_visible' => (bool) $plan->is_visible,
            'price' => [
                'amount' => (float) $plan->price,
                'formatted' => $this->money((float) $plan->price, $currency),
                'cadence' => $this->cadence($billingKey, $interval),
            ],
            'billing' => [
                'key' => $billingKey,
                'label' => $this->billingLabel($billingKey, $interval),
            ],
            'joining_fee' => $joiningFee > 0 ? $this->money($joiningFee, $currency) : null,
            'commitment' => $this->commitment($plan),
            'stats' => [
                ['key' => 'members', 'label' => 'Members', 'value' => number_format($counts['live'])],
                ['key' => 'classes', 'label' => 'Classes', 'value' => $this->classStat($plan)],
                ['key' => 'access', 'label' => 'Access', 'value' => $plan->has_24_7_access ? '24/7' : 'Std'],
            ],
            'terms' => $this->terms($plan, $billingKey, $interval, $isOneOff, $joiningFee, $maxMembers),
            'perks' => $this->perks($plan),
            'members' => $counts,
            'income' => [
                'monthly' => round($monthlyIncome, 2),
                'formatted' => $isOneOff ? null : $this->money($monthlyIncome, $currency),
                'recurring' => ! $isOneOff,
                'currency' => $currency,
            ],
            'performance' => [
                'trend' => [
                    'points' => $trend,
                    'change' => $last - $first,
                ],
                'retention' => $retention,
                'share' => [
                    'value' => $currencyIncome > 0 ? (int) round(($monthlyIncome / $currencyIncome) * 100) : 0,
                    'formatted' => $this->money($monthlyIncome, $currency),
                ],
            ],
            'capacity' => $maxMembers && $maxMembers > 0
                ? [
                    'max' => $maxMembers,
                    'used' => $counts['live'],
                    'percent' => (int) min(100, round(($counts['live'] / $maxMembers) * 100)),
                ]
                : null,
            'urls' => [
                'update' => route('memberships.plans.update', $plan),
                'active' => route('memberships.plans.active', $plan),
                'duplicate' => route('memberships.plans.duplicate', $plan),
                'reorder' => route('memberships.plans.reorder', $plan),
                'members' => route('members.index', ['plan' => $plan->id]),
            ],
            'can_move_up' => $position > 0,
            'can_move_down' => $position < $planTotal - 1,
            'form' => $this->formValues($plan, $billingKey, $interval),
        ];
    }

    /**
     * The named rows down the left of each card. Every one reads a column on
     * the plan, so a gym that leaves a field blank sees "Unlimited" or "None"
     * rather than a made-up policy.
     *
     * @return array<int, array{label: string, value: string}>
     */
    private function terms(
        MembershipPlan $plan,
        string $billingKey,
        int $interval,
        bool $isOneOff,
        float $joiningFee,
        ?int $maxMembers
    ): array {
        $visitLimit = (int) ($plan->visit_limit_per_period ?? 0);
        $dailyCap = (int) ($plan->max_access_per_day ?? 0);

        $terms = [];

        // Only a plan sold to one gender says who it is for. Most gyms sell the
        // same plans to everyone, and a row saying so on every card is noise.
        if ($plan->isGendered()) {
            $terms[] = ['label' => 'Available to', 'value' => $plan->audienceLabel()];
        }

        $terms[] = ['label' => 'Access', 'value' => $plan->has_24_7_access ? '24/7 gym access' : 'Opening hours'];
        $terms[] = ['label' => 'Term', 'value' => $this->commitment($plan)['label']];
        $terms[] = ['label' => 'Joining fee', 'value' => $joiningFee > 0 ? $this->money($joiningFee, $this->planCurrency($plan)) : 'None'];
        $terms[] = ['label' => 'Billing', 'value' => $this->billingLabel($billingKey, $interval)];

        $terms[] = [
            'label' => 'Renewal',
            'value' => $isOneOff ? 'Does not renew' : ($plan->auto_renew ? 'Renews automatically' : 'Manual renewal'),
        ];

        $terms[] = [
            'label' => 'Visits',
            'value' => $visitLimit > 0
                ? $visitLimit.' per period'
                : ($dailyCap > 0 ? $dailyCap.' per day' : 'Unlimited'),
        ];

        if ($maxMembers && $maxMembers > 0) {
            $terms[] = ['label' => 'Places', 'value' => number_format($maxMembers).' max'];
        }

        return $terms;
    }

    /**
     * What the plan includes. The list is the plan's own feature highlights,
     * plus anything typed into the free-text features column.
     *
     * @return array<int, string>
     */
    private function perks(MembershipPlan $plan): array
    {
        $perks = $plan->feature_highlights;

        $extra = is_array($plan->features) ? $plan->features : [];
        foreach ($extra as $feature) {
            $feature = trim((string) $feature);
            if ($feature !== '') {
                $perks[] = $feature;
            }
        }

        if ($plan->is_visible) {
            $perks[] = 'Listed on your website';
        }

        return array_values(array_unique($perks));
    }

    /**
     * @return array{key: string, label: string}
     */
    private function commitment(MembershipPlan $plan): array
    {
        if ($plan->isOneOff()) {
            return ['key' => 'one_off', 'label' => 'Day Pass & Single Session'];
        }

        if ($plan->isContract()) {
            $months = $plan->effectiveMinimumContractMonths();

            return [
                'key' => 'contract',
                'label' => $plan->endsAfterContract()
                    ? $months.'-month contract, then ends'
                    : $months.'-month minimum, then monthly',
            ];
        }

        if ($plan->forcesPayAtGym()) {
            return ['key' => 'rolling', 'label' => 'Cancel anytime · paid at the gym'];
        }

        if ($plan->forcesAutomaticRenewal()) {
            return ['key' => 'rolling', 'label' => 'Cancel anytime · paid automatically'];
        }

        return ['key' => 'rolling', 'label' => 'Cancel anytime'];
    }

    private function classStat(MembershipPlan $plan): string
    {
        if (! $plan->has_class_access) {
            return 'No';
        }

        $limit = (int) ($plan->class_bookings_per_period ?? 0);

        return $limit > 0 ? (string) $limit : 'Yes';
    }

    private function billingLabel(string $billingKey, int $interval): string
    {
        if ($billingKey === 'per_session') {
            return 'One-off payment';
        }

        $single = self::BILLING_PERIODS[$billingKey] ?? ucfirst(str_replace('_', ' ', $billingKey));

        if ($interval <= 1) {
            return $single;
        }

        $unit = match ($billingKey) {
            'daily' => 'days',
            'weekly' => 'weeks',
            'monthly' => 'months',
            'quarterly' => 'quarters',
            'bi_annual' => 'half-years',
            'yearly' => 'years',
            default => 'periods',
        };

        return 'Every '.$interval.' '.$unit;
    }

    private function cadence(string $billingKey, int $interval): string
    {
        if ($billingKey === 'per_session') {
            return 'one-off';
        }

        $unit = match ($billingKey) {
            'daily' => 'day',
            'weekly' => 'week',
            'monthly' => 'month',
            'quarterly' => 'quarter',
            'bi_annual' => '6 months',
            'yearly' => 'year',
            default => str_replace('_', ' ', $billingKey),
        };

        return $interval > 1 ? $interval.' '.$unit.'s' : $unit;
    }

    /**
     * The plan as the edit dialog wants it: raw values, already normalised, so
     * the form does not have to guess what the database meant.
     *
     * @return array<string, mixed>
     */
    private function formValues(MembershipPlan $plan, string $billingKey, int $interval): array
    {
        return [
            'name' => (string) $plan->name,
            'description' => (string) ($plan->description ?? ''),
            'price' => (string) (float) $plan->price,
            'joining_fee' => (float) ($plan->joining_fee ?? 0) > 0 ? (string) (float) $plan->joining_fee : '',
            'billing_period' => $billingKey,
            'billing_interval' => (string) $interval,
            'duration_days' => $plan->duration_days ? (string) $plan->duration_days : '',
            'auto_renew' => (bool) $plan->auto_renew,
            'commitment_type' => $this->commitment($plan)['key'],
            'minimum_contract_months' => $plan->minimum_contract_months ? (string) $plan->minimum_contract_months : '',
            'contract_end_behaviour' => $plan->contract_end_behaviour,
            'renewal_collection' => $plan->renewal_collection,
            'audience' => $plan->audience,
            'allows_linked_gym_access' => (bool) $plan->allows_linked_gym_access,
            'linked_gym_access_gym_ids' => array_map('intval', $plan->linked_gym_access_gym_ids ?? []),
            'has_class_access' => (bool) $plan->has_class_access,
            'class_bookings_per_period' => $plan->class_bookings_per_period !== null
                ? (string) $plan->class_bookings_per_period
                : '',
            'visit_limit_per_period' => $plan->visit_limit_per_period !== null
                ? (string) $plan->visit_limit_per_period
                : '',
            'max_access_per_day' => $plan->max_access_per_day !== null ? (string) $plan->max_access_per_day : '',
            'has_epos_discount' => (bool) $plan->has_epos_discount,
            'epos_discount_percentage' => (float) ($plan->epos_discount_percentage ?? 0) > 0
                ? (string) (float) $plan->epos_discount_percentage
                : '',
            'has_24_7_access' => (bool) $plan->has_24_7_access,
            'is_featured' => (bool) $plan->is_featured,
            'is_active' => (bool) $plan->is_active,
            'is_visible' => (bool) $plan->is_visible,
        ];
    }

    // =====================================================================
    // Figures read from the memberships table
    // =====================================================================

    /**
     * Head counts per plan, split by what the membership is doing now.
     *
     * @param  array<int, int>  $planIds
     * @return array<int, array{live: int, active: int, paused: int, pending: int, cancelled: int}>
     */
    private function membershipCounts(int $gymId, array $planIds): array
    {
        if ($planIds === []) {
            return [];
        }

        $rows = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->groupBy('membership_plan_id', 'status')
            ->get([
                'membership_plan_id',
                'status',
                DB::raw('COUNT(*) as total'),
            ]);

        $counts = [];
        foreach ($planIds as $id) {
            $counts[$id] = $this->emptyCounts();
        }

        foreach ($rows as $row) {
            $planId = (int) $row->membership_plan_id;
            $status = (string) $row->status;
            $total = (int) $row->total;

            if (! isset($counts[$planId])) {
                continue;
            }

            if (in_array($status, self::LIVE_STATUSES, true)) {
                $counts[$planId]['live'] += $total;
            }

            match ($status) {
                Membership::STATUS_ACTIVE => $counts[$planId]['active'] += $total,
                Membership::STATUS_PAUSED => $counts[$planId]['paused'] += $total,
                Membership::STATUS_PENDING,
                Membership::STATUS_AWAITING_RECEPTION_PAYMENT => $counts[$planId]['pending'] += $total,
                Membership::STATUS_CANCELLED,
                Membership::STATUS_EXPIRED => $counts[$planId]['cancelled'] += $total,
                default => null,
            };
        }

        return $counts;
    }

    /**
     * What each plan brings in per month.
     *
     * A membership is billed at the price it was sold at, so the sum reads
     * price_paid where the membership carries one and falls back to the plan's
     * current price where it does not. One-off plans are left out: they are not
     * a recurring charge, so counting them as monthly income would overstate it.
     *
     * @param  array<int, int>  $planIds
     * @param  EloquentCollection<int, MembershipPlan>  $plans
     * @return array<int, float>
     */
    private function monthlyIncome(int $gymId, array $planIds, EloquentCollection $plans): array
    {
        $income = [];
        foreach ($planIds as $id) {
            $income[$id] = 0.0;
        }

        if ($planIds === []) {
            return $income;
        }

        $rows = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->whereIn('status', self::LIVE_STATUSES)
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->groupBy('memberships.membership_plan_id')
            ->get([
                'memberships.membership_plan_id',
                DB::raw('SUM(COALESCE(NULLIF(memberships.price_paid, 0), membership_plans.price)) as charged'),
            ]);

        $charged = [];
        foreach ($rows as $row) {
            $charged[(int) $row->membership_plan_id] = (float) $row->charged;
        }

        foreach ($plans as $plan) {
            $planId = (int) $plan->id;
            $months = $this->monthsPerCycle($plan);

            if ($months === null) {
                continue;
            }

            $income[$planId] = round(($charged[$planId] ?? 0.0) / $months, 2);
        }

        return $income;
    }

    /**
     * Months covered by one charge, or null for a plan that never recurs.
     */
    private function monthsPerCycle(MembershipPlan $plan): ?float
    {
        $period = MembershipPlan::normalizeBillingPeriod((string) $plan->billing_period) ?? 'monthly';

        if (! isset(self::PERIOD_MONTHS[$period])) {
            return null;
        }

        return self::PERIOD_MONTHS[$period] * max(1, (int) ($plan->billing_interval ?? 1));
    }

    /**
     * Members on each plan at the end of each of the last six months.
     *
     * @param  array<int, int>  $planIds
     * @return array<int, array<int, array{label: string, value: int}>>
     */
    private function memberTrends(int $gymId, array $planIds, CarbonImmutable $now): array
    {
        $trends = [];
        foreach ($planIds as $id) {
            $trends[$id] = [];
        }

        if ($planIds === []) {
            return $trends;
        }

        for ($offset = self::TREND_MONTHS - 1; $offset >= 0; $offset--) {
            // Stepped back from the 1st: on 31 Mar, "a month ago" counted
            // from the 31st is 3 Mar, so Feb went missing and Mar came twice.
            $month = $now->startOfMonth()->subMonthsNoOverflow($offset);
            $at = $offset === 0 ? $now : $month->endOfMonth();

            $rows = $this->liveAsOf($gymId, $planIds, $at)
                ->groupBy('membership_plan_id')
                ->get(['membership_plan_id', DB::raw('COUNT(*) as total')]);

            $byPlan = [];
            foreach ($rows as $row) {
                $byPlan[(int) $row->membership_plan_id] = (int) $row->total;
            }

            foreach ($planIds as $id) {
                $trends[$id][] = [
                    'label' => $month->format('M Y'),
                    'value' => $byPlan[$id] ?? 0,
                ];
            }
        }

        return $trends;
    }

    /**
     * How many members stay. Of everyone who joined a plan at least 90 days
     * ago, the share still on it today.
     *
     * @param  array<int, int>  $planIds
     * @return array<int, array{value: int, sample: int}|null>
     */
    private function retention(int $gymId, array $planIds, CarbonImmutable $now): array
    {
        $retention = [];
        foreach ($planIds as $id) {
            $retention[$id] = null;
        }

        if ($planIds === []) {
            return $retention;
        }

        $cutoff = $now->subDays(self::RETENTION_MIN_DAYS);

        $rows = Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->whereNotIn('status', self::UNSTARTED_STATUSES)
            ->whereDate('start_date', '<=', $cutoff->toDateString())
            ->groupBy('membership_plan_id')
            ->get([
                'membership_plan_id',
                DB::raw('COUNT(*) as joined'),
                DB::raw(
                    'SUM(CASE WHEN status IN ('
                    .$this->quotedList(self::LIVE_STATUSES)
                    .') THEN 1 ELSE 0 END) as stayed'
                ),
            ]);

        foreach ($rows as $row) {
            $planId = (int) $row->membership_plan_id;
            $joined = (int) $row->joined;

            if ($joined < 1 || ! array_key_exists($planId, $retention)) {
                continue;
            }

            $retention[$planId] = [
                'value' => (int) round(((int) $row->stayed / $joined) * 100),
                'sample' => $joined,
            ];
        }

        return $retention;
    }

    /**
     * Memberships that had started and had not ended by the given moment.
     *
     * @param  array<int, int>  $planIds
     * @return Builder<Membership>
     */
    private function liveAsOf(int $gymId, array $planIds, CarbonImmutable $at): Builder
    {
        return Membership::query()
            ->where('memberships.gym_id', $gymId)
            ->whereIn('membership_plan_id', $planIds)
            ->whereNotIn('status', self::UNSTARTED_STATUSES)
            ->whereDate('start_date', '<=', $at->toDateString())
            ->where(fn (Builder $q) => $q->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $at))
            ->where(fn (Builder $q) => $q->whereNull('expired_at')->orWhere('expired_at', '>', $at))
            ->where(fn (Builder $q) => $q->whereNull('end_date')->orWhereDate('end_date', '>=', $at->toDateString()));
    }

    // =====================================================================
    // Metric tiles, breakdown and change history
    // =====================================================================

    /**
     * @param  EloquentCollection<int, MembershipPlan>  $plans
     * @param  array<string, float>  $incomeByCurrency  monthly income of the plans charging in each currency
     * @param  array<string, int>  $liveByCurrency  members on the plans charging in each currency
     * @return array<int, array<string, mixed>>
     */
    private function metrics(
        int $gymId,
        EloquentCollection $plans,
        int $liveTotal,
        array $incomeByCurrency,
        array $liveByCurrency,
        CarbonImmutable $now
    ): array {
        $active = $plans->where('is_active', true)->count();
        $inactive = $plans->count() - $active;
        $ids = $plans->pluck('id')->map(fn ($id) => (int) $id)->all();

        $was = $ids === []
            ? 0
            : $this->liveAsOf($gymId, $ids, $now->subDays(self::COMPARE_DAYS))->count();

        $average = [];
        foreach ($liveByCurrency as $currency => $live) {
            if ($live > 0) {
                $average[$currency] = ($incomeByCurrency[$currency] ?? 0.0) / $live;
            }
        }

        return [
            [
                'key' => 'plans',
                'label' => 'Plans on sale',
                'value' => number_format($active),
                'foot' => $inactive > 0
                    ? $inactive.' inactive'
                    : ($active > 0 ? 'All plans active' : 'Nothing on sale yet'),
                'delta' => null,
            ],
            [
                'key' => 'members',
                'label' => 'Members on a plan',
                'value' => number_format($liveTotal),
                'foot' => 'Active and paused',
                'delta' => $this->delta($liveTotal, $was),
            ],
            [
                'key' => 'income',
                'label' => 'Monthly income',
                'value' => $this->moneyByCurrency($incomeByCurrency),
                'foot' => 'From recurring plans',
                'delta' => null,
            ],
            [
                'key' => 'average',
                'label' => 'Average per member',
                'value' => $this->moneyByCurrency($average, ', '),
                'foot' => 'Monthly income ÷ members',
                'delta' => null,
            ],
        ];
    }

    /**
     * @return array{value: string, direction: string, note: string}|null
     */
    private function delta(int $now, int $then): ?array
    {
        if ($then < 1) {
            return null;
        }

        $change = round((($now - $then) / $then) * 100, 1);

        return [
            'value' => ($change > 0 ? '+' : '').rtrim(rtrim(number_format($change, 1), '0'), '.').'%',
            'direction' => $change > 0 ? 'up' : ($change < 0 ? 'down' : 'flat'),
            'note' => 'vs '.self::COMPARE_DAYS.' days ago',
        ];
    }

    /**
     * The bar list at the foot of the page, by members and by income.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function breakdown(Collection $rows): array
    {
        $members = max(1, (int) $rows->sum(fn (array $r) => $r['members']['live']));

        // Per currency: a plan kept in its old currency is not added to the
        // others, and its bar is its share of the plans charging in the same.
        $income = [];
        foreach ($rows as $row) {
            $currency = (string) $row['income']['currency'];
            $income[$currency] = ($income[$currency] ?? 0.0) + (float) $row['income']['monthly'];
        }

        $bars = $rows->values()->map(function (array $row, int $index) use ($members, $income) {
            $currency = (string) $row['income']['currency'];

            return [
                'id' => $row['id'],
                'name' => $row['name'],
                'color' => self::BAR_COLORS[$index % count(self::BAR_COLORS)],
                'members' => [
                    'value' => $row['members']['live'],
                    'label' => number_format($row['members']['live']),
                    'percent' => (int) round(($row['members']['live'] / $members) * 100),
                ],
                'income' => [
                    'value' => $row['income']['monthly'],
                    'label' => $this->money((float) $row['income']['monthly'], $currency),
                    'percent' => (int) round(($row['income']['monthly'] / max(0.01, $income[$currency] ?? 0.0)) * 100),
                ],
            ];
        });

        return [
            'bars' => $bars->all(),
            'totals' => [
                'members' => number_format((int) $rows->sum(fn (array $r) => $r['members']['live'])),
                'income' => $this->moneyByCurrency($income),
            ],
        ];
    }

    /**
     * The plan carrying the most members. Ties go to the higher monthly income.
     *
     * @param  Collection<int, array<string, mixed>>  $rows
     * @return array<string, mixed>|null
     */
    private function topPlan(Collection $rows): ?array
    {
        $best = $rows
            ->filter(fn (array $row) => $row['members']['live'] > 0)
            ->sortByDesc(fn (array $row) => [$row['members']['live'], $row['income']['monthly']])
            ->first();

        if (! $best) {
            return null;
        }

        return [
            'id' => $best['id'],
            'name' => $best['name'],
            'members' => $best['members']['live'],
            'members_label' => number_format($best['members']['live']).' '
                .($best['members']['live'] === 1 ? 'member' : 'members'),
            'income' => $this->money((float) $best['income']['monthly'], (string) $best['income']['currency']),
            'retention' => $best['performance']['retention'],
            'share' => $best['performance']['share']['value'],
            'url' => $best['urls']['members'],
        ];
    }

    /**
     * What changed on these plans and who changed it, straight from the audit
     * log. Only edits made after this page started writing audit entries show
     * up here, so a long-standing gym can still see an empty list.
     *
     * Prices in the history are shown in the plan's currency.
     *
     * @param  EloquentCollection<int, MembershipPlan>  $plans
     * @param  array<int, string>  $planCurrencies  by plan id
     * @return array<int, array<string, mixed>>
     */
    private function changes(int $gymId, EloquentCollection $plans, array $planCurrencies = []): array
    {
        $names = $plans->pluck('name', 'id')->all();

        if ($names === []) {
            return [];
        }

        $logs = AuditLog::query()
            ->where('gym_id', $gymId)
            ->where('auditable_type', MembershipPlan::class)
            ->whereIn('auditable_id', array_keys($names))
            ->with('user:id,first_name,last_name')
            ->latest('created_at')
            ->limit(self::CHANGE_LIMIT * 2)
            ->get();

        $entries = [];

        foreach ($logs as $log) {
            $lines = $this->changeLines($log, $planCurrencies[(int) $log->auditable_id] ?? null);

            if ($log->event === AuditLog::EVENT_UPDATED && $lines === []) {
                continue;
            }

            $actor = trim((string) ($log->user?->first_name.' '.$log->user?->last_name));

            $entries[] = [
                'id' => (int) $log->id,
                'plan_id' => (int) $log->auditable_id,
                'plan_name' => (string) ($names[$log->auditable_id] ?? 'Deleted plan'),
                'event' => (string) $log->event,
                'headline' => $log->event === AuditLog::EVENT_CREATED
                    ? 'Plan created'
                    : ($log->notes ?: $this->headline($lines)),
                'lines' => $lines,
                'actor' => $actor !== '' ? $actor : 'System',
                'initials' => $this->initials($actor),
                'when' => $log->created_at?->diffForHumans() ?? '',
                'when_iso' => $log->created_at?->toIso8601String(),
            ];

            if (count($entries) >= self::CHANGE_LIMIT) {
                break;
            }
        }

        return $entries;
    }

    /**
     * @return array<int, string>
     */
    private function changeLines(AuditLog $log, ?string $currency = null): array
    {
        if ($log->event === AuditLog::EVENT_CREATED) {
            return [];
        }

        $lines = [];

        foreach ($log->changes as $field => $change) {
            if (! isset(self::CHANGE_LABELS[$field])) {
                continue;
            }

            $from = $this->changeValue($field, $change['old'], $currency);
            $to = $this->changeValue($field, $change['new'], $currency);

            if ($from === $to) {
                continue;
            }

            $lines[] = self::CHANGE_LABELS[$field].' '.$from.' → '.$to;
        }

        return $lines;
    }

    /**
     * @param  string|null  $currency  the plan's; null for the gym's
     */
    private function changeValue(string $field, mixed $value, ?string $currency = null): string
    {
        if ($field === 'is_active') {
            return $this->truthy($value) ? 'Active' : 'Inactive';
        }

        if (in_array($field, self::BOOLEAN_FIELDS, true)) {
            return $this->truthy($value) ? 'Yes' : 'No';
        }

        // Ahead of the blank check: a plan with no audience recorded is sold to
        // anyone, so the history says "Anyone" rather than "None".
        if ($field === 'audience') {
            return self::AUDIENCES[MembershipPlan::normalizeAudience((string) $value)] ?? (string) $value;
        }

        if ($value === null || $value === '') {
            return in_array($field, self::MONEY_FIELDS, true) ? $this->money(0, $currency) : 'None';
        }

        if (in_array($field, self::MONEY_FIELDS, true)) {
            return $this->money((float) $value, $currency);
        }

        if ($field === 'billing_period') {
            $key = MembershipPlan::normalizeBillingPeriod((string) $value) ?? (string) $value;

            return self::BILLING_PERIODS[$key] ?? (string) $value;
        }

        if ($field === 'commitment_type') {
            $key = MembershipPlan::normalizeCommitmentType((string) $value);

            return match ($key) {
                MembershipPlan::COMMITMENT_CONTRACT => 'Contract',
                MembershipPlan::COMMITMENT_ONE_OFF => 'Day Pass & Single Session',
                default => 'Rolling',
            };
        }

        if ($field === 'contract_end_behaviour') {
            return self::CONTRACT_END_BEHAVIOURS[MembershipPlan::normalizeContractEndBehaviour((string) $value)] ?? (string) $value;
        }

        if ($field === 'renewal_collection') {
            return self::RENEWAL_COLLECTIONS[MembershipPlan::normalizeRenewalCollection((string) $value)] ?? (string) $value;
        }

        if ($field === 'display_order') {
            return '#'.((int) $value + 1);
        }

        return (string) $value;
    }

    /**
     * @param  array<int, string>  $lines
     */
    private function headline(array $lines): string
    {
        if ($lines === []) {
            return 'Plan updated';
        }

        if (count($lines) === 1) {
            return $lines[0];
        }

        return count($lines).' fields changed';
    }

    private function truthy(mixed $value): bool
    {
        return filter_var($value, FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE) ?? (bool) $value;
    }

    // =====================================================================
    // Small helpers
    // =====================================================================

    /**
     * @return array{live: int, active: int, paused: int, pending: int, cancelled: int}
     */
    private function emptyCounts(): array
    {
        return ['live' => 0, 'active' => 0, 'paused' => 0, 'pending' => 0, 'cancelled' => 0];
    }

    /**
     * @param  array<string, string>  $map
     * @return array<int, array{value: string, label: string}>
     */
    private function options(array $map): array
    {
        $options = [];

        foreach ($map as $value => $label) {
            $options[] = ['value' => (string) $value, 'label' => $label];
        }

        return $options;
    }

    /**
     * Whether the gym can take money without the member present (a connected
     * Stripe or GoCardless account). Contract plans need one to be sold.
     */
    private function hasAutomaticPaymentProvider(Gym $gym): bool
    {
        return $gym->takesAutomaticPayments();
    }

    /**
     * Whether the gym can sell this plan, and if not, why: a contract or
     * "always automatic" plan at a gym with neither Stripe nor GoCardless
     * connected stays on the board but is kept off every sale list.
     *
     * @return array{blocked: bool, label: ?string, reason: ?string}
     */
    private function saleState(MembershipPlan $plan): array
    {
        if ($this->gymTakesAutomaticPayments || ! $plan->needsAutomaticPayments()) {
            return ['blocked' => false, 'label' => null, 'reason' => null];
        }

        return [
            'blocked' => true,
            'label' => 'Needs card or Direct Debit',
            'reason' => 'Not for sale until Stripe or GoCardless is connected in Settings > Integrations.',
        ];
    }

    /**
     * @return array<int, array{id: int, name: string}>
     */
    private function linkedGyms(Gym $gym): array
    {
        if (! $gym->gymNetwork) {
            return [];
        }

        $gyms = $gym->gymNetwork->gyms()->orderBy('name')->get(['id', 'name']);

        if ($gyms->count() < 2) {
            return [];
        }

        return $gyms
            ->map(fn (Gym $linked) => ['id' => (int) $linked->id, 'name' => (string) $linked->name])
            ->all();
    }

    /**
     * @param  array<int, string>  $values
     */
    private function quotedList(array $values): string
    {
        return implode(', ', array_map(fn (string $value) => "'".addslashes($value)."'", $values));
    }

    /**
     * @param  string|null  $currency  null for the gym's currency
     */
    private function money(float $amount, ?string $currency = null): string
    {
        return $this->symbol($currency).number_format($amount, 2);
    }

    /**
     * Amounts in several currencies, never added together: "€40.00 + £300.00".
     * The gym's own comes first, and is left out only when it is nothing and
     * another currency has something; other currencies show only when they
     * have something. With nothing anywhere, it is the gym's own at 0.00.
     *
     * @param  array<string, float>  $amounts  by currency
     */
    private function moneyByCurrency(array $amounts, string $separator = ' + '): string
    {
        $own = (float) ($amounts[$this->currency] ?? 0.0);

        $others = [];
        foreach ($amounts as $currency => $amount) {
            if ((string) $currency !== $this->currency && round((float) $amount, 2) != 0.0) {
                $others[(string) $currency] = (float) $amount;
            }
        }
        ksort($others);

        $shown = round($own, 2) != 0.0 || $others === [] ? [$this->currency => $own] : [];
        $shown += $others;

        return implode($separator, array_map(
            fn (string $currency, float $amount): string => $this->money($amount, $currency),
            array_keys($shown),
            array_values($shown),
        ));
    }

    /**
     * @param  string|null  $currency  null for the gym's currency
     */
    private function symbol(?string $currency = null): string
    {
        $currency ??= $this->currency;

        return match ($currency) {
            'GBP' => '£',
            'EUR' => '€',
            'USD' => '$',
            default => $currency.' ',
        };
    }

    /**
     * The currency members on this plan are charged in. Usually the gym's,
     * but a plan the gym was still collecting on when it changed currency
     * keeps its old one until it is moved by hand, so its price is shown in
     * that.
     */
    private function planCurrency(MembershipPlan $plan): string
    {
        return MembershipPlanCurrencySync::normalise($plan->currency) ?? 'GBP';
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $parts = array_values(array_filter($parts));

        if ($parts === []) {
            return '—';
        }

        $first = mb_substr($parts[0], 0, 1);
        $last = count($parts) > 1 ? mb_substr((string) end($parts), 0, 1) : '';

        return mb_strtoupper($first.$last);
    }
}
