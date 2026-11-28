<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymReportExport;
use App\Models\GymReportSchedule;
use App\Models\Payment;
use App\Models\Transaction;
use App\Models\User;
use App\Services\Reports\RefundsGivenBack;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * Everything the React revenue report page (/reports/revenue) needs, in one
 * JSON blob. Rebuilt by /reports/revenue/data whenever the date range or
 * filters change, so every widget stays computed from live rows.
 *
 * Revenue uses the same two sources as the reports overview and the
 * dashboard tiles: standalone payments (no linked POS transaction) plus
 * completed POS transactions. Gross is the collected amount on the day it
 * was taken; refunds are counted on the day they were given back.
 *
 * The report shows one currency at a time. A gym that changed its currency
 * keeps its older payments in the old one, and plans left on the old
 * currency keep collecting in it. Adding those to the new currency counted
 * 40 pounds as 40 euros, so money in another currency is only shown when
 * the owner picks that currency.
 */
class RevenueReportPayload
{
    /** Statuses that mean the money was collected at some point. */
    private const COLLECTED_STATUSES = ['succeeded', 'completed', 'refunded'];

    /**
     * What one payment leg of a till sale paid towards the goods. A leg's
     * amount includes any tip on it, and the sale's total does not, so a tip
     * on the card leg must not shift the split between cash and card.
     */
    private const LEG_GOODS_SQL = "GREATEST(payments.amount - COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(payments.metadata, '$.tip_amount')) AS DECIMAL(12,2)), 0), 0)";

    /** Statuses that mean money is still owed. */
    private const OWED_STATUSES = ['pending', 'failed'];

    private const CATEGORIES = ['memberships', 'classes', 'shop', 'other'];

    /** transaction_items.item_type => category bucket */
    private const ITEM_CATEGORY = [
        'membership' => 'memberships',
        'class' => 'classes',
        'product' => 'shop',
        'custom' => 'other',
    ];

    private string $currency = 'GBP';

    /**
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function build(Gym $gym, array $query = []): array
    {
        $gymId = (int) $gym->id;
        $filters = $this->normalizeFilters($gymId, $query);

        // Every figure below is in this one currency, so the symbol follows it.
        $this->currency = $filters['currency'];

        $current = $this->windowStats($gymId, $filters, $filters['fromDate'], $filters['toDate']);
        $previous = $this->windowStats($gymId, $filters, $filters['prevFromDate'], $filters['prevToDate']);

        return [
            'meta' => [
                'title' => 'Revenue Report',
                'subtitle' => 'Track revenue, payments, refunds and sales performance across your gym.',
                'gym_name' => (string) $gym->name,
                'currency' => $this->currency,
                'currency_symbol' => $this->symbol(),
                'generated_at' => now()->toIso8601String(),
                'generated_label' => 'Data as of '.now()->format('M j, Y, g:i A'),
            ],
            'csrf' => csrf_token(),
            'routes' => [
                'data' => route('reports.revenue.data'),
                'export_csv' => route('reports.export', ['type' => 'revenue', 'format' => 'csv']),
                'export_pdf' => route('reports.export', ['type' => 'revenue', 'format' => 'pdf']),
                'schedules_store' => route('reports.schedules.store'),
                'payments_index' => route('payments.index'),
                'reports_index' => route('reports.index'),
            ],
            'filters' => $this->filtersPayload($gymId, $filters),
            'kpis' => $this->kpis($gymId, $filters, $current, $previous),
            'trend' => ['points' => $current['days']],
            'method_breakdown' => $this->breakdownPayload($current['methods'], fn ($key) => $this->methodLabel($key)),
            'category_breakdown' => $this->breakdownPayload($current['categories'], fn ($key) => $this->categoryLabel($key)),
            'source_breakdown' => $this->breakdownPayload($current['sources'], fn ($key) => $this->sourceLabel($key)),
            'insights' => $this->insights($current, $previous),
            'stats' => $this->stats($current),
            'breakdown_rows' => $this->breakdownRows($current),
            'activity' => $this->activity($gymId),
            'schedule_form' => $this->scheduleForm($gym),
        ];
    }

    /**
     * Resolve raw query params into a validated set of dates and filters.
     *
     * @param  array<string, mixed>  $query
     * @return array<string, mixed>
     */
    public function normalizeFilters(int $gymId, array $query): array
    {
        // A filter sent as an array (?method[]=x) is treated as not sent.
        // Casting one to a string answered with a 500.
        $query = array_filter($query, 'is_scalar');

        $preset = in_array($query['preset'] ?? null, ['today', '7d', '30d', 'month', 'custom'], true)
            ? $query['preset']
            : 'month';

        $from = null;
        $to = null;

        if ($preset === 'custom') {
            try {
                $from = isset($query['from']) ? Carbon::parse((string) $query['from'])->startOfDay() : null;
                $to = isset($query['to']) ? Carbon::parse((string) $query['to'])->endOfDay() : null;
            } catch (\Throwable) {
                $from = null;
                $to = null;
            }
        }

        if (!$from || !$to || $from->gt($to)) {
            [$from, $to] = match ($preset === 'custom' ? 'month' : $preset) {
                'today' => [today()->startOfDay(), today()->endOfDay()],
                '7d' => [today()->subDays(6)->startOfDay(), today()->endOfDay()],
                '30d' => [today()->subDays(29)->startOfDay(), today()->endOfDay()],
                default => [now()->startOfMonth(), today()->endOfDay()],
            };
            if ($preset === 'custom') {
                $preset = 'month';
            }
        }

        // Guard against ranges long enough to produce absurd point counts.
        if ($from->diffInDays($to) > 366) {
            $from = $to->copy()->subDays(366)->startOfDay();
        }

        $days = (int) $from->diffInDays($to) + 1;
        $prevTo = $from->copy()->subDay()->endOfDay();
        $prevFrom = $prevTo->copy()->subDays($days - 1)->startOfDay();

        $method = trim((string) ($query['method'] ?? ''));
        if ($method !== '' && $method !== 'not_recorded') {
            $exists = Payment::forGym($gymId)->where('payment_method', $method)->exists();
            $method = $exists ? $method : '';
        }

        $category = in_array($query['category'] ?? null, self::CATEGORIES, true)
            ? $query['category']
            : null;

        // scope is either "location:<name>" or "staff:<user id>".
        $scope = trim((string) ($query['scope'] ?? ''));
        $location = null;
        $staffId = null;
        if (str_starts_with($scope, 'location:')) {
            $location = mb_substr(substr($scope, strlen('location:')), 0, 120);
            $location = $location === '' ? null : $location;
        } elseif (str_starts_with($scope, 'staff:') && is_numeric(substr($scope, strlen('staff:')))) {
            $staffId = (int) substr($scope, strlen('staff:'));
            $exists = User::where('gym_id', $gymId)
                ->where('role', '!=', 'member')
                ->whereKey($staffId)
                ->exists();
            $staffId = $exists ? $staffId : null;
        }

        // The gym's own currency unless the owner picked another one the gym
        // has actually taken money in.
        $currencies = $this->currenciesInUse($gymId);
        $currency = strtoupper(trim((string) ($query['currency'] ?? '')));
        if (! in_array($currency, $currencies, true)) {
            $currency = $currencies[0];
        }

        return [
            'preset' => $preset,
            'fromDate' => $from,
            'toDate' => $to,
            'prevFromDate' => $prevFrom,
            'prevToDate' => $prevTo,
            'method' => $method === '' ? null : $method,
            'category' => $category,
            'location' => $location,
            'staffId' => $staffId,
            'currency' => $currency,
            'currencies' => $currencies,
        ];
    }

