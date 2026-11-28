<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use App\Models\CheckIn;
use App\Models\Payment;
use App\Models\Membership;
use App\Models\ClassBooking;
use App\Models\ClassSchedule;
use App\Models\Transaction;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Carbon\Carbon;
use Carbon\CarbonPeriod;

/**
 * Analytics Service
 * 
 * Per spec: Provides analytics for gym owners
 * - Churn analysis: Member retention and cancellation trends
 * - Revenue analysis: Income tracking and projections
 * - Demand analysis: Peak hours, popular classes, capacity planning
 */
class AnalyticsService
{
    /**
     * Get comprehensive dashboard analytics for a gym.
     */
    public function getDashboardStats(Gym $gym, ?Carbon $from = null, ?Carbon $to = null): array
    {
        $from = $from ?? now()->startOfMonth();
        $to = $to ?? now();

        return Cache::tags(['analytics'])->remember(
            "analytics:dashboard:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}",
            300, // 5 minutes
            fn () => [
                'overview' => $this->getOverview($gym),
                'revenue' => $this->getRevenueAnalytics($gym, $from, $to),
                'attendance' => $this->getAttendanceAnalytics($gym, $from, $to),
                'memberships' => $this->getMembershipAnalytics($gym, $from, $to),
                'classes' => $this->getClassAnalytics($gym, $from, $to),
            ]
        );
    }

    /**
     * Get current overview snapshot.
     */
    public function getOverview(Gym $gym): array
    {
        $cacheKey = "analytics:overview:{$gym->id}";

        return Cache::tags(['analytics'])->remember($cacheKey, 300, function () use ($gym) {
            return [
                'active_members' => Membership::where('gym_id', $gym->id)
                    ->where('status', 'active')
                    ->whereNull('cancelled_at')
                    ->count(),

                'today_check_ins' => CheckIn::where('gym_id', $gym->id)
                    ->whereDate('checked_in_at', now()->toDateString())
                    ->count(),

                'currently_checked_in' => CheckIn::where('gym_id', $gym->id)
                    ->whereDate('checked_in_at', now()->toDateString())
                    ->whereNull('checked_out_at')
                    ->distinct('user_id')
                    ->count('user_id'),

                'monthly_revenue' => Payment::where('gym_id', $gym->id)
                    ->where('status', 'succeeded')
                    ->whereMonth('created_at', now()->month)
                    ->whereYear('created_at', now()->year)
                    ->sum('amount'),

                'pending_payments' => Payment::where('gym_id', $gym->id)
                    ->where('status', 'pending')
                    ->count(),

                'upcoming_classes_today' => ClassSchedule::where('gym_id', $gym->id)
                    ->whereDate('starts_at', now()->toDateString())
                    ->where('starts_at', '>', now())
                    ->count(),

                'dormant_members' => Membership::where('gym_id', $gym->id)
                    ->whereNotNull('dormant_at')
                    ->whereNull('cancelled_at')
                    ->count(),
            ];
        });
    }

