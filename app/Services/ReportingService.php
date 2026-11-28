<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use App\Models\Membership;
use App\Models\CheckIn;
use App\Models\Transaction;
use App\Models\Payment;
use App\Models\ClassBooking;
use App\Models\Feedback;
use App\Services\Reports\RefundsGivenBack;
use Closure;
use Illuminate\Cache\TaggableStore;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Collection;
use Carbon\Carbon;

class ReportingService
{
    /**
     * Statuses of a standalone payment whose money was taken. A fully
     * refunded payment moves to "refunded" but was still paid on its day;
     * its refund comes off on the day it was given back.
     */
    public const COLLECTED_PAYMENT_STATUSES = ['succeeded', 'completed', 'refunded'];

    private function rememberCache(array $tags, string $key, int $seconds, Closure $callback): mixed
    {
        $tags = array_values(array_filter($tags));

        if ($tags !== [] && Cache::getStore() instanceof TaggableStore) {
            return Cache::tags($tags)->remember($key, $seconds, $callback);
        }

        // Fallback for file/database cache stores that don't support tagging.
        // We bake the tag list into the key so different tag sets don't collide.
        $fallbackKey = $tags === []
            ? $key
            : 'tags:' . implode('|', $tags) . ':' . $key;

        return Cache::remember($fallbackKey, $seconds, $callback);
    }

    /**
     * Drop the cached occupancy for a gym.
     *
     * A minute-old number is fine while people drift in and out, and wrong the
     * instant staff close the day by hand: the board would go on showing a gym
     * full of members who have just been signed out.
     */
    public function forgetCurrentOccupancy(int $gymId): void
    {
        $key = "current_occupancy_{$gymId}";

        if (Cache::getStore() instanceof TaggableStore) {
            Cache::tags(['reporting'])->forget($key);

            return;
        }

        Cache::forget('tags:reporting:' . $key);
    }

    private function resolveMaxCapacity(?Gym $gym): int
    {
        if (!$gym) {
            return 100;
        }

        // The gym's own capacity setting wins: it describes how many people the floor
        // holds, which is what occupancy is measured against. The package limit caps how
        // many members the plan allows — a much larger number that makes the occupancy
        // gauge meaningless — so it is only a fallback for gyms that never set a capacity.
        $raw = $gym->getSetting('max_capacity');
        $value = is_numeric($raw) ? (int) $raw : 0;
        if ($value > 0) {
            return $value;
        }

        $pkgLimit = $gym->packageLimit('max_members');
        if ($pkgLimit !== null) {
            return $pkgLimit;
        }

        return 100;
    }

    /**
     * Get dashboard overview statistics (flat format for dashboard view)
     */
    public function getDashboardStats(int $gymId): array
    {
        $cacheKey = "dashboard_stats_{$gymId}";

        return $this->rememberCache(['reporting', 'dashboard'], $cacheKey, 120, function () use ($gymId) {
            $gym = Gym::find($gymId);
            $maxCapacity = $this->resolveMaxCapacity($gym);

            // Check-ins today vs yesterday. Ranges on the stored column, not
            // whereDate(): date(checked_in_at) cannot use the index and read
            // the gym's whole check-in history for each count.
            $checkInsToday = CheckIn::where('gym_id', $gymId)
                ->successful()
                ->where('checked_in_at', '>=', today())
                ->where('checked_in_at', '<', today()->addDay())
                ->count();

            // Current occupancy (how many people are currently in the gym).
            $currentOccupancy = $this->peopleOnSite($gymId);

            $checkInsYesterday = CheckIn::where('gym_id', $gymId)
                ->successful()
                ->where('checked_in_at', '>=', today()->subDay())
                ->where('checked_in_at', '<', today())
                ->count();
            
            $checkInsChange = $checkInsYesterday > 0
                ? round((($checkInsToday - $checkInsYesterday) / $checkInsYesterday) * 100, 1)
                : 0;
            
            // Active members. A membership that ran out without renewing
            // keeps the active status, so it is left out here as it is from
            // the week-ago count below.
            $activeMembers = Membership::where('gym_id', $gymId)
                ->where('status', 'active')
                ->notLapsed()
                ->count();
            
            $lastMonthMembers = Membership::where('gym_id', $gymId)
                ->where('status', 'active')
                ->where('created_at', '<', now()->startOfMonth())
                ->count();
            
            $newMembersThisMonth = Membership::where('gym_id', $gymId)
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();
            
            // Revenue (dashboard): money taken on the day less money given
            // back on the day, by the same rule as every gym report (see
            // netRevenueBetween). We intentionally do NOT infer revenue from
            // Membership::price_paid: that is the plan price, not cash taken.
            $todayStart = today()->startOfDay();
            $todayEnd = today()->endOfDay();

            $yesterdayStart = today()->subDay()->startOfDay();
            $yesterdayEnd = today()->subDay()->endOfDay();

            $monthStart = now()->startOfMonth();
            $monthEnd = now();

            $revenueToday = self::netRevenueBetween($gymId, $todayStart, $todayEnd);
            $revenueYesterday = self::netRevenueBetween($gymId, $yesterdayStart, $yesterdayEnd);
            $revenueThisMonth = self::netRevenueBetween($gymId, $monthStart, $monthEnd);

            $revenueChange = $revenueYesterday > 0
                ? round((($revenueToday - $revenueYesterday) / $revenueYesterday) * 100, 1)
                : 0;

            // Active membership count as it stood a week ago, so the dashboard can show
            // week-over-week movement rather than a raw signup tally. A membership counts
            // as "active then" when it already existed and had not been cancelled, expired
            // or run past its end date by that point. Memberships that never started,
            // and ones already paused by then, are left out as they are from today's
            // figure; one paused since then was active then and counts as a drop.
            $weekAgo = today()->subDays(7)->endOfDay();

            $activeMembersLastWeek = Membership::where('gym_id', $gymId)
                ->whereNotIn('status', [Membership::STATUS_PENDING, Membership::STATUS_AWAITING_RECEPTION_PAYMENT])
                ->where(function ($query) use ($weekAgo) {
                    $query->where('status', '!=', Membership::STATUS_PAUSED)->orWhere('paused_at', '>', $weekAgo);
                })
                ->where('created_at', '<=', $weekAgo)
                ->where(function ($query) use ($weekAgo) {
                    $query->whereNull('cancelled_at')->orWhere('cancelled_at', '>', $weekAgo);
                })
                ->where(function ($query) use ($weekAgo) {
                    $query->whereNull('expired_at')->orWhere('expired_at', '>', $weekAgo);
                })
                ->where(function ($query) use ($weekAgo) {
                    $query->whereNull('end_date')->orWhere('end_date', '>=', $weekAgo->toDateString());
                })
                ->count();

            $activeMembersChange = $activeMembersLastWeek > 0
                ? round((($activeMembers - $activeMembersLastWeek) / $activeMembersLastWeek) * 100, 1)
                : 0;

            return [
                'current_occupancy' => $currentOccupancy,
                'max_capacity' => $maxCapacity,
                'check_ins_today' => $checkInsToday,
                'check_ins_yesterday' => $checkInsYesterday,
                'check_ins_change' => $checkInsChange,
                'active_members' => $activeMembers,
                'active_members_last_week' => $activeMembersLastWeek,
                'active_members_change' => $activeMembersChange,
                'members_change' => $newMembersThisMonth,
                'new_members_this_month' => $newMembersThisMonth,
                'revenue_today' => $revenueToday,
                'revenue_yesterday' => $revenueYesterday,
                'revenue_this_month' => $revenueThisMonth,
                'revenue_change' => $revenueChange,
            ];
        });
    }