    /**
     * The gym's own currency first, then any other currency it has payments
     * or till sales in.
     *
     * @return list<string>
     */
    public function currenciesInUse(int $gymId): array
    {
        $own = strtoupper(trim((string) (Gym::query()->whereKey($gymId)->value('currency') ?: 'GBP')));

        $others = Payment::forGym($gymId)
            ->selectRaw('DISTINCT UPPER(TRIM(currency)) as agg_currency')
            ->pluck('agg_currency')
            ->merge(
                Transaction::forGym($gymId)
                    ->selectRaw('DISTINCT UPPER(TRIM(currency)) as agg_currency')
                    ->pluck('agg_currency')
            )
            ->map(fn ($value) => (string) $value)
            ->filter(fn (string $value) => $value !== '' && $value !== $own)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return [$own, ...$others];
    }

    /**
     * Keep only rows in the report's currency. Filters without a currency
     * (a scheduled email's CSV) keep every row, and the CSV names the
     * currency on each line.
     *
     * @param  array<string, mixed>  $filters
     */
    private function applyCurrency(Builder $query, string $column, array $filters): void
    {
        $currency = $filters['currency'] ?? null;
        if ($currency === null) {
            return;
        }

        $query->whereRaw("UPPER(TRIM({$column})) = ?", [$currency]);
    }

    /**
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function filtersPayload(int $gymId, array $filters): array
    {
        $methods = Payment::forGym($gymId)
            ->whereNotNull('payment_method')
            ->distinct()
            ->pluck('payment_method')
            ->map(fn ($value) => (string) $value)
            ->filter()
            ->sort()
            ->values()
            ->map(fn (string $method) => ['value' => $method, 'label' => $this->methodLabel($method)])
            ->all();

        // POS sales with no payment row have no recorded method; offer the
        // bucket only when such rows exist.
        $hasUnrecorded = Transaction::forGym($gymId)
            ->completed()
            ->whereDoesntHave('payments', fn ($q) => $this->onlySaleLegs($q))
            ->exists();
        if ($hasUnrecorded) {
            $methods[] = ['value' => 'not_recorded', 'label' => 'Not recorded'];
        }

        $locations = Transaction::forGym($gymId)
            ->whereNotNull('location')
            ->where('location', '!=', '')
            ->distinct()
            ->pluck('location')
            ->map(fn ($value) => trim((string) $value))
            ->filter()
            ->unique()
            ->sort()
            ->values()
            ->all();

        $staff = User::where('gym_id', $gymId)
            ->where('role', '!=', 'member')
            ->orderBy('first_name')
            ->orderBy('last_name')
            ->get(['id', 'first_name', 'last_name'])
            ->map(fn (User $user) => [
                'id' => $user->id,
                'name' => trim($user->first_name.' '.$user->last_name),
            ])
            ->values()
            ->all();

        $scope = 'all';
        if ($filters['location'] !== null) {
            $scope = 'location:'.$filters['location'];
        } elseif ($filters['staffId'] !== null) {
            $scope = 'staff:'.$filters['staffId'];
        }

        return [
            'preset' => $filters['preset'],
            'from' => $filters['fromDate']->toDateString(),
            'to' => $filters['toDate']->toDateString(),
            'method' => $filters['method'],
            'category' => $filters['category'],
            'scope' => $scope,
            'currency' => $filters['currency'],
            'range_label' => $this->rangeLabel($filters['fromDate'], $filters['toDate']),
            'compare_label' => 'vs '.$this->rangeLabel($filters['prevFromDate'], $filters['prevToDate']),
            'options' => [
                // The page offers a currency picker only when there is more
                // than one to pick from.
                'currencies' => array_map(
                    fn (string $currency) => ['value' => $currency, 'label' => $currency],
                    $filters['currencies']
                ),
                'methods' => $methods,
                'categories' => array_map(
                    fn (string $category) => ['value' => $category, 'label' => $this->categoryLabel($category)],
                    self::CATEGORIES
                ),
                'locations' => $locations,
                'staff' => $staff,
            ],
        ];
    }

    private function rangeLabel(Carbon $from, Carbon $to): string
    {
        if ($from->isSameDay($to)) {
            return $from->format('M j, Y');
        }

        if ($from->year === $to->year) {
            $left = $from->format('M j');
            $right = $from->month === $to->month ? $to->format('j, Y') : $to->format('M j, Y');

            return $left.' – '.$right;
        }

        return $from->format('M j, Y').' – '.$to->format('M j, Y');
    }

    // ------------------------------------------------------------------
    //  Filtered base queries
    //  Public so the CSV export (GymReportCsv) lists exactly the rows the
    //  page counts, with the same filters applied.
    // ------------------------------------------------------------------

    /**
     * Standalone payments (money collected outside a POS transaction),
     * honouring every active filter. Location filters exclude these rows
     * entirely — a location is only recorded on POS transactions.
     *
     * @param  array<string, mixed>  $filters
     */
    public function paymentsBase(int $gymId, array $filters): Builder
    {
        $query = Payment::forGym($gymId)
            ->whereNull('transaction_id')
            ->whereIn('status', self::COLLECTED_STATUSES)
            // A staff refund also writes a negative "refunded" ledger row for
            // the money given back. It is not a sale: RefundsGivenBack takes
            // it off on its own day, so counting it here too would subtract
            // every refund twice. Only that ledger writes negative amounts.
            ->where('amount', '>=', 0);

        $this->applyCurrency($query, 'payments.currency', $filters);

        if ($filters['location'] !== null) {
            $query->whereRaw('1 = 0');
        }
        if ($filters['staffId'] !== null) {
            $query->where('processed_by', $filters['staffId']);
        }
        if ($filters['method'] !== null) {
            // Standalone payments always carry a method, so "not recorded"
            // matches none of them.
            $filters['method'] === 'not_recorded'
                ? $query->whereRaw('1 = 0')
                : $query->where('payment_method', $filters['method']);
        }
        if ($filters['category'] !== null) {
            $this->applyPaymentCategory($query, $filters['category']);
        }

        return $query;
    }