    /**
     * Revenue analytics with trends.
     */
    public function getRevenueAnalytics(Gym $gym, Carbon $from, Carbon $to): array
    {
        $cacheKey = "analytics:revenue:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}";

        return Cache::tags(['analytics'])->remember($cacheKey, 600, function () use ($gym, $from, $to) {
            // Daily revenue for the period
            $dailyRevenue = Payment::where('gym_id', $gym->id)
                ->where('status', 'succeeded')
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw('DATE(created_at) as date, SUM(amount) as total, COUNT(*) as count')
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->keyBy('date')
                ->toArray();

            // Fill in missing dates with zero
            $period = CarbonPeriod::create($from, $to);
            $revenue = [];
            foreach ($period as $date) {
                $dateStr = $date->format('Y-m-d');
                $revenue[$dateStr] = [
                    'date' => $dateStr,
                    'total' => $dailyRevenue[$dateStr]['total'] ?? 0,
                    'count' => $dailyRevenue[$dateStr]['count'] ?? 0,
                ];
            }

            // Revenue by source
            $revenueBySource = Payment::where('gym_id', $gym->id)
                ->where('status', 'succeeded')
                ->whereBetween('created_at', [$from, $to])
                ->selectRaw("
                    CASE
                        WHEN membership_id IS NOT NULL THEN 'memberships'
                        ELSE 'other'
                    END as source,
                    SUM(amount) as total
                ")
                ->groupBy('source')
                ->pluck('total', 'source')
                ->toArray();

            // Add POS revenue
            $posRevenue = Transaction::where('gym_id', $gym->id)
                ->where('status', 'completed')
                ->whereBetween('created_at', [$from, $to])
                ->sum('total');
            $revenueBySource['pos'] = $posRevenue;

            // Calculate totals
            $totalRevenue = array_sum(array_column($revenue, 'total')) + $posRevenue;
            $previousPeriodDays = $from->diffInDays($to);
            $previousFrom = $from->copy()->subDays($previousPeriodDays);
            $previousTo = $from->copy()->subDay();

            $previousRevenue = Payment::where('gym_id', $gym->id)
                ->where('status', 'succeeded')
                ->whereBetween('created_at', [$previousFrom, $previousTo])
                ->sum('amount');

            $growthPercent = $previousRevenue > 0
                ? round(($totalRevenue - $previousRevenue) / $previousRevenue * 100, 1)
                : 0;

            return [
                'total' => $totalRevenue,
                'daily' => array_values($revenue),
                'by_source' => $revenueBySource,
                'growth_percent' => $growthPercent,
                'average_transaction' => $totalRevenue > 0
                    ? round($totalRevenue / max(1, array_sum(array_column($revenue, 'count'))), 2)
                    : 0,
            ];
        });
    }

    /**
     * Attendance analytics with peak hours.
     */
    public function getAttendanceAnalytics(Gym $gym, Carbon $from, Carbon $to): array
    {
        $cacheKey = "analytics:attendance:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}";

        return Cache::tags(['analytics'])->remember($cacheKey, 600, function () use ($gym, $from, $to) {
            // Daily check-ins
            $dailyCheckIns = CheckIn::where('gym_id', $gym->id)
                ->whereBetween('checked_in_at', [$from, $to])
                ->selectRaw('DATE(checked_in_at) as date, COUNT(*) as count')
                ->groupBy('date')
                ->orderBy('date')
                ->get()
                ->keyBy('date')
                ->toArray();

            // Fill in missing dates
            $period = CarbonPeriod::create($from, $to);
            $daily = [];
            foreach ($period as $date) {
                $dateStr = $date->format('Y-m-d');
                $daily[$dateStr] = [
                    'date' => $dateStr,
                    'count' => $dailyCheckIns[$dateStr]['count'] ?? 0,
                    'day_name' => $date->format('D'),
                ];
            }

            // Peak hours analysis
            $hourlyStats = CheckIn::where('gym_id', $gym->id)
                ->whereBetween('checked_in_at', [$from, $to])
                ->selectRaw('HOUR(checked_in_at) as hour, COUNT(*) as count')
                ->groupBy('hour')
                ->orderBy('hour')
                ->pluck('count', 'hour')
                ->toArray();

            // Fill in all 24 hours
            $peakHours = [];
            for ($h = 0; $h < 24; $h++) {
                $peakHours[$h] = $hourlyStats[$h] ?? 0;
            }

            // Day of week analysis
            $dayOfWeekStats = CheckIn::where('gym_id', $gym->id)
                ->whereBetween('checked_in_at', [$from, $to])
                ->selectRaw('DAYOFWEEK(checked_in_at) as dow, COUNT(*) as count')
                ->groupBy('dow')
                ->pluck('count', 'dow')
                ->toArray();

            $dayNames = ['', 'Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];
            $byDayOfWeek = [];
            for ($d = 1; $d <= 7; $d++) {
                $byDayOfWeek[$dayNames[$d]] = $dayOfWeekStats[$d] ?? 0;
            }

            // Average duration
            $avgDuration = CheckIn::where('gym_id', $gym->id)
                ->whereBetween('checked_in_at', [$from, $to])
                ->whereNotNull('duration_minutes')
                ->avg('duration_minutes');

            return [
                'total_check_ins' => array_sum(array_column($daily, 'count')),
                'daily' => array_values($daily),
                'peak_hours' => $peakHours,
                'by_day_of_week' => $byDayOfWeek,
                'average_duration_minutes' => round($avgDuration ?? 0),
                'busiest_hour' => array_search(max($peakHours), $peakHours),
                'busiest_day' => array_search(max($byDayOfWeek), $byDayOfWeek),
            ];
        });
    }

    /**
     * Membership analytics with churn analysis.
     */
    public function getMembershipAnalytics(Gym $gym, Carbon $from, Carbon $to): array
    {
        $cacheKey = "analytics:membership:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}";

        return Cache::tags(['analytics'])->remember($cacheKey, 600, function () use ($gym, $from, $to) {
            // New memberships
            $newMemberships = Membership::where('gym_id', $gym->id)
                ->whereBetween('created_at', [$from, $to])
                ->count();

            // Cancellations
            $cancellations = Membership::where('gym_id', $gym->id)
                ->whereBetween('cancelled_at', [$from, $to])
                ->count();

            // Active at start of period
            $activeAtStart = Membership::where('gym_id', $gym->id)
                ->where('created_at', '<', $from)
                ->where(function ($q) use ($from) {
                    $q->whereNull('cancelled_at')
                        ->orWhere('cancelled_at', '>=', $from);
                })
                ->count();

            // Churn rate
            $churnRate = $activeAtStart > 0
                ? round($cancellations / $activeAtStart * 100, 2)
                : 0;

            // Retention rate
            $retentionRate = 100 - $churnRate;

            // Membership by plan
            $byPlan = Membership::where('gym_id', $gym->id)
                ->where('status', 'active')
                ->whereNull('cancelled_at')
                ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
                ->selectRaw('membership_plans.name as plan_name, COUNT(*) as count')
                ->groupBy('membership_plans.name')
                ->pluck('count', 'plan_name')
                ->toArray();

            // Cancellation reasons
            $cancellationReasons = Membership::where('gym_id', $gym->id)
                ->whereBetween('cancelled_at', [$from, $to])
                ->whereNotNull('cancellation_reason')
                ->selectRaw('cancellation_reason, COUNT(*) as count')
                ->groupBy('cancellation_reason')
                ->pluck('count', 'cancellation_reason')
                ->toArray();

            // Average membership duration (for cancelled ones)
            $avgDuration = Membership::where('gym_id', $gym->id)
                ->whereNotNull('cancelled_at')
                ->selectRaw('AVG(DATEDIFF(cancelled_at, start_date)) as avg_days')
                ->value('avg_days');

            return [
                'total_active' => Membership::where('gym_id', $gym->id)
                    ->where('status', 'active')
                    ->whereNull('cancelled_at')
                    ->count(),
                'new_memberships' => $newMemberships,
                'cancellations' => $cancellations,
                'churn_rate' => $churnRate,
                'retention_rate' => $retentionRate,
                'by_plan' => $byPlan,
                'cancellation_reasons' => $cancellationReasons,
                'average_duration_days' => round($avgDuration ?? 0),
                'net_growth' => $newMemberships - $cancellations,
            ];
        });
    }

    /**
     * Class analytics with demand analysis.
     */
    public function getClassAnalytics(Gym $gym, Carbon $from, Carbon $to): array
    {
        $cacheKey = "analytics:class:{$gym->id}:{$from->format('Y-m-d')}:{$to->format('Y-m-d')}";

        return Cache::tags(['analytics'])->remember($cacheKey, 600, function () use ($gym, $from, $to) {
            // Classes held
            $classesHeld = ClassSchedule::where('gym_id', $gym->id)
                ->whereBetween('starts_at', [$from, $to])
                ->whereIn('status', ['completed', 'scheduled'])
                ->count();

            // Total bookings
            $totalBookings = ClassBooking::whereHas('schedule', function ($q) use ($gym, $from, $to) {
                $q->where('gym_id', $gym->id)
                    ->whereBetween('starts_at', [$from, $to]);
            })->count();

            // Attendance rate
            $attendedBookings = ClassBooking::whereHas('schedule', function ($q) use ($gym, $from, $to) {
                $q->where('gym_id', $gym->id)
                    ->whereBetween('starts_at', [$from, $to]);
            })
                ->where('status', 'attended')
                ->count();

            $attendanceRate = $totalBookings > 0
                ? round($attendedBookings / $totalBookings * 100, 1)
                : 0;

            // Popular classes
            $popularClasses = ClassBooking::whereHas('schedule', function ($q) use ($gym, $from, $to) {
                $q->where('gym_id', $gym->id)
                    ->whereBetween('starts_at', [$from, $to]);
            })
                ->join('class_schedules', 'class_bookings.class_schedule_id', '=', 'class_schedules.id')
                ->join('gym_classes', 'class_schedules.gym_class_id', '=', 'gym_classes.id')
                ->selectRaw('gym_classes.name as class_name, COUNT(*) as bookings')
                ->groupBy('gym_classes.name')
                ->orderByDesc('bookings')
                ->limit(10)
                ->pluck('bookings', 'class_name')
                ->toArray();

            // Average capacity utilization
            $utilization = ClassSchedule::where('gym_id', $gym->id)
                ->whereBetween('starts_at', [$from, $to])
                ->where('capacity', '>', 0)
                ->selectRaw('AVG((SELECT COUNT(*) FROM class_bookings WHERE class_bookings.class_schedule_id = class_schedules.id AND class_bookings.status IN ("confirmed", "attended")) / capacity * 100) as avg_utilization')
                ->value('avg_utilization');

            // Waitlist stats
            $waitlistCount = ClassBooking::whereHas('schedule', function ($q) use ($gym, $from, $to) {
                $q->where('gym_id', $gym->id)
                    ->whereBetween('starts_at', [$from, $to]);
            })
                ->where('status', 'waitlisted')
                ->count();

            return [
                'classes_held' => $classesHeld,
                'total_bookings' => $totalBookings,
                'attended' => $attendedBookings,
                'attendance_rate' => $attendanceRate,
                'popular_classes' => $popularClasses,
                'average_utilization' => round($utilization ?? 0, 1),
                'waitlist_entries' => $waitlistCount,
                'no_shows' => ClassBooking::whereHas('schedule', function ($q) use ($gym, $from, $to) {
                    $q->where('gym_id', $gym->id)
                        ->whereBetween('starts_at', [$from, $to]);
                })
                    ->where('status', 'no_show')
                    ->count(),
            ];
        });
    }

    /**
     * Generate monthly projection based on current trends.
     */
    public function getRevenueProjection(Gym $gym): array
    {
        $cacheKey = "analytics:projection:{$gym->id}";

        return Cache::tags(['analytics'])->remember($cacheKey, 600, function () use ($gym) {
            $currentMonth = now()->startOfMonth();
            $daysPassed = now()->day;
            $totalDays = now()->daysInMonth;

            // Current month revenue so far
            $currentRevenue = Payment::where('gym_id', $gym->id)
                ->where('status', 'succeeded')
                ->where('created_at', '>=', $currentMonth)
                ->sum('amount');

            // Projected monthly revenue
            $dailyAverage = $daysPassed > 0 ? $currentRevenue / $daysPassed : 0;
            $projected = $dailyAverage * $totalDays;

            // Last month comparison
            $lastMonth = now()->subMonth();
            $lastMonthRevenue = Payment::where('gym_id', $gym->id)
                ->where('status', 'succeeded')
                ->whereMonth('created_at', $lastMonth->month)
                ->whereYear('created_at', $lastMonth->year)
                ->sum('amount');

            return [
                'current' => $currentRevenue,
                'projected' => round($projected, 2),
                'last_month' => $lastMonthRevenue,
                'daily_average' => round($dailyAverage, 2),
                'days_passed' => $daysPassed,
                'days_remaining' => $totalDays - $daysPassed,
                'on_track' => $projected >= $lastMonthRevenue,
            ];
        });
    }
}