    /**
     * Owner "pulse" counters: the handful of things that need a decision today.
     *
     * Returns raw numbers only — the controller owns the wording and the links.
     */
    public function getOwnerPulse(int $gymId): array
    {
        return $this->rememberCache(['reporting', 'dashboard'], "owner_pulse_{$gymId}", 60, function () use ($gymId) {
            $pendingPayments = Payment::forGym($gymId)->where('status', 'pending');
            $currency = self::gymCurrency($gymId);

            // Switched-off products are left out, as on the till's stock
            // alerts: removing a product that has sold only switches it off,
            // and it stayed on this list with no way to clear it.
            $lowStockProducts = \App\Models\Product::where('gym_id', $gymId)
                ->where('is_active', true)
                ->where('track_inventory', true)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
                ->orderBy('stock_quantity')
                ->limit(6)
                ->get(['id', 'name', 'stock_quantity', 'low_stock_threshold']);

            $lowStockCount = \App\Models\Product::where('gym_id', $gymId)
                ->where('is_active', true)
                ->where('track_inventory', true)
                ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
                ->count();

            // The count links to the members list filtered to "expiring",
            // which leaves out memberships set to rebill, so this does too.
            $expiringSoon = Membership::where('gym_id', $gymId)
                ->where('status', 'active')
                ->where('auto_renew', false)
                ->whereBetween('end_date', [
                    today()->toDateString(),
                    today()->addDays(7)->toDateString(),
                ])
                ->count();

            return [
                'pending_payments_count' => (clone $pendingPayments)->count(),
                // In the gym's own currency only: the dashboard prints this
                // under that symbol, and pounds are not euros.
                'pending_payments_amount' => (float) (clone $pendingPayments)
                    ->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$currency])
                    ->sum('amount'),
                'low_stock_count' => $lowStockCount,
                'low_stock_products' => $lowStockProducts->map(fn ($product) => [
                    'id' => $product->id,
                    'name' => (string) $product->name,
                    'stock_quantity' => (int) $product->stock_quantity,
                    'low_stock_threshold' => (int) $product->low_stock_threshold,
                ])->all(),
                'expiring_memberships_count' => $expiringSoon,
            ];
        });
    }

    /**
     * Live floor snapshot for the dashboard "Right now" card.
     *
     * Deliberately uncached — this is polled every few seconds and every query here
     * is an indexed count on (gym_id, checked_in_at).
     */
    public function getLiveSnapshot(int $gymId, int $recentWindowMinutes = 15): array
    {
        $gym = Gym::find($gymId);
        $maxCapacity = $this->resolveMaxCapacity($gym);

        $currentOccupancy = $this->peopleOnSite($gymId);

        $recentCheckIns = CheckIn::forGym($gymId)
            ->successful()
            ->where('checked_in_at', '>=', now()->subMinutes($recentWindowMinutes))
            ->count();

        // A range on the stored column, not whereDate(): date(checked_in_at)
        // cannot use the index and read the gym's whole history on every poll.
        $successfulToday = CheckIn::forGym($gymId)
            ->successful()
            ->where('checked_in_at', '>=', today())
            ->where('checked_in_at', '<', today()->addDay())
            ->count();

        // "already_checked_in" is a duplicate scan rather than a real access failure,
        // so it is excluded from the quality score.
        $failedToday = CheckIn::forGym($gymId)
            ->where('checked_in_at', '>=', today())
            ->where('checked_in_at', '<', today()->addDay())
            ->where('status', 'failed')
            ->where(function ($query) {
                $query->whereNull('failure_reason')
                    ->orWhere('failure_reason', '!=', 'already_checked_in');
            })
            ->count();

        $attempts = $successfulToday + $failedToday;

        return [
            'current_occupancy' => $currentOccupancy,
            'max_capacity' => $maxCapacity,
            'percentage' => round(($currentOccupancy / max(1, $maxCapacity)) * 100, 1),
            'recent_check_ins' => $recentCheckIns,
            'recent_window_minutes' => $recentWindowMinutes,
            'successful_today' => $successfulToday,
            'failed_today' => $failedToday,
            'quality_percentage' => $attempts > 0
                ? round(($successfulToday / $attempts) * 100, 1)
                : 100.0,
        ];
    }

    /**
     * Revenue for the last N days alongside the equivalent preceding window.
     *
     * Unlike getRevenueTrends() (which buckets membership plan prices by signup date),
     * this uses the same rule as the dashboard revenue tiles: money taken each day less
     * the refunds given back that day (netRevenueByDay).
     */
    public function getRevenueMomentum(int $gymId, int $days = 7): array
    {
        $days = in_array($days, [7, 30, 90], true) ? $days : 7;

        return $this->rememberCache(['reporting', 'dashboard'], "revenue_momentum_{$gymId}_{$days}", 300, function () use ($gymId, $days) {
            $currentStart = today()->subDays($days - 1)->startOfDay();
            $currentEnd = today()->endOfDay();
            $previousStart = today()->subDays(($days * 2) - 1)->startOfDay();
            $previousEnd = today()->subDays($days)->endOfDay();

            $currentByDay = self::netRevenueByDay($gymId, $currentStart, $currentEnd);
            $previousByDay = self::netRevenueByDay($gymId, $previousStart, $previousEnd);

            $points = [];
            $total = 0.0;
            $previousTotal = 0.0;

            for ($i = 0; $i < $days; $i++) {
                $currentDate = $currentStart->copy()->addDays($i);
                $previousDate = $previousStart->copy()->addDays($i);

                $currentAmount = (float) ($currentByDay[$currentDate->toDateString()] ?? 0);
                $previousAmount = (float) ($previousByDay[$previousDate->toDateString()] ?? 0);

                $total += $currentAmount;
                $previousTotal += $previousAmount;

                $points[] = [
                    'date' => $currentDate->toDateString(),
                    'label' => $days <= 7
                        ? $currentDate->format('D')
                        : $currentDate->format('j M'),
                    'current' => round($currentAmount, 2),
                    'previous' => round($previousAmount, 2),
                ];
            }

            return [
                'days' => $days,
                'points' => $points,
                'total' => round($total, 2),
                'previous_total' => round($previousTotal, 2),
                'change_percentage' => $previousTotal > 0
                    ? round((($total - $previousTotal) / $previousTotal) * 100, 1)
                    : null,
            ];
        });
    }

    /**
     * Revenue for a window: money taken in it less money given back in it.
     *
     * Money taken is standalone payments (no linked till sale) on the day
     * they were processed, plus paid till sales on the day they completed. A
     * refunded or partly refunded payment or sale was still paid for, so it
     * counts in full on its own day. Refunds come off on the day each one
     * was given back (RefundsGivenBack), never on the day of the payment:
     * taking a late refund off the payment's day changed the figures for a
     * period that was already closed, and put the dashboard and the reports
     * overview out of step with the revenue report and its CSV.
     *
     * Shared by the dashboard tiles, revenue momentum and the reports
     * overview, and the same rule as RevenueReportPayload with no filters,
     * so they cannot drift apart.
     *
     * One currency at a time, the gym's own unless another is named, as on
     * the revenue report. A gym that changed currency still collects on
     * plans left in the old one, and adding the two counted 40 pounds as 40
     * euros.
     */
    public static function netRevenueBetween(int $gymId, Carbon $start, Carbon $end, ?string $currency = null): float
    {
        return round(array_sum(self::netRevenueByDay($gymId, $start, $end, $currency)), 2);
    }

    /**
     * netRevenueBetween() per day, keyed by Y-m-d. Days with nothing taken
     * or given back are left out.
     *
     * @return array<string, float>
     */
    public static function netRevenueByDay(int $gymId, Carbon $start, Carbon $end, ?string $currency = null): array
    {
        $currency = $currency !== null ? strtoupper(trim($currency)) : self::gymCurrency($gymId);

        $paymentTotals = Payment::forGym($gymId)
            ->whereNull('transaction_id')
            ->whereIn('status', self::COLLECTED_PAYMENT_STATUSES)
            ->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$currency])
            // The negative ledger row a staff refund writes is the refund,
            // not a sale. RefundsGivenBack takes it off on its own day.
            ->where('amount', '>=', 0)
            ->whereRaw('COALESCE(processed_at, payments.created_at) BETWEEN ? AND ?', [$start, $end])
            ->selectRaw('DATE(COALESCE(processed_at, payments.created_at)) as agg_day, SUM(amount) as agg_total')
            ->groupBy('agg_day')
            ->toBase()
            ->get();

        $transactionTotals = Transaction::forGym($gymId)
            ->whereIn('transactions.status', Transaction::COLLECTED_STATUSES)
            ->whereRaw('UPPER(TRIM(transactions.currency)) = ?', [$currency])
            ->whereRaw('COALESCE(transactions.completed_at, transactions.created_at) BETWEEN ? AND ?', [$start, $end])
            ->selectRaw('DATE(COALESCE(transactions.completed_at, transactions.created_at)) as agg_day, SUM(transactions.total_amount) as agg_total')
            ->groupBy('agg_day')
            ->toBase()
            ->get();

        $byDay = [];
        foreach ([$paymentTotals, $transactionTotals] as $rows) {
            foreach ($rows as $row) {
                $key = substr((string) $row->agg_day, 0, 10);
                $byDay[$key] = ($byDay[$key] ?? 0) + (float) $row->agg_total;
            }
        }

        $refundedPayments = Payment::forGym($gymId)->whereRaw('UPPER(TRIM(payments.currency)) = ?', [$currency]);

        foreach (RefundsGivenBack::byDay($gymId, $refundedPayments, $start, $end) as $day => $refunds) {
            $byDay[$day] = ($byDay[$day] ?? 0) - $refunds['total'];
        }

        return $byDay;
    }

    /**
     * The currency the gym's money figures are shown in.
     */
    private static function gymCurrency(int $gymId): string
    {
        return strtoupper(trim((string) (Gym::query()->whereKey($gymId)->value('currency') ?: 'GBP')));
    }

    /**
     * Get recent successful check-ins for dashboard.
     *
     * Note: we also log failed attempts (e.g. already_checked_in, visit_limit_reached)
     * as CheckIn rows for auditing. The dashboard "Recent Check-ins" feed should
     * focus on actual successful entries to avoid confusing duplicates.
     */
    public function getRecentCheckIns(int $gymId, int $limit = 10): Collection
    {
        return CheckIn::where('gym_id', $gymId)
            ->successful()
            ->where('checked_in_at', '>=', today())
            ->where('checked_in_at', '<', today()->addDay())
            ->with(['user:id,first_name,last_name,email,gym_id,photo_path', 'webcamCapture'])
            ->orderBy('checked_in_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get recent check-in attempts including failed ones for dashboard
     */
    public function getRecentCheckInAttempts(int $gymId, int $limit = 10): Collection
    {
        return CheckIn::where('gym_id', $gymId)
            ->whereDate('checked_in_at', today())
            // Exclude 'already_checked_in' failures as they appear as duplicates of the successful entry
            ->where(function($query) {
                $query->where('status', '!=', 'failed')
                      ->orWhere(function($q) {
                          $q->where('status', 'failed')
                            ->where('failure_reason', '!=', 'already_checked_in');
                      });
            })
            ->with(['user:id,first_name,last_name,email,gym_id,photo_path', 'webcamCapture'])
            ->orderBy('checked_in_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get recent activity for the dashboard "Live Activity Feed".
     *
     * Includes:
     * - Successful check-ins (event_type=check_in)
     * - Failed check-in attempts (event_type=failed_check_in)
     * - Successful check-outs (event_type=check_out)
     *
     * Returns a collection of arrays:
     *   ['event_type' => string, 'event_at' => Carbon, 'check_in' => CheckIn]
     */
    public function getRecentActivity(int $gymId, int $limit = 10): Collection
    {
        $checkIns = $this->getRecentCheckIns($gymId, $limit);

        $failedAttempts = CheckIn::where('gym_id', $gymId)
            ->where('checked_in_at', '>=', today())
            ->where('checked_in_at', '<', today()->addDay())
            ->where('status', 'failed')
            ->where(function ($query) {
                $query->whereNull('failure_reason')
                    ->orWhere('failure_reason', '!=', 'already_checked_in');
            })
            ->with(['user:id,first_name,last_name,email,gym_id,photo_path', 'webcamCapture'])
            ->orderBy('checked_in_at', 'desc')
            ->limit($limit)
            ->get();

        $checkOuts = CheckIn::where('gym_id', $gymId)
            ->successful()
            ->whereNotNull('checked_out_at')
            // A range, not whereDate(): DATE(checked_out_at) cannot seek the
            // (gym_id, checked_out_at) index, and this runs on every poll.
            ->where('checked_out_at', '>=', today())
            ->where('checked_out_at', '<', today()->addDay())
            ->with(['user:id,first_name,last_name,email,gym_id,photo_path', 'webcamCapture'])
            ->orderBy('checked_out_at', 'desc')
            ->limit($limit)
            ->get();

        $events = collect();

        foreach ($checkIns as $checkIn) {
            $eventAt = $checkIn->checked_in_at ?? $checkIn->created_at;
            if ($eventAt) {
                $events->push([
                    'event_type' => 'check_in',
                    'event_at' => $eventAt,
                    'check_in' => $checkIn,
                ]);
            }
        }

        foreach ($failedAttempts as $checkIn) {
            $eventAt = $checkIn->checked_in_at ?? $checkIn->created_at;
            if ($eventAt) {
                $events->push([
                    'event_type' => 'failed_check_in',
                    'event_at' => $eventAt,
                    'check_in' => $checkIn,
                ]);
            }
        }

        foreach ($checkOuts as $checkIn) {
            if ($checkIn->checked_out_at) {
                $events->push([
                    'event_type' => 'check_out',
                    'event_at' => $checkIn->checked_out_at,
                    'check_in' => $checkIn,
                ]);
            }
        }

        return $events
            ->sortByDesc('event_at')
            ->take($limit)
            ->values();
    }

    /**
     * Get recent transactions for dashboard
     */
    public function getRecentTransactions(int $gymId, int $limit = 5): Collection
    {
        return Transaction::where('gym_id', $gymId)
            ->whereDate('created_at', today())
            ->with(['user:id,first_name,last_name', 'payment'])
            ->orderBy('created_at', 'desc')
            ->limit($limit)
            ->get();
    }

    /**
     * Get check-in trends for chart
     */
    public function getCheckInTrends(int $gymId, int $days = 7): array
    {
        $cacheKey = "checkin_trends_{$gymId}_{$days}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId, $days) {
            $trends = [];

            // One read of the window on the (gym_id, checked_in_at) index,
            // grouped by day. A whereDate() count per day could not use the
            // index: each one read the gym's whole check-in history, twice a day.
            // Failed attempts leave out 'already_checked_in', a duplicate of a successful entry.
            $byDay = CheckIn::where('gym_id', $gymId)
                ->where('checked_in_at', '>=', now()->subDays(max(0, $days - 1))->startOfDay())
                ->where('checked_in_at', '<', today()->addDay())
                ->selectRaw(
                    'DATE(checked_in_at) as agg_day, '
                    . "SUM(CASE WHEN status = 'success' THEN 1 ELSE 0 END) as agg_success, "
                    . "SUM(CASE WHEN status = 'failed' AND (failure_reason IS NULL OR failure_reason != 'already_checked_in') THEN 1 ELSE 0 END) as agg_failed"
                )
                ->groupBy('agg_day')
                ->toBase()
                ->get()
                ->keyBy(fn ($row) => substr((string) $row->agg_day, 0, 10));

            for ($i = $days - 1; $i >= 0; $i--) {
                $date = now()->subDays($i);
                $day = $byDay->get($date->toDateString());

                $trends[] = [
                    'date' => $date->format('M j'),
                    'count' => (int) ($day->agg_success ?? 0),
                    'failed_count' => (int) ($day->agg_failed ?? 0),
                ];
            }

            return $trends;
        });
    }

    /**
     * Get revenue trends for chart
     */
    public function getRevenueTrends(int $gymId, int $days = 7): array
    {
        $cacheKey = "revenue_trends_{$gymId}_{$days}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId, $days) {
            $trends = [];

            for ($i = $days - 1; $i >= 0; $i--) {
                $date = now()->subDays($i);
                // Revenue trends (dashboard): treat each day independently.
                // In local/dev data we may not have successful Payment rows; memberships are still the source
                // of truth for "paid signups". So we bucket by membership creation day and sum the plan price.
                $amount = Membership::where('memberships.gym_id', $gymId)
                    ->whereDate('memberships.created_at', $date)
                    ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
                    ->sum('membership_plans.price');

                $trends[] = [
                    'date' => $date->format('M j'),
                    'amount' => round($amount, 2),
                ];
            }

            return $trends;
        });
    }

    /**
     * Get membership breakdown by plan
     */
    public function getMembershipBreakdown(int $gymId): array
    {
        $cacheKey = "membership_breakdown_{$gymId}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId) {
            $colors = ['#6366f1', '#10b981', '#f59e0b', '#ef4444', '#8b5cf6', '#06b6d4'];

            $breakdown = Membership::where('memberships.gym_id', $gymId)
                ->where('memberships.status', 'active')
                ->notLapsed()
                ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
                ->selectRaw('membership_plans.name, COUNT(*) as count')
                ->groupBy('membership_plans.name')
                ->orderByDesc('count')
                ->get()
                ->map(function ($item, $index) use ($colors) {
                    return [
                        'name' => $item->name,
                        'count' => $item->count,
                        'color' => $colors[$index % count($colors)],
                    ];
                })
                ->toArray();

            return $breakdown;
        });
    }

    /**
     * Get upcoming classes for dashboard
     */
    public function getUpcomingClasses(int $gymId, ?int $limit = null): Collection
    {
        // Keep a short lookback so "in progress" classes stay visible without a full refresh.
        $windowStart = now()->subMinutes(35);
        $windowEnd = now()->addDays(7)->endOfDay();

        $query = \App\Models\ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereBetween('starts_at', [$windowStart, $windowEnd])
            ->where('status', 'scheduled')
            ->whereHas('gymClass', fn($q) => $q->where('gym_id', $gymId))
            ->with([
                'gymClass' => fn($q) => $q->where('gym_id', $gymId),
                'trainer:id,first_name,last_name',
            ])
            ->withCount([
                'bookings as booked_count' => fn($q) => $q
                    ->where('gym_id', $gymId)
                    ->whereIn('status', ['confirmed', 'attended']),
            ])
            ->orderBy('starts_at');

        if (is_int($limit) && $limit > 0) {
            $query->limit($limit);
        }

        return $query
            ->get()
            ->map(function ($schedule) {
                $capacity = (int) ($schedule->max_capacity ?? $schedule->gymClass?->max_capacity ?? 0);
                $schedule->available_spots = max(0, $capacity - (int) $schedule->booked_count);
                return $schedule;
            });
    }

    /**
     * Every scheduled class for today, including ones that have already run.
     *
     * The dashboard shows the whole day so an owner can see how the day filled up,
     * not just what is left of it.
     *
     * @return Collection<int, \App\Models\ClassSchedule>
     */
    public function getTodaysClasses(int $gymId, string $timezone = 'UTC'): Collection
    {
        // starts_at is a DATETIME holding the gym's local wall-clock time
        // (classes are saved after the gym timezone is applied). Compare it
        // with the gym's local day as plain strings; converting the bounds to
        // UTC shifted the window by the gym's UTC offset.
        $dayStart = Carbon::now($timezone)->startOfDay()->toDateTimeString();
        $dayEnd = Carbon::now($timezone)->endOfDay()->toDateTimeString();

        return \App\Models\ClassSchedule::query()
            ->where('gym_id', $gymId)
            ->whereBetween('starts_at', [$dayStart, $dayEnd])
            ->whereIn('status', ['scheduled', 'in_progress', 'completed'])
            ->whereHas('gymClass', fn ($q) => $q->where('gym_id', $gymId))
            ->with([
                'gymClass' => fn ($q) => $q->where('gym_id', $gymId),
                'trainer:id,first_name,last_name',
            ])
            ->withCount([
                'bookings as booked_count' => fn ($q) => $q
                    ->where('gym_id', $gymId)
                    ->whereIn('status', ['confirmed', 'attended']),
            ])
            ->orderBy('starts_at')
            ->get()
            ->map(function ($schedule) {
                $capacity = (int) ($schedule->max_capacity ?? $schedule->gymClass?->max_capacity ?? 0);
                $schedule->available_spots = max(0, $capacity - (int) $schedule->booked_count);

                return $schedule;
            });
    }

    /**
     * How many people are inside right now: each member once however often
     * they scanned, plus each open visitor sign-in. Visitors signed in
     * without an email have no user_id, and a distinct count on user_id
     * alone left every one of them out, so the dashboard and the monitoring
     * station's headline disagreed with the kiosk and with the roster of who
     * is inside. Every successful sign-in counts, whatever its is_valid flag,
     * as in CheckInService::getCurrentOccupancy and countOnSite and in
     * MonitoringStationService's roster.
     *
     * Bounded by elapsed time rather than the calendar day, so a gym open
     * across midnight keeps counting the people already inside.
     */
    public function peopleOnSite(int $gymId): int
    {
        $counts = CheckIn::forGym($gymId)
            ->successful()
            ->stillOnSite()
            ->selectRaw('COUNT(DISTINCT user_id) as member_count, COUNT(*) - COUNT(user_id) as guest_rows')
            ->first();

        return (int) ($counts->member_count ?? 0) + (int) ($counts->guest_rows ?? 0);
    }

    /**
     * Get current occupancy data
     */
    public function getCurrentOccupancy(int $gymId): array
    {
        $cacheKey = "current_occupancy_{$gymId}";

        return $this->rememberCache(['reporting'], $cacheKey, 60, function () use ($gymId) {
            $gym = Gym::find($gymId);
            $maxCapacity = $this->resolveMaxCapacity($gym);

            $currentOccupancy = $this->peopleOnSite($gymId);

            return [
                'current_occupancy' => $currentOccupancy,
                'max_capacity' => $maxCapacity,
                'percentage' => round(($currentOccupancy / max(1, $maxCapacity)) * 100, 1),
            ];
        });
    }

    /**
     * Get hourly distribution for check-ins
     */
    public function getHourlyDistribution(int $gymId, int $days = 30): array
    {
        $windowDays = in_array($days, [7, 14, 30], true) ? $days : 30;
        $cacheKey = "hourly_distribution_{$gymId}_{$windowDays}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId, $windowDays) {
            $distribution = CheckIn::where('gym_id', $gymId)
                ->successful()
                ->whereBetween('checked_in_at', [now()->subDays($windowDays), now()])
                ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as count')
                ->groupBy('hour')
                ->orderBy('hour')
                ->pluck('count', 'hour')
                ->toArray();

            // Fill in missing hours
            $fullDistribution = [];
            for ($h = 5; $h <= 23; $h++) {
                $fullDistribution[] = [
                    'hour' => sprintf('%02d:00', $h),
                    'count' => $distribution[$h] ?? 0,
                ];
            }

            return $fullDistribution;
        });
    }

    /**
     * Get member statistics
     */
    public function getMemberStats(int $gymId): array
    {
        $cacheKey = "member_stats_{$gymId}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId) {
            $totalMembers = User::where('gym_id', $gymId)
                ->where('role', 'member')
                ->where('is_active', true)
                ->count();

            $newThisMonth = User::where('gym_id', $gymId)
                ->where('role', 'member')
                ->whereMonth('created_at', now()->month)
                ->whereYear('created_at', now()->year)
                ->count();

            $activeMemberships = Membership::forGym($gymId)->active()->count();

            $churnedThisMonth = Membership::forGym($gymId)
                ->where('status', 'cancelled')
                ->whereMonth('cancelled_at', now()->month)
                ->count();

            $churnRate = $activeMemberships > 0
                ? round(($churnedThisMonth / $activeMemberships) * 100, 2)
                : 0;

            return [
                'total_members' => $totalMembers,
                'active_memberships' => $activeMemberships,
                'new_this_month' => $newThisMonth,
                'churned_this_month' => $churnedThisMonth,
                'churn_rate' => $churnRate,
                'growth' => $newThisMonth - $churnedThisMonth,
            ];
        });
    }

    /**
     * Get revenue statistics
     */
    public function getRevenueStats(int $gymId, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $from = $from ?? now()->startOfMonth();
        $to = $to ?? now();
        $cacheKey = "revenue_stats_{$gymId}_{$from->format('Y-m-d')}_{$to->format('Y-m-d')}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId, $from, $to) {
            $currentPeriod = Payment::forGym($gymId)
                ->successful()
                ->whereBetween('processed_at', [$from, $to]);

            $totalRevenue = $currentPeriod->sum('amount') - $currentPeriod->sum('refund_amount');

            // Previous period for comparison
            $periodLength = $from->diffInDays($to);
            $previousFrom = $from->copy()->subDays($periodLength);
            $previousTo = $from->copy()->subDay();

            $previousRevenue = Payment::forGym($gymId)
                ->successful()
                ->whereBetween('processed_at', [$previousFrom, $previousTo])
                ->sum('amount');

            $growth = $previousRevenue > 0
                ? round((($totalRevenue - $previousRevenue) / $previousRevenue) * 100, 1)
                : 0;

            // Revenue by source
            $membershipRevenue = Payment::forGym($gymId)
                ->successful()
                ->whereNotNull('membership_id')
                ->whereBetween('processed_at', [$from, $to])
                ->sum('amount');

            $transactionRevenue = Payment::forGym($gymId)
                ->successful()
                ->whereNotNull('transaction_id')
                ->whereNull('membership_id')
                ->whereBetween('processed_at', [$from, $to])
                ->sum('amount');

            return [
                'total_revenue' => $totalRevenue,
                'previous_period' => $previousRevenue,
                'growth_percentage' => $growth,
                'membership_revenue' => $membershipRevenue,
                'transaction_revenue' => $transactionRevenue,
                'mrr' => $this->calculateMRR($gymId),
                'pending_payments' => Payment::forGym($gymId)->pending()->sum('amount'),
            ];
        });
    }

    /**
     * Get check-in statistics
     */
    public function getCheckInStats(int $gymId): array
    {
        $cacheKey = "checkin_stats_{$gymId}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId) {
            $today = CheckIn::forGym($gymId)->successful()->today()->count();
            $thisWeek = CheckIn::forGym($gymId)
                ->successful()
                ->whereBetween('checked_in_at', [now()->startOfWeek(), now()])
                ->count();

            $currentOccupancy = $this->peopleOnSite($gymId);

            // Peak hours analysis
            $peakHours = CheckIn::forGym($gymId)
                ->successful()
                ->whereBetween('checked_in_at', [now()->subDays(30), now()])
                ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as count')
                ->groupBy('hour')
                ->orderByDesc('count')
                ->limit(3)
                ->pluck('count', 'hour')
                ->toArray();

            // Average duration
            $avgDuration = CheckIn::forGym($gymId)
                ->whereNotNull('duration_minutes')
                ->whereBetween('checked_in_at', [now()->subDays(30), now()])
                ->avg('duration_minutes');

            return [
                'today' => $today,
                'this_week' => $thisWeek,
                'current_occupancy' => $currentOccupancy,
                'peak_hours' => $peakHours,
                'average_duration_minutes' => round($avgDuration ?? 0),
            ];
        });
    }

    /**
     * Get class statistics
     */
    public function getClassStats(int $gymId): array
    {
        $cacheKey = "class_stats_{$gymId}";

        return $this->rememberCache(['reporting'], $cacheKey, 600, function () use ($gymId) {
            $upcomingClasses = DB::table('class_schedules')
                ->where('gym_id', $gymId)
                ->where('starts_at', '>', now())
                ->where('starts_at', '<', now()->addWeek())
                ->count();

            $thisWeekBookings = ClassBooking::forGym($gymId)
                ->whereHas('classSchedule', function ($q) {
                    $q->whereBetween('starts_at', [now()->startOfWeek(), now()->endOfWeek()]);
                })
                ->whereIn('status', ['confirmed', 'attended'])
                ->count();

            $attendanceRate = ClassBooking::forGym($gymId)
                ->whereHas('classSchedule', function ($q) {
                    $q->where('starts_at', '<', now())
                      ->where('starts_at', '>=', now()->subDays(30));
                })
                ->selectRaw('
                    SUM(CASE WHEN status = "attended" THEN 1 ELSE 0 END) as attended,
                    COUNT(*) as total
                ')
                ->first();

            $rate = $attendanceRate && $attendanceRate->total > 0
                ? round(($attendanceRate->attended / $attendanceRate->total) * 100, 1)
                : 0;

            return [
                'upcoming_classes' => $upcomingClasses,
                'this_week_bookings' => $thisWeekBookings,
                'attendance_rate' => $rate,
            ];
        });
    }

    /**
     * Generate revenue report
     */
    public function generateRevenueReport(int $gymId, Carbon $from, Carbon $to): array
    {
        $cacheKey = "revenue_report_{$gymId}_{$from->format('Y-m-d')}_{$to->format('Y-m-d')}";

        return $this->rememberCache(['reporting'], $cacheKey, 1800, function () use ($gymId, $from, $to) {
            // Daily breakdown
            $daily = Payment::forGym($gymId)
                ->successful()
                ->whereBetween('processed_at', [$from, $to])
                ->selectRaw('DATE(processed_at) as date, SUM(amount - COALESCE(refund_amount, 0)) as revenue')
                ->groupBy('date')
                ->orderBy('date')
                ->pluck('revenue', 'date')
                ->toArray();

            // Fill in missing dates with zero
            $allDates = [];
            $current = $from->copy();
            while ($current <= $to) {
                $dateStr = $current->toDateString();
                $allDates[$dateStr] = $daily[$dateStr] ?? 0;
                $current->addDay();
            }

            // By payment method
            $byMethod = Payment::forGym($gymId)
                ->successful()
                ->whereBetween('processed_at', [$from, $to])
                ->selectRaw('payment_method, COUNT(*) as count, SUM(amount) as total')
                ->groupBy('payment_method')
                ->get()
                ->keyBy('payment_method')
                ->toArray();

            // Top revenue sources
            $topMembers = Payment::forGym($gymId)
                ->successful()
                ->whereBetween('processed_at', [$from, $to])
                ->whereNotNull('user_id')
                ->selectRaw('user_id, SUM(amount) as total')
                ->groupBy('user_id')
                ->orderByDesc('total')
                ->limit(10)
                ->with('user:id,name,email')
                ->get();

            return [
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ],
                'summary' => [
                    'total_revenue' => array_sum($allDates),
                    'transaction_count' => Payment::forGym($gymId)
                        ->successful()
                        ->whereBetween('processed_at', [$from, $to])
                        ->count(),
                    'average_transaction' => count($allDates) > 0
                        ? array_sum($allDates) / count(array_filter($allDates))
                        : 0,
                ],
                'daily_breakdown' => $allDates,
                'by_payment_method' => $byMethod,
                'top_members' => $topMembers,
            ];
        });
    }

    /**
     * Generate membership report
     */
    public function generateMembershipReport(int $gymId, Carbon $from, Carbon $to): array
    {
        $cacheKey = "membership_report_{$gymId}_{$from->format('Y-m-d')}_{$to->format('Y-m-d')}";

        return $this->rememberCache(['reporting'], $cacheKey, 1800, function () use ($gymId, $from, $to) {
            // New memberships
            $newMemberships = Membership::forGym($gymId)
                ->whereBetween('created_at', [$from, $to])
                ->count();

            // Cancellations
            $cancellations = Membership::forGym($gymId)
                ->whereBetween('cancelled_at', [$from, $to])
                ->count();

            // By plan
            $byPlan = Membership::forGym($gymId)
                ->active()
                ->selectRaw('membership_plan_id, COUNT(*) as count')
                ->groupBy('membership_plan_id')
                ->with('membershipPlan:id,name,price')
                ->get();

            // Retention by cohort
            $cohorts = [];
            for ($i = 0; $i < 6; $i++) {
                $cohortMonth = now()->subMonths($i);
                $cohortStart = $cohortMonth->copy()->startOfMonth();
                $cohortEnd = $cohortMonth->copy()->endOfMonth();

                $newInCohort = Membership::forGym($gymId)
                    ->whereBetween('created_at', [$cohortStart, $cohortEnd])
                    ->count();

                $stillActive = Membership::forGym($gymId)
                    ->whereBetween('created_at', [$cohortStart, $cohortEnd])
                    ->active()
                    ->count();

                $cohorts[$cohortMonth->format('Y-m')] = [
                    'new' => $newInCohort,
                    'retained' => $stillActive,
                    'retention_rate' => $newInCohort > 0
                        ? round(($stillActive / $newInCohort) * 100, 1)
                        : 0,
                ];
            }

            return [
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ],
                'summary' => [
                    'new_memberships' => $newMemberships,
                    'cancellations' => $cancellations,
                    'net_growth' => $newMemberships - $cancellations,
                    'total_active' => Membership::forGym($gymId)->active()->count(),
                ],
                'by_plan' => $byPlan,
                'cohort_retention' => $cohorts,
            ];
        });
    }

    /**
     * Generate attendance report
     */
    public function generateAttendanceReport(int $gymId, Carbon $from, Carbon $to): array
    {
        $cacheKey = "attendance_report_{$gymId}_{$from->format('Y-m-d')}_{$to->format('Y-m-d')}";

        return $this->rememberCache(['reporting'], $cacheKey, 1800, function () use ($gymId, $from, $to) {
            // Total check-ins
            $totalCheckIns = CheckIn::forGym($gymId)
                ->whereBetween('checked_in_at', [$from, $to])
                ->count();

            // Unique members
            $uniqueMembers = CheckIn::forGym($gymId)
                ->whereBetween('checked_in_at', [$from, $to])
                ->whereNotNull('user_id')
                ->distinct('user_id')
                ->count('user_id');

            // By day of week
            $byDayOfWeek = CheckIn::forGym($gymId)
                ->whereBetween('checked_in_at', [$from, $to])
                ->selectRaw('DAYOFWEEK(checked_in_at) as day_num, DAYNAME(checked_in_at) as day_name, COUNT(*) as count')
                ->groupBy('day_num', 'day_name')
                ->orderBy('day_num')
                ->pluck('count', 'day_name')
                ->toArray();

            // By hour
            $byHour = CheckIn::forGym($gymId)
                ->whereBetween('checked_in_at', [$from, $to])
                ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as count')
                ->groupBy('hour')
                ->orderBy('hour')
                ->pluck('count', 'hour')
                ->toArray();

            // Most active members
            $mostActive = CheckIn::forGym($gymId)
                ->whereBetween('checked_in_at', [$from, $to])
                ->whereNotNull('user_id')
                ->selectRaw('user_id, COUNT(*) as visit_count')
                ->groupBy('user_id')
                ->orderByDesc('visit_count')
                ->limit(20)
                ->with('user:id,name,email')
                ->get();

            return [
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ],
                'summary' => [
                    'total_check_ins' => $totalCheckIns,
                    'unique_members' => $uniqueMembers,
                    'average_per_day' => $from->diffInDays($to) > 0
                        ? round($totalCheckIns / $from->diffInDays($to), 1)
                        : $totalCheckIns,
                ],
                'by_day_of_week' => $byDayOfWeek,
                'by_hour' => $byHour,
                'most_active_members' => $mostActive,
            ];
        });
    }

    /**
     * Generate feedback report
     */
    public function generateFeedbackReport(int $gymId, Carbon $from, Carbon $to): array
    {
        $cacheKey = "feedback_report_{$gymId}_{$from->format('Y-m-d')}_{$to->format('Y-m-d')}";

        return $this->rememberCache(['reporting'], $cacheKey, 1800, function () use ($gymId, $from, $to) {
            $feedback = Feedback::forGym($gymId)
                ->whereBetween('created_at', [$from, $to]);

            $total = (clone $feedback)->count();
            $avgRating = (clone $feedback)->whereNotNull('rating')->avg('rating');

            $byType = (clone $feedback)
                ->selectRaw('feedback_type, COUNT(*) as count')
                ->groupBy('feedback_type')
                ->pluck('count', 'feedback_type')
                ->toArray();

            $byCategory = (clone $feedback)
                ->selectRaw('category, COUNT(*) as count')
                ->groupBy('category')
                ->pluck('count', 'category')
                ->toArray();

            $byRating = (clone $feedback)
                ->whereNotNull('rating')
                ->selectRaw('rating, COUNT(*) as count')
                ->groupBy('rating')
                ->pluck('count', 'rating')
                ->toArray();

            $unresolvedCount = Feedback::forGym($gymId)->unresolved()->count();
            $avgResolutionTime = Feedback::averageResolutionTimeForGym($gymId);

            return [
                'period' => [
                    'from' => $from->toDateString(),
                    'to' => $to->toDateString(),
                ],
                'summary' => [
                    'total_feedback' => $total,
                    'average_rating' => $avgRating ? round($avgRating, 1) : null,
                    'unresolved_count' => $unresolvedCount,
                    'avg_resolution_hours' => $avgResolutionTime ? round($avgResolutionTime, 1) : null,
                ],
                'by_type' => $byType,
                'by_category' => $byCategory,
                'rating_distribution' => $byRating,
                'nps_score' => Feedback::npsScoreForGym($gymId, $from),
            ];
        });
    }

    /**
     * Calculate Monthly Recurring Revenue
     */
    public function calculateMRR(int $gymId): float
    {
        return Membership::forGym($gymId)
            ->active()
            ->where('auto_renew', true)
            ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
            ->sum('membership_plans.price');
    }

    /**
     * Export report data to array (for CSV/Excel export)
     */
    public function exportReportData(string $reportType, int $gymId, Carbon $from, Carbon $to): array
    {
        return match($reportType) {
            'revenue' => $this->generateRevenueReport($gymId, $from, $to),
            'membership' => $this->generateMembershipReport($gymId, $from, $to),
            'attendance' => $this->generateAttendanceReport($gymId, $from, $to),
            'feedback' => $this->generateFeedbackReport($gymId, $from, $to),
            default => throw new \InvalidArgumentException("Unknown report type: {$reportType}"),
        };
    }
}