    /**
     * A standalone payment is membership revenue when it is tied to a
     * membership or collected as a recurring charge; anything else is
     * "other". Classes and shop revenue only arrive through POS sales.
     */
    private function applyPaymentCategory(Builder $query, string $category): void
    {
        match ($category) {
            'memberships' => $query->where(function ($q) {
                $q->whereNotNull('membership_id')->orWhere('payment_type', 'recurring');
            }),
            'other' => $query->whereNull('membership_id')->where(function ($q) {
                $q->whereNull('payment_type')->orWhere('payment_type', '!=', 'recurring');
            }),
            default => $query->whereRaw('1 = 0'),
        };
    }

    /**
     * Paid POS transactions honouring every active filter. A refunded sale
     * stays in: its refund comes off in windowStats, on the day it was given. The
     * category filter keeps transactions that contain at least one line
     * item of that category. With a payment method filter, a sale split
     * across methods is in, but only the part paid that way counts: sum
     * saleAmountSql(), not total_amount.
     *
     * @param  array<string, mixed>  $filters
     */
    public function transactionsBase(int $gymId, array $filters): Builder
    {
        $query = Transaction::forGym($gymId)->whereIn('transactions.status', Transaction::COLLECTED_STATUSES);

        $this->applyCurrency($query, 'transactions.currency', $filters);

        if ($filters['location'] !== null) {
            $query->where('location', $filters['location']);
        }
        if ($filters['staffId'] !== null) {
            $query->where('staff_id', $filters['staffId']);
        }
        if ($filters['method'] !== null) {
            $method = $filters['method'];
            $method === 'not_recorded'
                ? $query->whereDoesntHave('payments', fn ($q) => $this->onlySaleLegs($q))
                : $query->whereHas('payments', fn ($q) => $this->onlySaleLegs($q)->where('payments.payment_method', $method));
        }
        if ($filters['category'] !== null) {
            $itemTypes = array_keys(self::ITEM_CATEGORY, $filters['category'], true);
            $query->whereHas('items', fn ($q) => $q->whereIn('item_type', $itemTypes));
        }

        return $query;
    }

    /**
     * The payment rows that paid for a till sale: money taken, one row per
     * leg of a split payment. A refund's negative ledger row and a card
     * attempt that failed are not legs.
     */
    private function onlySaleLegs(Builder $query): Builder
    {
        return $query
            ->whereIn('payments.status', self::COLLECTED_STATUSES)
            ->where('payments.amount', '>', 0);
    }

    /**
     * SQL for what a till sale in transactionsBase() counts for. That is its
     * whole total, except under a payment method filter: a 60.00 sale paid
     * 20.00 cash and 40.00 card counts 20.00 under cash and 40.00 under card.
     * Before, it counted 60.00 under both.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: list<mixed>}
     */
    public function saleAmountSql(array $filters): array
    {
        [$share, $bindings] = $this->saleShareSql($filters);

        return $share === '1'
            ? ['transactions.total_amount', []]
            : ["transactions.total_amount * {$share}", $bindings];
    }

    /**
     * SQL for the share of a till sale that counts: 1, or under a payment
     * method filter the share that method paid.
     *
     * @param  array<string, mixed>  $filters
     * @return array{0: string, 1: list<mixed>}
     */
    private function saleShareSql(array $filters): array
    {
        $method = $filters['method'] ?? null;
        if ($method === null || $method === 'not_recorded') {
            return ['1', []];
        }

        $legs = fn (string $sum): string => "SELECT SUM({$sum}) FROM payments"
            .' WHERE payments.transaction_id = transactions.id'
            ." AND payments.status IN ('".implode("', '", self::COLLECTED_STATUSES)."')"
            .' AND payments.amount > 0';

        // Split by what each leg paid towards the goods, or by the amounts
        // paid when the legs were all tip, as saleAmountsByMethod() does.
        $share = 'COALESCE('
            .'('.$legs(self::LEG_GOODS_SQL).' AND payments.payment_method = ?) / NULLIF(('.$legs(self::LEG_GOODS_SQL).'), 0), '
            .'('.$legs('payments.amount').' AND payments.payment_method = ?) / NULLIF(('.$legs('payments.amount').'), 0), '
            .'1)';

        return [$share, [$method, $method]];
    }

