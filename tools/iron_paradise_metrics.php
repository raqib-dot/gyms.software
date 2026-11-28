<?php

declare(strict_types=1);

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/../vendor/autoload.php';
$app = require __DIR__ . '/../bootstrap/app.php';

/** @var Kernel $kernel */
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();

$gym = Gym::query()->where('slug', 'iron-paradise-fitness')->firstOrFail();
$gymId = (int) $gym->id;
$now = Carbon::now();
$today = $now->copy()->startOfDay();
$yesterday = $today->copy()->subDay();
$thirtyDaysAgo = $now->copy()->subDays(30);
$twoHoursAgo = $now->copy()->subHours(2);

$memberCount = User::query()
    ->where('gym_id', $gymId)
    ->where('role', 'member')
    ->count();

$cancelledMemberships = Membership::query()
    ->where('gym_id', $gymId)
    ->where('status', 'cancelled')
    ->count();

$overdueMemberships = Membership::query()
    ->where('gym_id', $gymId)
    ->where('status', 'active')
    ->whereDate('next_billing_date', '<', $today)
    ->count();

$activeGoodStandingMemberships = Membership::query()
    ->where('gym_id', $gymId)
    ->where('status', 'active')
    ->whereDate('next_billing_date', '>=', $today)
    ->count();

$successfulCheckIns30d = CheckIn::query()
    ->where('gym_id', $gymId)
    ->where('status', 'success')
    ->where('checked_in_at', '>=', $thirtyDaysAgo);

$totalSuccessCheckIns30d = (clone $successfulCheckIns30d)->count();

$methodCounts = (clone $successfulCheckIns30d)
    ->selectRaw('check_in_method, COUNT(*) as total')
    ->groupBy('check_in_method')
    ->pluck('total', 'check_in_method');

$methodSummary = [
    'qr_code' => (int) ($methodCounts['qr_code'] ?? 0),
    'biometric' => (int) ($methodCounts['biometric'] ?? 0),
    'pin' => (int) ($methodCounts['pin'] ?? 0),
];

$methodPercentages = [
    'qr_code' => $totalSuccessCheckIns30d > 0 ? round(($methodSummary['qr_code'] / $totalSuccessCheckIns30d) * 100, 2) : 0.0,
    'biometric' => $totalSuccessCheckIns30d > 0 ? round(($methodSummary['biometric'] / $totalSuccessCheckIns30d) * 100, 2) : 0.0,
    'pin' => $totalSuccessCheckIns30d > 0 ? round(($methodSummary['pin'] / $totalSuccessCheckIns30d) * 100, 2) : 0.0,
];

$rushMorningCount = CheckIn::query()
    ->where('gym_id', $gymId)
    ->where('status', 'success')
    ->where('checked_in_at', '>=', $thirtyDaysAgo)
    ->whereRaw('HOUR(checked_in_at) BETWEEN 6 AND 9')
    ->count();

$rushEveningCount = CheckIn::query()
    ->where('gym_id', $gymId)
    ->where('status', 'success')
    ->where('checked_in_at', '>=', $thirtyDaysAgo)
    ->whereRaw('HOUR(checked_in_at) BETWEEN 17 AND 20')
    ->count();

$recentCheckIns2h = CheckIn::query()
    ->where('gym_id', $gymId)
    ->where('status', 'success')
    ->where('checked_in_at', '>=', $twoHoursAgo)
    ->count();

$failedPaymentsYesterdayToday = Payment::query()
    ->where('gym_id', $gymId)
    ->where('status', 'failed')
    ->whereDate('scheduled_date', '>=', $yesterday)
    ->whereDate('scheduled_date', '<=', $today)
    ->count();

$pendingPayments = Payment::query()
    ->where('gym_id', $gymId)
    ->where('status', 'pending')
    ->count();

$mrr = round(
    (float) Membership::query()
        ->where('memberships.gym_id', $gymId)
        ->where('memberships.status', 'active')
        ->where('memberships.auto_renew', true)
        ->join('membership_plans', 'memberships.membership_plan_id', '=', 'membership_plans.id')
        ->sum(DB::raw('membership_plans.price')),
    2
);

$output = [
    'gym' => [
        'id' => $gymId,
        'name' => $gym->name,
        'slug' => $gym->slug,
    ],
    'members' => [
        'total_members' => $memberCount,
        'active_good_standing' => $activeGoodStandingMemberships,
        'cancelled' => $cancelledMemberships,
        'overdue_active' => $overdueMemberships,
        'active_good_standing_pct' => $memberCount > 0 ? round(($activeGoodStandingMemberships / $memberCount) * 100, 2) : 0.0,
        'cancelled_pct' => $memberCount > 0 ? round(($cancelledMemberships / $memberCount) * 100, 2) : 0.0,
        'overdue_active_pct' => $memberCount > 0 ? round(($overdueMemberships / $memberCount) * 100, 2) : 0.0,
    ],
    'checkins_30_days' => [
        'successful_total' => $totalSuccessCheckIns30d,
        'method_counts' => $methodSummary,
        'method_percentages' => $methodPercentages,
        'rush_windows' => [
            'morning_06_09' => $rushMorningCount,
            'evening_17_20' => $rushEveningCount,
        ],
    ],
    'recent_activity' => [
        'successful_checkins_last_2_hours' => $recentCheckIns2h,
    ],
    'payments' => [
        'failed_yesterday_today' => $failedPaymentsYesterdayToday,
        'pending_total' => $pendingPayments,
    ],
    'revenue' => [
        'mrr' => $mrr,
    ],
    'generated_at' => $now->toIso8601String(),
];

echo json_encode($output, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES) . PHP_EOL;