    /**
     * How much of one till sale each payment method paid, from the sale's
     * loaded payments, in the same way saleAmountSql() splits it. A sale with
     * no payment legs is all "not recorded" (key ''). The shares add up to
     * the sale's total to the penny.
     *
     * @return array<string, float>
     */
    public function saleAmountsByMethod(Transaction $transaction): array
    {
        $total = round((float) $transaction->total_amount, 2);

        $goods = [];
        $paid = [];
        foreach ($transaction->payments as $payment) {
            if (! in_array((string) $payment->status, self::COLLECTED_STATUSES, true) || (float) $payment->amount <= 0) {
                continue;
            }

            $method = (string) $payment->payment_method;
            $tip = (float) data_get($payment->metadata, 'tip_amount', 0);
            $goods[$method] = ($goods[$method] ?? 0.0) + max(0.0, (float) $payment->amount - $tip);
            $paid[$method] = ($paid[$method] ?? 0.0) + (float) $payment->amount;
        }

        if ($goods === []) {
            return ['' => $total];
        }

        // Tip-only legs would leave nothing to split by, so fall back to the
        // amounts paid.
        $weights = array_sum($goods) > 0 ? $goods : $paid;
        $weightSum = array_sum($weights);

        $amounts = [];
        $left = $total;
        $methods = array_keys($weights);
        foreach ($methods as $index => $method) {
            // The last method takes what is left, so rounding never gains or
            // loses a penny against the sale's total.
            $amount = $index === count($methods) - 1
                ? $left
                : round($total * $weights[$method] / $weightSum, 2);
            $amounts[$method] = round($amount, 2);
            $left = round($left - $amount, 2);
        }

        return $amounts;
    }

    /**
     * The payments whose refunds count, standalone or POS-linked, honouring
     * the filters. RefundsGivenBack reads each refund on them from its own
     * ledger row, so two refunds on one payment keep their own days.
     *
     * @param  array<string, mixed>  $filters
     */
    public function refundedPaymentsBase(int $gymId, array $filters): Builder
    {
        $query = Payment::forGym($gymId);

        $this->applyCurrency($query, 'payments.currency', $filters);

        if ($filters['method'] !== null) {
            $filters['method'] === 'not_recorded'
                ? $query->whereRaw('1 = 0')
                : $query->where('payment_method', $filters['method']);
        }
        if ($filters['location'] !== null) {
            $location = $filters['location'];
            $query->whereHas('transaction', fn ($q) => $q->where('location', $location));
        }
        if ($filters['staffId'] !== null) {
            $staffId = $filters['staffId'];
            $query->where(function ($q) use ($staffId) {
                $q->where('processed_by', $staffId)
                    ->orWhereHas('transaction', fn ($t) => $t->where('staff_id', $staffId));
            });
        }
        if ($filters['category'] !== null) {
            $category = $filters['category'];
            $itemTypes = array_keys(self::ITEM_CATEGORY, $category, true);
            // A refund comes off the category its payment was counted in.
            // Payments outside the till sort the way paymentsBase() sorts
            // them. Only memberships were matched before, so a refunded
            // "other" payment stayed in the "Other" total at full value.
            $query->where(function ($q) use ($category, $itemTypes) {
                $q->where(function ($standalone) use ($category) {
                    $standalone->whereNull('payments.transaction_id');
                    $this->applyPaymentCategory($standalone, $category);
                })->orWhereHas('transaction.items', fn ($t) => $t->whereIn('item_type', $itemTypes));
            });
        }

        return $query;
    }

    // ------------------------------------------------------------------
    //  Window aggregates
    // ------------------------------------------------------------------

    /**
     * Every aggregate the page needs for one date window: daily series,
     * method / category / source totals and the hourly profile.
     *
     * SQL aggregate aliases use an agg_ prefix throughout because Eloquent
     * pluck() applies model accessors to bare column names ("total" would
     * hit Transaction::getTotalAttribute and come back zeroed).
     *
     * @param  array<string, mixed>  $filters
     * @return array<string, mixed>
     */
    private function windowStats(int $gymId, array $filters, Carbon $from, Carbon $to): array
    {
        $payWindow = fn () => $this->paymentsBase($gymId, $filters)
            ->whereRaw('COALESCE(processed_at, payments.created_at) BETWEEN ? AND ?', [$from, $to]);
        $txWindow = fn () => $this->transactionsBase($gymId, $filters)
            ->whereRaw('COALESCE(completed_at, transactions.created_at) BETWEEN ? AND ?', [$from, $to]);
        // What each sale counts for: its total, or under a payment method
        // filter the part of it paid that way.
        [$saleAmount, $saleBindings] = $this->saleAmountSql($filters);

        // --- Daily gross + counts -----------------------------------------
        // Standalone payments are grouped by day AND category in one query,
        // so the table's membership column matches the donut exactly.
        $payDailyRows = $payWindow()
            ->selectRaw("DATE(COALESCE(processed_at, payments.created_at)) as agg_day, CASE WHEN membership_id IS NOT NULL OR payment_type = 'recurring' THEN 'memberships' ELSE 'other' END as agg_cat, SUM(amount) as agg_total, COUNT(*) as agg_count")
            ->groupBy('agg_day', 'agg_cat')
            ->get();

        $payDaily = [];
        foreach ($payDailyRows as $row) {
            $day = substr((string) $row->agg_day, 0, 10);
            $entry = $payDaily[$day] ?? ['total' => 0.0, 'count' => 0, 'memberships' => 0.0, 'other' => 0.0];
            $entry['total'] += (float) $row->agg_total;
            $entry['count'] += (int) $row->agg_count;
            $entry[(string) $row->agg_cat] += (float) $row->agg_total;
            $payDaily[$day] = $entry;
        }

        $txDaily = $txWindow()
            ->selectRaw("DATE(COALESCE(completed_at, transactions.created_at)) as agg_day, SUM({$saleAmount}) as agg_total, COUNT(*) as agg_count", $saleBindings)
            ->groupBy('agg_day')
            ->get()
            ->keyBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        $refundDaily = RefundsGivenBack::byDay($gymId, $this->refundedPaymentsBase($gymId, $filters), $from, $to);

        // --- Method totals ------------------------------------------------
        $methods = [];
        foreach ($payWindow()->selectRaw('payment_method as agg_key, SUM(amount) as agg_total')->groupBy('agg_key')->get() as $row) {
            $key = (string) ($row->agg_key ?: 'not_recorded');
            $methods[$key] = ($methods[$key] ?? 0) + (float) $row->agg_total;
        }

        // A sale paid in parts (20.00 cash and 40.00 card) is split between
        // the methods that paid it, the same way saleAmountSql() splits it.
        // It used to go in full to whichever method sorted first.
        $legs = fn () => $this->onlySaleLegs(Payment::forGym($gymId))
            ->whereIn('payments.transaction_id', $txWindow()->select('transactions.id'));
        $legsByMethod = $legs()
            ->selectRaw('payments.transaction_id, payments.payment_method as agg_method, SUM('.self::LEG_GOODS_SQL.') as agg_goods, SUM(payments.amount) as agg_paid')
            ->groupBy('payments.transaction_id', 'payments.payment_method');
        if ($filters['method'] !== null && $filters['method'] !== 'not_recorded') {
            $legsByMethod->where('payments.payment_method', $filters['method']);
        }
        $legsBySale = $legs()
            ->selectRaw('payments.transaction_id, SUM('.self::LEG_GOODS_SQL.') as agg_goods, SUM(payments.amount) as agg_paid')
            ->groupBy('payments.transaction_id');

        $txByMethod = $txWindow()
            ->leftJoinSub($legsByMethod, 'lm', 'lm.transaction_id', '=', 'transactions.id')
            ->leftJoinSub($legsBySale, 'ls', 'ls.transaction_id', '=', 'transactions.id')
            ->selectRaw("COALESCE(lm.agg_method, 'not_recorded') as agg_key, SUM(transactions.total_amount * COALESCE(lm.agg_goods / NULLIF(ls.agg_goods, 0), lm.agg_paid / NULLIF(ls.agg_paid, 0), 1)) as agg_total")
            ->groupBy('agg_key')
            ->get();
        foreach ($txByMethod as $row) {
            $key = (string) ($row->agg_key ?: 'not_recorded');
            $methods[$key] = ($methods[$key] ?? 0) + (float) $row->agg_total;
        }

        // --- Source totals ------------------------------------------------
        $sources = [];
        $paySource = $payWindow()
            ->selectRaw("CASE WHEN membership_id IS NOT NULL OR payment_type = 'recurring' THEN 'membership_billing' ELSE 'other_payments' END as agg_key, SUM(amount) as agg_total")
            ->groupBy('agg_key')
            ->get();
        foreach ($paySource as $row) {
            $sources[(string) $row->agg_key] = ($sources[(string) $row->agg_key] ?? 0) + (float) $row->agg_total;
        }

        $txSource = $txWindow()
            ->selectRaw("CASE
                    WHEN source = 'pos' THEN 'pos'
                    WHEN source = 'membership' THEN 'membership_billing'
                    WHEN source = 'class_booking' THEN 'class_bookings'
                    WHEN source LIKE 'kiosk%' THEN 'kiosk'
                    ELSE 'other_payments'
                END as agg_key, SUM({$saleAmount}) as agg_total", $saleBindings)
            ->groupBy('agg_key')
            ->get();
        foreach ($txSource as $row) {
            $sources[(string) $row->agg_key] = ($sources[(string) $row->agg_key] ?? 0) + (float) $row->agg_total;
        }

        // --- Categories ---------------------------------------------------
        // POS transaction totals are split across their line items per day,
        // scaled so the slices always sum to the day's collected total even
        // when transaction-level discounts or custom amounts drift from the
        // raw line totals.
        // Line totals take the same share as their sale, so under a payment
        // method filter each sale's items weigh what that sale counts for.
        [$shareSql, $shareBindings] = $this->saleShareSql($filters);
        $itemDaily = $txWindow()
            ->join('transaction_items', 'transaction_items.transaction_id', '=', 'transactions.id')
            ->selectRaw("DATE(COALESCE(completed_at, transactions.created_at)) as agg_day, transaction_items.item_type as agg_type, SUM(transaction_items.line_total * {$shareSql}) as agg_total", $shareBindings)
            ->groupBy('agg_day', 'agg_type')
            ->get()
            ->groupBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

        $categories = array_fill_keys(self::CATEGORIES, 0.0);
        foreach ($payDaily as $entry) {
            $categories['memberships'] += $entry['memberships'];
            $categories['other'] += $entry['other'];
        }

        $categoryDaily = [];
        foreach ($txDaily as $day => $dayRow) {
            $dayTotal = (float) $dayRow->agg_total;
            $items = $itemDaily->get($day, collect());
            $itemSum = (float) $items->sum('agg_total');
            $allocated = array_fill_keys(self::CATEGORIES, 0.0);

            if ($itemSum > 0) {
                foreach ($items as $item) {
                    $bucket = self::ITEM_CATEGORY[(string) $item->agg_type] ?? 'other';
                    $allocated[$bucket] += $dayTotal * ((float) $item->agg_total / $itemSum);
                }
            } else {
                $allocated['other'] = $dayTotal;
            }

            $categoryDaily[$day] = $allocated;
            foreach ($allocated as $bucket => $amount) {
                $categories[$bucket] += $amount;
            }
        }

        // --- Hourly profile (in-club sales only — recurring collections
        //     land at processing time, not when anyone was in the gym) -----
        $hours = $txWindow()
            ->selectRaw("HOUR(COALESCE(completed_at, transactions.created_at)) as agg_hour, SUM({$saleAmount}) as agg_total, COUNT(*) as agg_count", $saleBindings)
            ->groupBy('agg_hour')
            ->get()
            ->keyBy('agg_hour');

        // --- Recurring collections ----------------------------------------
        $recurring = (float) $payWindow()
            ->where(function ($q) {
                $q->where('is_recurring', true)->orWhere('payment_type', 'recurring');
            })
            ->sum('amount');

        // --- Stitch the daily series --------------------------------------
        $days = [];
        $gross = 0.0;
        $refunds = 0.0;
        $count = 0;
        foreach ($this->eachDay($from, $to) as $day) {
            $key = $day->toDateString();
            $pay = $payDaily[$key] ?? null;
            $dayGross = (float) ($pay['total'] ?? 0) + (float) ($txDaily[$key]->agg_total ?? 0);
            $dayRefunds = (float) ($refundDaily[$key]['total'] ?? 0);
            $dayCount = (int) ($pay['count'] ?? 0) + (int) ($txDaily[$key]->agg_count ?? 0);
            $dayCategories = $categoryDaily[$key] ?? array_fill_keys(self::CATEGORIES, 0.0);

            $days[] = [
                'date' => $key,
                'label' => $day->format('M j'),
                'gross' => round($dayGross, 2),
                'refunds' => round($dayRefunds, 2),
                'net' => round($dayGross - $dayRefunds, 2),
                'count' => $dayCount,
                'memberships' => round($dayCategories['memberships'] + (float) ($pay['memberships'] ?? 0), 2),
                'classes' => round($dayCategories['classes'], 2),
                'shop' => round($dayCategories['shop'], 2),
            ];

            $gross += $dayGross;
            $refunds += $dayRefunds;
            $count += $dayCount;
        }

        return [
            'from' => $from,
            'to' => $to,
            'days' => $days,
            'gross' => round($gross, 2),
            'refunds' => round($refunds, 2),
            'net' => round($gross - $refunds, 2),
            'count' => $count,
            'methods' => $methods,
            'sources' => $sources,
            'categories' => array_filter($categories, fn ($amount) => round($amount, 2) > 0),
            'hours' => $hours,
            'recurring' => round($recurring, 2),
        ];
    }

    // ------------------------------------------------------------------
    //  Payload sections
    // ------------------------------------------------------------------

    /**
     * @param  array<string, mixed>  $filters
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @return array<int, array<string, mixed>>
     */
    private function kpis(int $gymId, array $filters, array $current, array $previous): array
    {
        $avg = $current['count'] > 0 ? $current['net'] / $current['count'] : 0.0;
        $prevAvg = $previous['count'] > 0 ? $previous['net'] / $previous['count'] : 0.0;
        $growth = $this->deltaPct($current['net'], $previous['net']);

        $owedPayments = Payment::forGym($gymId)
            ->whereIn('status', self::OWED_STATUSES)
            // Only money a member owes. A GoCardless refund that failed or
            // bounced leaves its negative ledger row marked "failed", which
            // took the refund's value off what members owe.
            ->where('amount', '>', 0);
        $this->applyCurrency($owedPayments, 'payments.currency', $filters);
        $owedPayments = $owedPayments
            ->selectRaw('COALESCE(SUM(amount), 0) as agg_total, COUNT(DISTINCT user_id) as agg_members')
            ->first();

        $owedTransactions = Transaction::forGym($gymId)
            ->whereNotIn('status', ['voided', 'cancelled', 'refunded'])
            ->where('amount_due', '>', 0);
        $this->applyCurrency($owedTransactions, 'transactions.currency', $filters);
        $owedTransactions = (float) $owedTransactions->sum('amount_due');

        return [
            [
                'key' => 'total_revenue',
                'label' => 'Total Revenue',
                'format' => 'money',
                'value' => $current['net'],
                'delta' => $growth,
            ],
            [
                'key' => 'transactions',
                'label' => 'Transactions',
                'format' => 'number',
                'value' => $current['count'],
                'delta' => $this->deltaPct($current['count'], $previous['count']),
            ],
            [
                'key' => 'average_transaction',
                'label' => 'Average Transaction',
                'format' => 'money',
                'value' => round($avg, 2),
                'delta' => $this->deltaPct($avg, $prevAvg),
            ],
            [
                'key' => 'refunds',
                'label' => 'Refunds',
                'format' => 'money',
                'value' => $current['refunds'],
                'delta' => $this->deltaPct($current['refunds'], $previous['refunds']),
                'tone' => 'inverse',
            ],
            [
                'key' => 'outstanding',
                'label' => 'Outstanding Balance',
                'format' => 'money',
                'value' => round((float) ($owedPayments->agg_total ?? 0) + $owedTransactions, 2),
                'members' => (int) ($owedPayments->agg_members ?? 0),
                'link' => route('payments.index'),
            ],
            [
                'key' => 'growth',
                'label' => 'Growth vs Previous Period',
                'format' => 'growth',
                'value' => $growth ? ($growth['direction'] === 'down' ? -$growth['pct'] : $growth['pct']) : null,
                'change' => round($current['net'] - $previous['net'], 2),
                'delta' => $growth,
            ],
        ];
    }

    /**
     * Donut items sorted by amount, with shares of the donut's own total.
     *
     * @param  array<string, float>  $totals
     * @return array<string, mixed>
     */
    private function breakdownPayload(array $totals, callable $label): array
    {
        arsort($totals);
        $sum = array_sum($totals);

        return [
            'total' => round($sum, 2),
            'items' => collect($totals)
                ->map(fn (float $amount, string $key) => [
                    'key' => $key,
                    'label' => $label($key),
                    'amount' => round($amount, 2),
                    'pct' => $sum > 0 ? round($amount / $sum * 100, 1) : 0,
                ])
                ->values()
                ->all(),
        ];
    }

    /**
     * Four computed observations for the Key Insights panel. Each one is a
     * plain statement of a number that is already on the page.
     *
     * @param  array<string, mixed>  $current
     * @param  array<string, mixed>  $previous
     * @return array<int, array<string, string>>
     */
    private function insights(array $current, array $previous): array
    {
        $symbol = $this->symbol();
        $insights = [];

        $growth = $this->deltaPct($current['net'], $previous['net']);
        if ($growth && $growth['direction'] !== 'flat') {
            $up = $growth['direction'] === 'up';
            $diff = abs($current['net'] - $previous['net']);
            $insights[] = [
                'icon' => $up ? 'trend-up' : 'trend-down',
                'tone' => $up ? 'green' : 'red',
                'title' => sprintf('Revenue is %s %s%%', $up ? 'up' : 'down', $growth['pct']),
                'sub' => sprintf('You earned %s%s %s than the previous period.', $symbol, number_format($diff, 2), $up ? 'more' : 'less'),
            ];
        }

        if ($current['categories'] !== [] && array_sum($current['categories']) > 0) {
            $topKey = array_key_first($this->sortedDesc($current['categories']));
            $pct = round($current['categories'][$topKey] / array_sum($current['categories']) * 100, 1);
            $insights[] = [
                'icon' => 'category',
                'tone' => 'blue',
                'title' => sprintf('%s lead', $this->categoryLabel($topKey)),
                'sub' => sprintf('%s%% of revenue comes from %s.', $pct, strtolower($this->categoryLabel($topKey))),
            ];
        }

        // "Not recorded payments grew" is not something anyone can act on,
        // so the unrecorded bucket sits out of the movement insight.
        $methodShift = $this->biggestShareShift($current['methods'], $previous['methods'], ['not_recorded']);
        if ($methodShift !== null) {
            $insights[] = [
                'icon' => 'method',
                'tone' => $methodShift['points'] >= 0 ? 'green' : 'amber',
                'title' => sprintf(
                    '%s payments %s',
                    $this->methodLabel($methodShift['key']),
                    $methodShift['points'] >= 0 ? 'up' : 'down'
                ),
                'sub' => sprintf(
                    '%s\'s share of revenue %s %s points vs last period.',
                    $this->methodLabel($methodShift['key']),
                    $methodShift['points'] >= 0 ? 'grew' : 'fell',
                    abs($methodShift['points'])
                ),
            ];
        }

        $sourceShift = $this->biggestShareShift($current['sources'], $previous['sources']);
        if ($sourceShift !== null && ($methodShift === null || $sourceShift['key'] !== $methodShift['key'])) {
            $insights[] = [
                'icon' => 'source',
                'tone' => $sourceShift['points'] >= 0 ? 'teal' : 'amber',
                'title' => sprintf(
                    '%s %s',
                    $this->sourceLabel($sourceShift['key']),
                    $sourceShift['points'] >= 0 ? 'growing' : 'slowing'
                ),
                'sub' => sprintf(
                    '%s\'s share of revenue %s %s points vs last period.',
                    $this->sourceLabel($sourceShift['key']),
                    $sourceShift['points'] >= 0 ? 'grew' : 'fell',
                    abs($sourceShift['points'])
                ),
            ];
        }

        return $insights;
    }

    /**
     * The key whose share of the total moved the most between the two
     * windows, with the movement in percentage points.
     *
     * @param  array<string, float>  $current
     * @param  array<string, float>  $previous
     * @param  array<int, string>  $ignore  Keys that never headline the insight.
     * @return array{key: string, points: float}|null
     */
    private function biggestShareShift(array $current, array $previous, array $ignore = []): ?array
    {
        $currentSum = array_sum($current);
        $previousSum = array_sum($previous);
        if ($currentSum <= 0 || $previousSum <= 0) {
            return null;
        }

        $best = null;
        foreach (array_unique([...array_keys($current), ...array_keys($previous)]) as $key) {
            if (in_array($key, $ignore, true)) {
                continue;
            }
            $points = round(
                (($current[$key] ?? 0) / $currentSum - ($previous[$key] ?? 0) / $previousSum) * 100,
                1
            );
            if (abs($points) < 0.5) {
                continue;
            }
            if ($best === null || abs($points) > abs($best['points'])) {
                $best = ['key' => $key, 'points' => $points];
            }
        }

        return $best;
    }

    /**
     * The six small tiles under the charts.
     *
     * @param  array<string, mixed>  $current
     * @return array<string, mixed>
     */
    private function stats(array $current): array
    {
        $bestDay = collect($current['days'])->sortByDesc('net')->first();
        $bestHour = $current['hours']->sortByDesc('agg_total')->first();

        $topCategory = null;
        if ($current['categories'] !== [] && array_sum($current['categories']) > 0) {
            $sorted = $this->sortedDesc($current['categories']);
            $key = array_key_first($sorted);
            $topCategory = [
                'label' => $this->categoryLabel($key),
                'amount' => round($sorted[$key], 2),
                'pct' => round($sorted[$key] / array_sum($current['categories']) * 100, 1),
            ];
        }

        $memberships = (float) ($current['categories']['memberships'] ?? 0);

        return [
            'best_day' => $bestDay && $bestDay['net'] > 0 ? [
                'label' => Carbon::parse($bestDay['date'])->format('D, M j'),
                'amount' => $bestDay['net'],
            ] : null,
            'busiest_hour' => $bestHour ? [
                'label' => sprintf(
                    '%s – %s',
                    Carbon::createFromTime((int) $bestHour->agg_hour)->format('g:i A'),
                    Carbon::createFromTime(((int) $bestHour->agg_hour + 1) % 24)->format('g:i A')
                ),
                'amount' => round((float) $bestHour->agg_total, 2),
            ] : null,
            'top_category' => $topCategory,
            'membership_income' => [
                'amount' => round($memberships, 2),
                'pct' => $current['gross'] > 0 ? round($memberships / $current['gross'] * 100, 1) : 0,
            ],
            'recurring_revenue' => [
                'amount' => $current['recurring'],
                'pct' => $current['gross'] > 0 ? round($current['recurring'] / $current['gross'] * 100, 1) : 0,
            ],
            'refund_rate' => [
                'pct' => $current['gross'] > 0 ? round($current['refunds'] / $current['gross'] * 100, 2) : 0,
                'amount' => $current['refunds'],
            ],
        ];
    }

    /**
     * The daily table rows, newest first, with day-over-day movement.
     *
     * @param  array<string, mixed>  $current
     * @return array<int, array<string, mixed>>
     */
    private function breakdownRows(array $current): array
    {
        $rows = [];
        $previousNet = null;
        foreach ($current['days'] as $day) {
            $rows[] = [
                'date' => $day['date'],
                'label' => Carbon::parse($day['date'])->format('D, M j, Y'),
                'count' => $day['count'],
                'gross' => $day['gross'],
                'refunds' => $day['refunds'],
                'net' => $day['net'],
                'avg' => $day['count'] > 0 ? round($day['net'] / $day['count'], 2) : 0,
                'memberships' => $day['memberships'],
                'classes' => $day['classes'],
                'shop' => $day['shop'],
                'trend' => $this->deltaPct($day['net'], $previousNet ?? 0),
            ];
            $previousNet = $day['net'];
        }

        return array_reverse($rows);
    }

    /**
     * Recent revenue exports and this gym's scheduled revenue reports.
     *
     * @return array<string, mixed>
     */
    private function activity(int $gymId): array
    {
        $exports = GymReportExport::forGym($gymId)
            ->where('report_type', 'revenue')
            ->latest()
            ->limit(4)
            ->get()
            ->map(fn (GymReportExport $export) => [
                'id' => $export->id,
                'title' => sprintf(
                    'Revenue Report – %s',
                    $export->period_start && $export->period_end
                        ? $this->rangeLabel($export->period_start, $export->period_end)
                        : $export->created_at->format('M Y')
                ),
                'sub' => strtoupper((string) $export->format).' · '.$export->created_at->format('M j, Y g:i A'),
                'format' => (string) $export->format,
            ])
            ->all();

        $schedules = GymReportSchedule::forGym($gymId)
            ->where('report_type', 'revenue')
            ->orderByDesc('is_active')
            ->orderBy('next_run_at')
            ->limit(6)
            ->get()
            ->map(fn (GymReportSchedule $schedule) => [
                'id' => $schedule->id,
                'name' => (string) $schedule->name,
                'cadence' => ucfirst((string) $schedule->frequency),
                'next_run' => $schedule->next_run_at
                    ? 'Next: '.$schedule->next_run_at->timezone($schedule->timezone ?: 'UTC')->format('M j, g:i A')
                    : null,
                'is_active' => (bool) $schedule->is_active,
                'urls' => [
                    'toggle' => route('reports.schedules.toggle', $schedule),
                    'destroy' => route('reports.schedules.destroy', $schedule),
                ],
            ])
            ->all();

        return [
            'exports' => $exports,
            'schedules' => $schedules,
        ];
    }

    /**
     * Options for the "Schedule Report" modal, revenue preselected.
     *
     * @return array<string, mixed>
     */
    private function scheduleForm(Gym $gym): array
    {
        $titles = [
            'overview' => 'Overview Report',
            'revenue' => 'Revenue Report',
            'memberships' => 'Membership Report',
            'attendance' => 'Attendance Report',
            'classes' => 'Classes Report',
        ];

        return [
            'default_type' => 'revenue',
            'report_types' => array_map(
                fn (string $type) => ['value' => $type, 'label' => $titles[$type] ?? ucfirst($type)],
                GymReportSchedule::REPORT_TYPES
            ),
            'frequencies' => [
                ['value' => 'daily', 'label' => 'Daily'],
                ['value' => 'weekly', 'label' => 'Weekly'],
                ['value' => 'monthly', 'label' => 'Monthly'],
            ],
            'days_of_week' => [
                ['value' => 1, 'label' => 'Monday'],
                ['value' => 2, 'label' => 'Tuesday'],
                ['value' => 3, 'label' => 'Wednesday'],
                ['value' => 4, 'label' => 'Thursday'],
                ['value' => 5, 'label' => 'Friday'],
                ['value' => 6, 'label' => 'Saturday'],
                ['value' => 0, 'label' => 'Sunday'],
            ],
            'timezone' => (string) ($gym->timezone ?: 'UTC'),
        ];
    }

    // ------------------------------------------------------------------
    //  Labels + small helpers
    // ------------------------------------------------------------------

    private function methodLabel(string $method): string
    {
        return match ($method) {
            'card' => 'Card',
            'cash' => 'Cash',
            'direct_debit' => 'Direct Debit',
            'bank_transfer' => 'Bank Transfer',
            'not_recorded' => 'Not recorded',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    private function categoryLabel(string $category): string
    {
        return match ($category) {
            'memberships' => 'Memberships',
            'classes' => 'Classes',
            'shop' => 'Shop',
            default => 'Other',
        };
    }

    private function sourceLabel(string $source): string
    {
        return match ($source) {
            'pos' => 'In-club (POS)',
            'membership_billing' => 'Membership billing',
            'class_bookings' => 'Class bookings',
            'kiosk' => 'Kiosk',
            default => 'Other',
        };
    }

    /**
     * @param  array<string, float>  $totals
     * @return array<string, float>
     */
    private function sortedDesc(array $totals): array
    {
        arsort($totals);

        return $totals;
    }

    private function deltaPct(float|int $current, float|int $previous): ?array
    {
        if ((float) $previous == 0.0) {
            return null;
        }

        $pct = round(((float) $current - (float) $previous) / abs((float) $previous) * 100, 1);

        return [
            'pct' => abs($pct),
            'direction' => $pct > 0 ? 'up' : ($pct < 0 ? 'down' : 'flat'),
            'unit' => '%',
        ];
    }

    /**
     * @return array<int, Carbon>
     */
    private function eachDay(Carbon $from, Carbon $to): array
    {
        $days = [];
        $cursor = $from->copy()->startOfDay();
        $end = $to->copy()->startOfDay();

        while ($cursor->lte($end)) {
            $days[] = $cursor->copy();
            $cursor->addDay();
        }

        return $days;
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
}
