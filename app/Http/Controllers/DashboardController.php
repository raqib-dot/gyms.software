<?php

namespace App\Http\Controllers;

use App\Models\CheckIn;
use App\Models\Gym;
use App\Models\User;
use App\Models\Membership;
use App\Notifications\SupportTicketRepliedNotification;
use App\Services\ActivityHistoryService;
use App\Services\CheckInService;
use App\Services\MonitoringStationService;
use App\Services\ReportingService;
use App\Services\TenantContext;
use App\Support\CsvCell;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\View\View;

class DashboardController extends Controller
{
    public function __construct(
        protected ReportingService $reportingService,
        protected MonitoringStationService $monitoringStation
    ) {}

    /**
     * Display the main dashboard.
     */
    public function index(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        // Software admins keep the system-wide dashboard.
        if ($user->isSoftwareAdmin()) {
            return $this->softwareAdminDashboard();
        }

        if ($user->isMember()) {
            return redirect()->route('member.dashboard');
        }

        if ($user->isOnboarding()) {
            return redirect()->route('owner.onboarding.show');
        }

        if ($user->isPreOnboarding() && $user->hasCompletedOnboardingCheckout()) {
            return redirect()->route('register.awaiting-approval');
        }

        // Only a signup from the wizard belongs on the package step; it
        // answers 403 to an owner an admin made by hand.
        if ($user->isPreOnboarding() && !$user->hasCompletedOnboardingCheckout() && $user->hasVerifiedRegistrationEmail()) {
            return redirect()->route('register.packages.show');
        }

        return $this->ownerDashboard($request);
    }

    /**
     * Display the gym-owner/staff dashboard view (cards/charts/live feed).
     *
     * This is intentionally a separate action from `index()` because `/dashboard`
     * is now used as a legacy entrypoint that redirects to `/members`.
     */
    public function ownerDashboard(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        // Software admins should still see the system-wide dashboard.
        if ($user->isSoftwareAdmin()) {
            return $this->softwareAdminDashboard();
        }

        if ($user->isOnboarding()) {
            return redirect()->route('owner.onboarding.show');
        }

        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);

        // Get dashboard statistics
        $stats = $this->reportingService->getDashboardStats($gymId);

        // Get recent activity
        $recentActivity = $this->reportingService->getRecentActivity($gymId, 20);
        $recentTransactions = $this->reportingService->getRecentTransactions($gymId, 5);

        // Get chart data
        $checkInTrends = $this->reportingService->getCheckInTrends($gymId, 7);
        $revenueTrends = $this->reportingService->getRevenueTrends($gymId, 7);
        $membershipBreakdown = $this->reportingService->getMembershipBreakdown($gymId);
        $hourlyDistribution = $this->reportingService->getHourlyDistribution($gymId, 30);

        // Get upcoming classes
        $upcomingClasses = $this->reportingService->getUpcomingClasses($gymId);

        // Get alerts/notifications
        $alerts = $this->getAlerts($gymId, $user);

        $ownerDashboardPayload = $this->buildOwnerDashboardPayload(
            $gymId,
            $gymTimezone,
            $user,
            $stats,
            $recentActivity
        );

        return view('dashboard.index', compact(
            'stats',
            'recentActivity',
            'recentTransactions',
            'checkInTrends',
            'revenueTrends',
            'membershipBreakdown',
            'hourlyDistribution',
            'upcomingClasses',
            'alerts',
            'ownerDashboardPayload'
        ));
    }

    /**
     * Build the JSON props for the React gym-owner dashboard.
     *
     * Everything here is read from live gym data — the React island renders it and
     * then refreshes the live blocks from the polling endpoints listed in `routes`.
     */
    protected function buildOwnerDashboardPayload(
        int $gymId,
        string $gymTimezone,
        User $user,
        array $stats,
        Collection $recentActivity
    ): array {
        $gym = app()->bound('current_gym_model')
            ? app('current_gym_model')
            : $user->gym;

        $now = Carbon::now($gymTimezone);
        $today = $now->toDateString();

        // Coaches have no finance.view, so the payments pages answer 403 for
        // them. They get no revenue figures and no links to those pages; the
        // page leaves the revenue tile and chart out when this is false.
        $canViewFinance = $user->can('view-finance');

        $pulse = $this->reportingService->getOwnerPulse($gymId);
        $live = $this->reportingService->getLiveSnapshot($gymId);
        $momentum = $canViewFinance ? $this->reportingService->getRevenueMomentum($gymId, 7) : null;

        $classesToday = $this->buildDashboardClassPayload(
            $this->reportingService->getTodaysClasses($gymId, $gymTimezone),
            $gymTimezone
        );

        $currency = strtoupper(trim((string) ($gym->currency ?? ''))) ?: 'GBP';

        $money = static fn (string $key): ?float => $canViewFinance ? (float) ($stats[$key] ?? 0) : null;

        return [
            'gymId' => $gymId,
            'gymName' => $gym?->name ?? 'Gym',
            'ownerName' => $user->full_name ?? 'Gym Owner',
            'timezone' => $gymTimezone,
            'dateIso' => $now->toIso8601String(),
            'currency' => $currency,
            'locale' => 'en-GB',
            'canViewFinance' => $canViewFinance,
            'stats' => [
                'check_ins_today' => (int) ($stats['check_ins_today'] ?? 0),
                'check_ins_yesterday' => (int) ($stats['check_ins_yesterday'] ?? 0),
                'check_ins_change' => (float) ($stats['check_ins_change'] ?? 0),
                'active_members' => (int) ($stats['active_members'] ?? 0),
                'active_members_change' => (float) ($stats['active_members_change'] ?? 0),
                'new_members_this_month' => (int) ($stats['new_members_this_month'] ?? 0),
                'revenue_today' => $money('revenue_today'),
                'revenue_yesterday' => $money('revenue_yesterday'),
                'revenue_change' => $money('revenue_change'),
                'revenue_this_month' => $money('revenue_this_month'),
            ],
            'live' => $live,
            'pulse' => [
                [
                    'key' => 'pending_payments',
                    'icon' => 'payments',
                    'count' => (int) $pulse['pending_payments_count'],
                    'label' => 'payments',
                    'detail' => 'need confirmation',
                    'url' => $this->paymentsUrl($user, ['status' => 'pending']),
                ],
                [
                    'key' => 'low_stock',
                    'icon' => 'stock',
                    'count' => (int) $pulse['low_stock_count'],
                    'label' => 'products',
                    'detail' => 'running low',
                    // The staff till, with the shop in front of them. A gym
                    // whose package has no till is sent to billing by the
                    // route's own middleware, which says so plainly. Staff who
                    // cannot use the till get no link rather than a 403.
                    'url' => $this->tillProductsUrl($user),
                ],
                [
                    'key' => 'expiring_memberships',
                    'icon' => 'expiring',
                    'count' => (int) $pulse['expiring_memberships_count'],
                    'label' => 'memberships',
                    'detail' => 'expiring this week',
                    'url' => route('members.index', ['status' => 'expiring'], false),
                ],
            ],
            'revenueMomentum' => $momentum,
            'classesToday' => $classesToday,
            'attention' => $this->buildAttentionItems($pulse, $classesToday, $gym, $user),
            'liveActivity' => $this->buildLiveActivityPayload($recentActivity, $gymTimezone),
            'routes' => [
                'members' => route('members.index', [], false),
                'activeMembers' => route('members.index', ['status' => 'active'], false),
                'pulse' => route('dashboard.pulse', [], false),
                'checkInsToday' => route('dashboard.activity', [
                    'event' => 'check_in',
                    'from' => $today,
                    'to' => $today,
                ], false),
                'dashboardActivity' => route('dashboard.activity', [], false),
                'revenue' => $this->paymentsUrl($user),
                'pendingPayments' => $this->paymentsUrl($user, ['status' => 'pending']),
                // Front desk staff cannot open the class schedule, so they get
                // no link to it rather than one that answers 403.
                'classesSchedule' => $this->classScheduleUrl($user),
                'recentCheckIns' => route('dashboard.recent-check-ins', [], false),
                'chartDataBase' => route('dashboard.chart-data', ['type' => '__TYPE__'], false),
            ],
        ];
    }

    /**
     * Normalise class schedules for the dashboard payload.
     *
     * @param  Collection<int, \App\Models\ClassSchedule>  $upcomingClasses
     * @return list<array<string, mixed>>
     */
    protected function buildDashboardClassPayload(Collection $upcomingClasses, string $gymTimezone): array
    {
        $now = Carbon::now($gymTimezone);

        return $upcomingClasses
            ->map(function ($schedule) use ($gymTimezone, $now) {
                $startsAt = $this->toTimezoneCarbon($schedule->starts_at, $gymTimezone);
                $endsAt = $this->toTimezoneCarbon($schedule->ends_at, $gymTimezone);

                $capacity = (int) ($schedule->max_capacity ?? $schedule->gymClass?->max_capacity ?? 0);
                $bookedCount = (int) ($schedule->booked_count ?? 0);
                $availableSpots = (int) ($schedule->available_spots ?? max(0, $capacity - $bookedCount));

                $trainerName = trim(
                    ($schedule->trainer->first_name ?? '') . ' ' . ($schedule->trainer->last_name ?? '')
                );

                $durationMinutes = (int) ($schedule->duration_minutes ?? 0);
                if ($durationMinutes <= 0 && $startsAt && $endsAt) {
                    $durationMinutes = max(0, $startsAt->diffInMinutes($endsAt));
                }

                return [
                    'id' => $schedule->id,
                    'name' => $schedule->gymClass?->name ?? 'Class session',
                    'starts_at' => $startsAt?->toIso8601String(),
                    'time_label' => $startsAt?->format('H:i'),
                    'duration_minutes' => $durationMinutes,
                    'trainer' => $trainerName !== '' ? $this->shortenTrainerName($trainerName) : null,
                    'booked_count' => $bookedCount,
                    'max_capacity' => $capacity,
                    'available_spots' => $availableSpots,
                    'fill_percentage' => $capacity > 0
                        ? round(min(100, ($bookedCount / $capacity) * 100), 1)
                        : 0.0,
                    'has_started' => $startsAt !== null && $startsAt->lessThanOrEqualTo($now),
                ];
            })
            ->values()
            ->all();
    }

    /**
     * "Sarah Lightfoot" becomes "Sarah L." so class rows stay on one line.
     */
    protected function shortenTrainerName(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];

        if (count($parts) < 2) {
            return $parts[0] ?? $name;
        }

        return $parts[0] . ' ' . mb_strtoupper(mb_substr((string) end($parts), 0, 1)) . '.';
    }

    /**
     * The "Needs your attention" list — only items that currently have something in them.
     *
     * @param  list<array<string, mixed>>  $classesToday
     * @return list<array<string, mixed>>
     */
    protected function buildAttentionItems(array $pulse, array $classesToday, ?Gym $gym, User $user): array
    {
        $items = [];

        $pendingCount = (int) $pulse['pending_payments_count'];
        if ($pendingCount > 0) {
            $items[] = [
                'key' => 'pending_payments',
                'icon' => 'payments',
                'count' => $pendingCount,
                'title' => $pendingCount === 1 ? 'pending payment' : 'pending payments',
                'detail' => null,
                // The sum is a money figure, so only staff with finance
                // access see it; the others still see how many there are.
                'amount' => $user->can('view-finance') ? (float) $pulse['pending_payments_amount'] : null,
                'amount_suffix' => 'awaiting confirmation',
                'url' => $this->paymentsUrl($user, ['status' => 'pending']),
            ];
        }

        $lowStockCount = (int) $pulse['low_stock_count'];
        if ($lowStockCount > 0) {
            $names = collect($pulse['low_stock_products'])->pluck('name')->take(3)->all();

            $items[] = [
                'key' => 'low_stock',
                'icon' => 'stock',
                'count' => $lowStockCount,
                'title' => $lowStockCount === 1 ? 'product running low' : 'products running low',
                'detail' => implode(', ', $names),
                'amount' => null,
                'amount_suffix' => null,
                'url' => $this->tillProductsUrl($user),
            ];
        }

        // Surface the fullest class still to come once it is close to selling out —
        // a class that already started is not something the owner can act on.
        $almostFull = collect($classesToday)
            ->filter(fn (array $class): bool => !$class['has_started']
                && $class['fill_percentage'] >= 80
                && $class['available_spots'] > 0)
            ->sortByDesc('fill_percentage')
            ->first();

        if ($almostFull) {
            $spaces = (int) $almostFull['available_spots'];

            $items[] = [
                'key' => 'class_almost_full',
                'icon' => 'class',
                'count' => null,
                'title' => $almostFull['name'] . ' class almost full',
                'detail' => sprintf(
                    '%d %s left for %s today',
                    $spaces,
                    $spaces === 1 ? 'space' : 'spaces',
                    $almostFull['time_label'] ?? 'the next session'
                ),
                'amount' => null,
                'amount_suffix' => null,
                'url' => $this->classScheduleUrl($user),
            ];
        }

        $expiringCount = (int) $pulse['expiring_memberships_count'];
        if ($expiringCount > 0) {
            $items[] = [
                'key' => 'expiring_memberships',
                'icon' => 'expiring',
                'count' => $expiringCount,
                'title' => $expiringCount === 1 ? 'membership expiring' : 'memberships expiring',
                'detail' => 'In the next 7 days',
                'amount' => null,
                'amount_suffix' => null,
                'url' => route('members.index', ['status' => 'expiring'], false),
            ];
        }

        if ($user->isGymOwner()) {
            $unreadSupportReplies = $user->unreadNotifications()
                ->where('type', SupportTicketRepliedNotification::class)
                ->count();

            if ($unreadSupportReplies > 0) {
                $items[] = [
                    'key' => 'support_replies',
                    'icon' => 'support',
                    'count' => $unreadSupportReplies,
                    'title' => $unreadSupportReplies === 1
                        ? 'unread support reply'
                        : 'unread support replies',
                    'detail' => 'From the support team',
                    'amount' => null,
                    'amount_suffix' => null,
                    'url' => route('support-tickets.index', [], false),
                ];
            }
        }

        return $items;
    }

    /**
     * The shop's product list, for staff allowed to use the till. Not the till
     * itself: that opens from the POS app or its terminal link only. The /pos
     * routes need process-epos, so a coach would only get a 403.
     */
    private function tillProductsUrl(User $user): ?string
    {
        return $user->can('process-epos')
            ? route('pos.products.index', [], false)
            : null;
    }

    /**
     * The payments list, for staff allowed to see the gym's money. The
     * /payments routes need view-finance, so a coach would only get a 403.
     *
     * @param  array<string, string>  $query
     */
    private function paymentsUrl(User $user, array $query = [], bool $absolute = false): ?string
    {
        return $user->can('view-finance')
            ? route('payments.index', $query, $absolute)
            : null;
    }

    /**
     * The class schedule, for staff allowed to manage classes. The schedule
     * page checks manage-classes, so front desk staff would only get a 403.
     */
    private function classScheduleUrl(User $user): ?string
    {
        return $user->can('manage-classes')
            ? route('classes.schedule', [], false)
            : null;
    }

    /**
     * Rows for the "Live activity" table.
     *
     * @param  Collection<int, array{event_type?: string, event_at?: mixed, check_in?: CheckIn}>  $recentActivity
     * @return list<array<string, mixed>>
     */
    protected function buildLiveActivityPayload(Collection $recentActivity, string $gymTimezone): array
    {
        return $recentActivity
            ->map(function (array $event) use ($gymTimezone): ?array {
                /** @var CheckIn|null $checkIn */
                $checkIn = $event['check_in'] ?? null;
                if (!$checkIn) {
                    return null;
                }

                $type = (string) ($event['event_type'] ?? 'check_in');
                $eventAt = $this->toTimezoneCarbon(
                    $event['event_at'] ?? ($checkIn->checked_in_at ?? $checkIn->created_at),
                    $gymTimezone
                );

                $member = $checkIn->user;
                $name = $member?->full_name
                    ?? ($checkIn->is_guest ? ($checkIn->guest_name ?? 'Guest') : 'Unknown');

                return [
                    'id' => $type . ':' . $checkIn->id,
                    'event_type' => $type,
                    'name' => $name,
                    'initials' => $this->deriveInitials((string) $name, $member),
                    'time' => $eventAt?->format('H:i'),
                    'event_at' => $eventAt?->toIso8601String(),
                    'entry' => $this->describeCheckInEntry($checkIn),
                    'failure_reason' => $checkIn->failure_reason_display,
                ];
            })
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Where the member came in: the door name if the terminal reports one,
     * otherwise the terminal id, otherwise the method they used.
     */
    protected function describeCheckInEntry(CheckIn $checkIn): string
    {
        $location = trim((string) ($checkIn->location ?? ''));
        if ($location !== '') {
            return $location;
        }

        $terminal = trim((string) ($checkIn->terminal_id ?? ''));
        if ($terminal !== '') {
            return $terminal;
        }

        $method = trim((string) ($checkIn->check_in_method ?? ''));
        if ($method === '') {
            return 'Unknown';
        }

        return ucfirst(str_replace('_', ' ', $method));
    }

    private function resolveGymId(Request $request): int
    {
        // Prefer TenantScope middleware resolution (supports linked-gym switching).
        if (app()->has('current_gym')) {
            $current = app('current_gym');
            if (is_numeric($current)) {
                return (int) $current;
            }

            if (is_object($current) && isset($current->id) && is_numeric($current->id)) {
                return (int) $current->id;
            }
        }

        $user = $request->user();
        if ($user && is_numeric($user->gym_id)) {
            return (int) $user->gym_id;
        }

        abort(403, 'User is not assigned to a gym.');
    }

    /**
     * Display the software admin dashboard.
     */
    protected function softwareAdminDashboard(): View
    {
        $user = auth()->user();

        $adminDashboardPayload = [
            'api' => [
                'dashboard' => '/api/super-admin/dashboard',
                'export' => '/api/super-admin/dashboard/export',
                'search' => '/api/super-admin/search',
                'notifications' => '/api/super-admin/notifications',
                'markAllNotificationsRead' => '/api/super-admin/notifications/mark-all-read',
                'adminNodes' => '/api/super-admin/admin-nodes',
                'topGyms' => '/api/super-admin/top-gyms',
                'activity' => '/api/super-admin/activity',
            ],
            'defaults' => [
                'from' => now()->subDays(29)->toDateString(),
                'to' => now()->toDateString(),
            ],
            'user' => [
                'name' => $user?->full_name,
                'role' => $user?->role,
                'roleLabel' => $user?->role_display,
                'initials' => $this->deriveInitials($user?->full_name ?? 'Software Admin'),
            ],
            'locale' => app()->getLocale(),
            'languages' => collect(config('localization.supported_locales', ['en']))
                ->filter(static fn ($code): bool => is_string($code) && trim($code) !== '')
                ->map(static fn (string $code): array => [
                    'code' => $code,
                    'label' => (string) (config('localization.locale_labels')[$code] ?? strtoupper($code)),
                ])
                ->values()
                ->all(),
            'localeUpdateUrl' => route('locale.update', absolute: false),
            'themeStorageKey' => 'gym-software-theme',
        ];

        return view('dashboard.admin', compact('adminDashboardPayload'));
    }

    /**
     * Get system alerts for the gym.
     */
    protected function getAlerts(?int $gymId, ?User $user = null): array
    {
        $alerts = [];

        // Check for expiring memberships. One set to rebill is not running
        // out, which is the rule the members list filters on.
        $expiringCount = \App\Models\Membership::where('gym_id', $gymId)
            ->where('status', 'active')
            ->where('auto_renew', false)
            ->whereBetween('end_date', [now(), now()->addDays(7)])
            ->count();

        if ($expiringCount > 0) {
            $alerts[] = [
                'type' => 'warning',
                'title' => 'Expiring Memberships',
                'message' => "{$expiringCount} membership(s) expiring in the next 7 days",
                'action_url' => route('members.index', ['status' => 'expiring']),
                'action_text' => 'View Members',
            ];
        }

        // Check for low stock products. Switched-off products are left out:
        // removing one that has sold only switches it off, and the till's
        // stock alerts never list it, so the owner could not find or clear it.
        $lowStockCount = \App\Models\Product::where('gym_id', $gymId)
            ->where('is_active', true)
            ->where('track_inventory', true)
            ->whereColumn('stock_quantity', '<=', 'low_stock_threshold')
            ->count();

        if ($lowStockCount > 0) {
            $alerts[] = [
                'type' => 'warning',
                'title' => 'Low Stock Alert',
                'message' => "{$lowStockCount} product(s) are running low on stock",
                // Only staff who can use the till get a link to its shop.
                'action_url' => $user?->can('process-epos')
                    ? route('pos.products.index')
                    : null,
                'action_text' => 'Open products',
            ];
        }

        // Check for pending payments
        $pendingPayments = \App\Models\Payment::whereHas('membership', function ($q) use ($gymId) {
                $q->where('gym_id', $gymId);
            })
            ->where('status', 'pending')
            ->count();

        if ($pendingPayments > 0) {
            $alerts[] = [
                'type' => 'info',
                'title' => 'Pending Payments',
                'message' => "{$pendingPayments} payment(s) pending confirmation",
                // Only staff who can open the payments list get a link to it.
                'action_url' => $user !== null ? $this->paymentsUrl($user, ['status' => 'pending'], true) : null,
                'action_text' => 'View Payments',
            ];
        }

        if ($user?->isGymOwner()) {
            $unreadSupportReplies = $user->unreadNotifications()
                ->where('type', SupportTicketRepliedNotification::class)
                ->count();

            if ($unreadSupportReplies > 0) {
                $replyLabel = $unreadSupportReplies === 1 ? 'reply' : 'replies';

                $alerts[] = [
                    'type' => 'info',
                    'title' => 'Unread Support Replies',
                    'message' => "{$unreadSupportReplies} unread ticket {$replyLabel}",
                    'action_url' => route('support-tickets.index'),
                    'action_text' => 'Open Support Tickets',
                ];
            }
        }

        // Check for members without a PIN code
        $noPinCount = \App\Models\User::where('gym_id', $gymId)
            ->where('role', 'member')
            ->whereNull('pin_code')
            ->count();

        if ($noPinCount > 0) {
            $alerts[] = [
                'type' => 'warning',
                'title' => 'Members Without PIN',
                'message' => "{$noPinCount} member(s) do not have a PIN code assigned for kiosk check-in",
                'action_url' => route('members.index'),
                'action_text' => 'View Members',
            ];
        }

        // Check for new feedback
        $newFeedback = \App\Models\Feedback::where('gym_id', $gymId)
            ->whereIn('status', ['pending', 'new'])
            ->count();

        if ($newFeedback > 0) {
            $alerts[] = [
                'type' => 'info',
                'title' => 'New Feedback',
                'message' => "{$newFeedback} new feedback item(s) awaiting review",
                'action_url' => route('feedback.index'),
                'action_text' => 'View Feedback',
            ];
        }

        return $alerts;
    }

    /**
     * Live monitoring station — real-time occupancy, check-in stream, device/integration health.
     */
    public function monitoring(Request $request): View|RedirectResponse
    {
        $user = $request->user();

        if ($user->isSoftwareAdmin()) {
            return $this->softwareAdminDashboard();
        }

        if ($user->isOnboarding()) {
            return redirect()->route('owner.onboarding.show');
        }

        $gymId = $this->resolveGymId($request);
        $timezone = $this->applyResolvedGymTimezone($gymId);

        return view('dashboard.monitoring', [
            'monitoringPayload' => array_merge(
                $this->monitoringStation->payload($gymId, $user, $timezone),
                [
                    'serverTime' => now()->toIso8601String(),
                    'routes' => [
                        'feed'     => route('dashboard.monitoring.feed', [], false),
                        'review'   => route('dashboard.monitoring.review', ['checkIn' => '__ID__'], false),
                        // Releasing by member, not by entry: a hold placed
                        // yesterday has no entry in today's feed to act on.
                        'release'  => route('dashboard.monitoring.hold.release', ['user' => '__ID__'], false),
                        // Same reason as the hold: the stuck visit may have
                        // started before today's feed begins.
                        'reset'    => route('dashboard.monitoring.presence.reset', ['user' => '__ID__'], false),
                        'endOfDay' => route('dashboard.monitoring.end-of-day', [], false),
                        'activity' => route('dashboard.activity', [], false),
                        'members'  => route('members.index', [], false),
                    ],
                ]
            ),
        ]);
    }

    /**
     * Polled slice of the monitoring station: feed, tiles, roster, health.
     */
    public function monitoringFeed(Request $request): JsonResponse
    {
        $user = $request->user();

        if ($user->isSoftwareAdmin()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        return response()->json([
            'success' => true,
            'data' => $this->monitoringStation->livePayload($gymId, $user),
        ]);
    }

    /**
     * Record a front-desk decision on an entry event.
     *
     * This does not rewrite the access record — the member is already through
     * the door by the time the desk sees it. It stamps who reviewed the entry
     * and what they decided, and clears the attached photo from the review
     * queue so it stops showing up as outstanding.
     */
    public function reviewMonitoringEntry(Request $request, CheckIn $checkIn): JsonResponse
    {
        $user = $request->user();

        if (!$user->canManageGym()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        if ((int) $checkIn->gym_id !== $gymId) {
            abort(404);
        }

        $validated = $request->validate([
            'decision' => 'required|in:held,released',
            'note' => 'nullable|string|max:500',
        ]);

        $label = $validated['decision'] === 'held'
            ? 'Held at the desk for staff follow-up'
            : 'Hold cleared at the front desk';

        $note = trim((string) ($validated['note'] ?? ''));
        $reason = $note !== '' ? $label . ': ' . $note : $label;

        $checkIn->forceFill([
            'is_manual_override' => true,
            'override_by' => $user->id,
            'override_reason' => $reason,
        ])->save();

        // A hold is not a note on this entry: it stops the member at the
        // sign-in and sign-out kiosks until staff lift it.
        $member = $checkIn->user;

        if ($validated['decision'] === 'held') {
            $checkIn->stampDeskHold($note);
            $member?->holdAtDesk($user, $note !== '' ? $note : null);
        } else {
            $member?->releaseDeskHold();
            $this->markDeskHoldsReleased($checkIn->gym_id, $member?->id, $checkIn);
        }

        return response()->json([
            'success' => true,
            'data' => [
                'check_in_id' => (int) $checkIn->id,
                'decision' => $validated['decision'],
                'note' => $reason,
                'by' => $user->full_name,
                'member_held' => $member ? $member->isHeldAtDesk() : null,
                'message' => $member === null && $validated['decision'] === 'held'
                    ? 'Recorded, but a guest entry has no member account to hold at the kiosks.'
                    : null,
            ],
        ]);
    }

    /**
     * Flip this member's held entries to "released" so the feed tag changes
     * with them, instead of leaving stale "on hold" tags behind.
     */
    protected function markDeskHoldsReleased(int $gymId, ?int $memberId, ?CheckIn $entry = null): void
    {
        if ($memberId !== null) {
            CheckIn::query()
                ->where('gym_id', $gymId)
                ->where('user_id', $memberId)
                ->where('desk_hold_state', CheckIn::HOLD_ON)
                ->update(['desk_hold_state' => CheckIn::HOLD_RELEASED]);

            return;
        }

        if ($entry && $entry->desk_hold_state === CheckIn::HOLD_ON) {
            $entry->forceFill(['desk_hold_state' => CheckIn::HOLD_RELEASED])->save();
        }
    }

    /**
     * Let a held member back through the kiosks.
     *
     * Separate from the entry review because a hold outlives the entry it was
     * placed on: a member held yesterday has nothing in today's feed to act on.
     */
    public function releaseMemberDeskHold(Request $request, User $user): JsonResponse
    {
        $staff = $request->user();

        if (!$staff->canManageGym()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        if ((int) $user->gym_id !== $gymId) {
            abort(404);
        }

        $user->releaseDeskHold();
        $this->markDeskHoldsReleased($gymId, (int) $user->id);

        return response()->json([
            'success' => true,
            'data' => [
                'member_id' => (int) $user->id,
                'member_held' => false,
                'by' => $staff->full_name,
            ],
        ]);
    }

    /**
     * Sign a member out of the visit that is blocking them at the kiosks.
     *
     * A member who leaves without signing out still reads as inside, so their
     * next PIN entry is turned away. This is the desk's answer to that: close
     * the visit and they can sign in again. The barrier is never pulsed — the
     * member is outside, and staff are fixing a record, not opening a door.
     */
    public function resetMemberPresence(Request $request, string $user): JsonResponse
    {
        $staff = $request->user();

        if (!$staff->canManageGym()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        // A member of a linked gym in the same network signs in here with
        // their PIN, so their open visit, and the "already signed in" block it
        // causes, belongs to this gym even though they do not. The reset only
        // closes visits at this gym, so a member with a visit here is one this
        // desk may reset. Anyone else is still not found.
        //
        // The member is looked up by hand, not by route binding: binding only
        // finds members of this gym's own dataset, so a linked gym's member
        // came back 404 before this check could run.
        $user = ctype_digit($user)
            ? User::query()->withoutGlobalScope('gym')->find((int) $user)
            : null;
        if (! $user) {
            abort(404);
        }

        // Only an open visit that let them in counts, which is exactly what
        // the reset closes. A turned-away attempt (already signed in, rate
        // limited) also carries the member's id, and must not make another
        // gym's member resettable here or confirm that the id exists.
        $hasVisitHere = CheckIn::forGym($gymId)
            ->successful()
            ->currentlyInGym()
            ->byMember((int) $user->id)
            ->exists();
        if ((int) $user->gym_id !== $gymId && ! $hasVisitHere) {
            abort(404);
        }

        $closed = app(CheckInService::class)->closeOpenVisitsForMember($gymId, (int) $user->id);
        $this->reportingService->forgetCurrentOccupancy($gymId);

        return response()->json([
            'success' => true,
            'data' => [
                'member_id' => (int) $user->id,
                'visits_closed' => $closed,
                'by' => $staff->full_name,
            ],
        ]);
    }

    /**
     * Close the gym's day: sign out whoever is still on the roster and move
     * the board's start line to now.
     *
     * Nothing is deleted. The entries stay exactly where they are - reports,
     * visit counters and entry photos all still read them - the board simply
     * starts from this moment, which is what a blank slate means here.
     *
     * A 24-hour gym has no midnight to lean on, so the manager draws the line
     * when the floor is actually clear. Anyone the board still shows inside
     * has to be signed off by hand first: they may genuinely be on a treadmill,
     * and a silent sweep would write a departure they never made.
     */
    public function runMonitoringEndOfDay(Request $request): JsonResponse
    {
        $staff = $request->user();

        if (!$staff->canManageGym()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        $gym = Gym::query()->withoutGlobalScopes()->find($gymId);
        if (!$gym) {
            abort(404);
        }

        $checkIns = app(CheckInService::class);
        $stillInside = $checkIns->countOnSite($gymId);

        $confirm = $request->input('confirm');

        if ($stillInside > 0 && (! is_string($confirm) || strtolower(trim($confirm)) !== 'confirm')) {
            return response()->json([
                'success' => false,
                'still_inside' => $stillInside,
                'message' => 'Check the floor first, then type confirm to sign these members out.',
            ], 422);
        }

        $closed = $checkIns->closeOpenVisitsForGym($gymId);
        $this->reportingService->forgetCurrentOccupancy($gymId);

        $gym->setSetting('monitoring.end_of_day_at', now()->toIso8601String());
        $gym->setSetting('monitoring.end_of_day_by', $staff->full_name);

        return response()->json([
            'success' => true,
            'data' => [
                'visits_closed' => $closed,
                'ran_at' => now()->toIso8601String(),
                'by' => $staff->full_name,
            ],
        ]);
    }

    /**
     * Get live occupancy data (for AJAX refresh).
     */
    public function occupancy(Request $request)
    {
        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);

        $data = $this->reportingService->getCurrentOccupancy($gymId);

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Live figures for the dashboard "Right now" card and the attention list.
     */
    public function pulse(Request $request)
    {
        $user = $request->user();

        if ($user->isSoftwareAdmin()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);

        $gym = app()->bound('current_gym_model')
            ? app('current_gym_model')
            : $user->gym;

        $pulseCounts = $this->reportingService->getOwnerPulse($gymId);
        $classesToday = $this->buildDashboardClassPayload(
            $this->reportingService->getTodaysClasses($gymId, $gymTimezone),
            $gymTimezone
        );

        return response()->json([
            'success' => true,
            'data' => [
                'live' => $this->reportingService->getLiveSnapshot($gymId),
                'classesToday' => $classesToday,
                'attention' => $this->buildAttentionItems($pulseCounts, $classesToday, $gym, $user),
                'pulseCounts' => [
                    'pending_payments' => (int) $pulseCounts['pending_payments_count'],
                    'low_stock' => (int) $pulseCounts['low_stock_count'],
                    'expiring_memberships' => (int) $pulseCounts['expiring_memberships_count'],
                ],
            ],
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0');
    }

    /**
     * Get the latest recent check-ins list (for AJAX refresh).
     */
    public function recentCheckIns(Request $request)
    {
        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);

        $viewer = $request->user();
        // Webcam captures are sensitive; only allow software admins + gym staff that can manage the gym.
        $includeWebcam = $viewer->isSoftwareAdmin() || $viewer->canManageGym();
        $events = $this->reportingService->getRecentActivity($gymId, 20);

        $data = $events->map(function ($event) use ($includeWebcam, $gymTimezone) {
            /** @var \App\Models\CheckIn $checkIn */
            $checkIn = $event['check_in'];
            $type = (string) ($event['event_type'] ?? 'check_in');
            $eventAt = $this->toTimezoneCarbon(
                $event['event_at'] ?? ($checkIn->checked_in_at ?? $checkIn->created_at),
                $gymTimezone
            );

            $user = $checkIn->user;

            $name = $user?->full_name
                ?? ($checkIn->is_guest ? ($checkIn->guest_name ?? 'Guest') : 'Unknown');

            if ($user?->first_name || $user?->last_name) {
                $firstInitial = $user?->first_name ? mb_substr($user->first_name, 0, 1) : 'G';
                $lastInitial = $user?->last_name ? mb_substr($user->last_name, 0, 1) : '';
                $initials = trim($firstInitial . $lastInitial);
            } else {
                $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
                $firstInitial = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : 'G';
                $lastInitial = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';
                $initials = trim($firstInitial . $lastInitial);
            }

            $webcamCaptureUrl = ($includeWebcam && $checkIn->webcamCapture)
                ? route('webcam-captures.image', $checkIn->webcamCapture, false)
                : null;

            $method = $checkIn->check_in_method
                ? ucfirst(str_replace('_', ' ', $checkIn->check_in_method))
                : null;

            $status = $type === 'check_out'
                ? 'checked_out'
                : ($checkIn->status ?? 'unknown');

            return [
                'id' => $type . ':' . $checkIn->id,
                'check_in_id' => $checkIn->id,
                'event_type' => $type,
                'initials' => $initials !== '' ? $initials : '?',
                'name' => $name,
                'method' => $method,
                'time' => $eventAt?->format('H:i'),
                'relative' => $eventAt?->diffForHumans(Carbon::now($gymTimezone)),
                'event_at' => $eventAt?->toIso8601String(),
                'status' => $status,
                'is_failed' => $type === 'failed_check_in' || $checkIn->status === 'failed',
                // Stopped by the front desk, not a failure by the member.
                'is_held' => $checkIn->isHeldAtDeskAttempt() || $checkIn->desk_hold_state === CheckIn::HOLD_ON,
                'hold_released' => $checkIn->desk_hold_state === CheckIn::HOLD_RELEASED,
                'hold_note' => $checkIn->desk_hold_note,
                'failure_reason' => $checkIn->failure_reason_display,
                'entry' => $this->describeCheckInEntry($checkIn),
                'webcam_capture_url' => $webcamCaptureUrl,
            ];
        })->values();

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }

    /**
     * Check-in history page (React shell).
     */
    public function activity(Request $request, ActivityHistoryService $activityHistory): View
    {
        $user = $request->user();

        // Software admins keep the system-wide dashboard.
        if ($user->isSoftwareAdmin()) {
            return $this->softwareAdminDashboard();
        }

        return view('dashboard.activity', [
            'activityPayload' => $this->buildActivityHistoryPayload($request, $activityHistory),
        ]);
    }

    /**
     * Filtered check-in history data for the React page.
     */
    public function activityData(Request $request, ActivityHistoryService $activityHistory)
    {
        $user = $request->user();

        if ($user->isSoftwareAdmin()) {
            abort(403);
        }

        return response()->json($this->buildActivityHistoryPayload($request, $activityHistory))
            ->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    /**
     * CSV export of the filtered check-in history.
     */
    public function activityExport(Request $request, ActivityHistoryService $activityHistory)
    {
        $user = $request->user();

        if ($user->isSoftwareAdmin()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);
        $filters = $activityHistory->normaliseFilters($request->query(), $gymTimezone);
        $filename = 'check-in-history_' . $filters['from'] . '_' . $filters['to'] . '.csv';

        return response()->streamDownload(function () use ($activityHistory, $gymId, $filters, $gymTimezone) {
            $handle = fopen('php://output', 'w');
            foreach ($activityHistory->exportRows($gymId, $filters, $gymTimezone) as $row) {
                // Member names, locations and staff notes are free text.
                fputcsv($handle, CsvCell::row($row));
            }
            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store, no-cache, must-revalidate, max-age=0',
        ]);
    }

    private function buildActivityHistoryPayload(Request $request, ActivityHistoryService $activityHistory): array
    {
        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);
        $filters = $activityHistory->normaliseFilters($request->query(), $gymTimezone);

        return array_merge($activityHistory->build($gymId, $request->user(), $filters, $gymTimezone), [
            'urls' => [
                'data' => route('dashboard.activity.data', [], false),
                'export' => route('dashboard.activity.export', [], false),
            ],
        ]);
    }

    /**
     * Live monitoring payload for the activity station interface.
     */
    public function activityLive(Request $request)
    {
        $user = $request->user();

        // Software admins do not use the gym activity station surface.
        if ($user->isSoftwareAdmin()) {
            abort(403);
        }

        $gymId = $this->resolveGymId($request);
        $gymTimezone = $this->applyResolvedGymTimezone($gymId);

        return response()->json([
            'success' => true,
            'data' => $this->buildActivityLivePayload($gymId, $user, $gymTimezone),
        ])->header('Cache-Control', 'no-store, no-cache, must-revalidate, max-age=0')
            ->header('Pragma', 'no-cache');
    }

    private function buildActivityLivePayload(int $gymId, User $viewer, string $gymTimezone): array
    {
        $now = Carbon::now($gymTimezone);
        $todayStart = $now->copy()->startOfDay();
        $todayEnd = $now->copy()->endOfDay();
        $todayDate = $todayStart->toDateString();

        $canSeeWebcam = $viewer->isSoftwareAdmin() || $viewer->canManageGym();
        $occupancy = $this->reportingService->getCurrentOccupancy($gymId);
        $maxCapacity = (int) ($occupancy['max_capacity'] ?? 0);
        // Same count as the dashboard, the monitoring station and the kiosk:
        // each member once plus each open visitor sign-in, bounded by elapsed
        // time. A distinct user_id count for today left out visitors with no
        // account and lost anyone still inside past midnight. Read fresh, not
        // from the minute-long cache, because this page is the live view.
        $currentOccupancy = $this->reportingService->peopleOnSite($gymId);
        $occupancyPercentage = round(($currentOccupancy / max(1, $maxCapacity)) * 100, 1);

        $successfulTodayQuery = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereBetween('checked_in_at', [$todayStart, $todayEnd]);

        $signInsToday = (clone $successfulTodayQuery)->count();
        $uniqueMembersToday = (clone $successfulTodayQuery)
            ->whereNotNull('user_id')
            ->distinct('user_id')
            ->count('user_id');

        $checkOutsToday = CheckIn::query()
            ->where('gym_id', $gymId)
            ->successful()
            ->whereNotNull('checked_out_at')
            ->whereBetween('checked_out_at', [$todayStart, $todayEnd])
            ->count();

        $failedAttemptsToday = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereBetween('checked_in_at', [$todayStart, $todayEnd])
            ->where('status', 'failed')
            ->count();

        $guestVisitsToday = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereBetween('checked_in_at', [$todayStart, $todayEnd])
            ->where('status', '!=', 'failed')
            ->where('is_guest', true)
            ->count();

        $expiringSoon = Membership::query()
            ->where('gym_id', $gymId)
            ->where('status', 'active')
            ->whereBetween('end_date', [$todayDate, $todayStart->copy()->addDays(7)->toDateString()])
            ->count();

        $snapshotQuery = CheckIn::query()
            ->where('gym_id', $gymId)
            ->whereBetween('checked_in_at', [$todayStart, $todayEnd])
            ->where(function ($query) {
                $query->where('status', 'success')
                    ->orWhere(function ($failedQuery) {
                        $failedQuery->where('status', 'failed')
                            ->where(function ($reasonQuery) {
                                $reasonQuery->whereNull('failure_reason')
                                    ->orWhere('failure_reason', '!=', 'already_checked_in');
                            });
                    });
            })
            ->where(function ($query) use ($gymId) {
                $query->where('is_guest', true)
                    ->orWhereHas('user', function ($userQuery) use ($gymId) {
                        $userQuery->where('gym_id', $gymId);
                    })
                    ->orWhere(function ($qrFailureQuery) {
                        $qrFailureQuery->where('status', 'failed')
                            ->where('check_in_method', 'qr_code')
                            ->where('failure_reason', 'invalid_qr_code')
                            ->whereNotNull('user_id');
                    });
            })
            ->with([
                'user:id,first_name,last_name,name,email,member_number,gym_id,photo_path',
                'user.activeMembership:id,user_id,membership_plan_id,status,end_date',
                'user.activeMembership.membershipPlan:id,name',
                'user.latestMembership:id,user_id,membership_plan_id,status,end_date',
                'user.latestMembership.membershipPlan:id,name',
                'membership:id,user_id,membership_plan_id,status,end_date',
                'membership.membershipPlan:id,name',
                'webcamCapture',
            ]);

        $currentSignIn = (clone $snapshotQuery)
            ->orderByDesc('checked_in_at')
            ->first();

        $lastSignInQuery = (clone $snapshotQuery)->orderByDesc('checked_in_at');
        if ($currentSignIn) {
            $lastSignInQuery->where('id', '!=', $currentSignIn->id);
        }
        $lastSignIn = $lastSignInQuery->first();

        $events = $this->reportingService->getRecentActivity($gymId, 14)
            ->map(fn (array $event) => $this->buildActivityEventPayload($event, $canSeeWebcam, $gymTimezone))
            ->values()
            ->all();

        return [
            'generated_at' => $now->toIso8601String(),
            'timezone' => $gymTimezone,
            'stats' => [
                'current_occupancy' => $currentOccupancy,
                'max_capacity' => $maxCapacity,
                'occupancy_percentage' => $occupancyPercentage,
                'sign_ins_today' => $signInsToday,
                'check_outs_today' => $checkOutsToday,
                'failed_attempts_today' => $failedAttemptsToday,
                'unique_members_today' => $uniqueMembersToday,
                'guest_visits_today' => $guestVisitsToday,
                'expiring_soon' => $expiringSoon,
            ],
            'current_sign_in' => $this->buildSignInSnapshot($currentSignIn, $canSeeWebcam, $gymTimezone),
            'last_sign_in' => $this->buildSignInSnapshot($lastSignIn, $canSeeWebcam, $gymTimezone),
            'events' => $events,
        ];
    }

    /**
     * @param  array{event_type?: string, event_at?: mixed, check_in?: \App\Models\CheckIn}  $event
     * @return array<string, mixed>
     */
    private function buildActivityEventPayload(array $event, bool $canSeeWebcam, string $gymTimezone): array
    {
        /** @var \App\Models\CheckIn|null $checkIn */
        $checkIn = $event['check_in'] ?? null;
        if (!$checkIn) {
            return [
                'id' => 'unknown',
                'event_type' => 'check_in',
                'name' => 'Unknown',
                'initials' => '?',
                'method' => null,
                'status_label' => 'Checked in',
                'relative' => null,
                'event_at' => null,
                'photo_url' => null,
                'photo_pip_url' => null,
                'failure_reason' => null,
                'failure_reason_key' => null,
                'member_profile_url' => null,
            ];
        }

        $type = (string) ($event['event_type'] ?? 'check_in');
        $eventAt = $this->toTimezoneCarbon(
            $event['event_at'] ?? ($checkIn->checked_in_at ?? $checkIn->created_at),
            $gymTimezone
        );
        $user = $checkIn->user;
        $name = $this->resolveCheckInName($checkIn);
        $now = Carbon::now($gymTimezone);
        $photoPresentation = $this->resolveSignInPhotoPresentation($user, $checkIn, $canSeeWebcam);

        return [
            'id' => $type . ':' . $checkIn->id,
            'event_type' => $type,
            'name' => $name,
            'initials' => $this->deriveInitials($name, $user),
            'method' => $this->formatCheckInMethod($checkIn->check_in_method),
            'status_label' => match ($type) {
                'failed_check_in' => 'Failed',
                'check_out' => 'Checked out',
                default => 'Checked in',
            },
            'relative' => $eventAt?->diffForHumans($now),
            'event_at' => $eventAt?->toIso8601String(),
            'photo_url' => $photoPresentation['primary'],
            'photo_pip_url' => $photoPresentation['pip'],
            'failure_reason' => $checkIn->failure_reason_display,
            'failure_reason_key' => $checkIn->failure_reason,
            'member_profile_url' => $this->resolveMemberProfileUrl($user, $checkIn),
        ];
    }

    private function buildSignInSnapshot(?CheckIn $checkIn, bool $canSeeWebcam, string $gymTimezone): ?array
    {
        if (!$checkIn) {
            return null;
        }

        $user = $checkIn->user;
        $name = $this->resolveCheckInName($checkIn);
        $membership = $checkIn->membership ?: ($user?->activeMembership ?: $user?->latestMembership);
        $expiry = $membership?->end_date;
        $now = Carbon::now($gymTimezone);
        $checkedInAt = $this->toTimezoneCarbon($checkIn->checked_in_at, $gymTimezone);
        $expiryAt = $this->toTimezoneCarbon($expiry, $gymTimezone);

        $membershipStatus = is_string($membership?->status) ? trim((string) $membership->status) : '';
        if ($membershipStatus === '' && $checkIn->status === 'failed') {
            $membershipStatus = match ($checkIn->failure_reason) {
                'membership_expired' => 'expired',
                'membership_paused' => 'paused',
                'no_membership' => 'no_membership',
                'awaiting_reception_payment' => 'awaiting_reception_payment',
                default => '',
            };
        }

        $membershipStatusLabel = match ($membershipStatus) {
            'no_membership' => 'No active membership',
            'awaiting_reception_payment' => 'Awaiting reception payment',
            'membership_expired', 'expired' => 'Expired',
            'membership_paused', 'paused' => 'Paused',
            '' => 'Unknown',
            default => ucfirst(str_replace('_', ' ', $membershipStatus)),
        };
        $membershipStatus = $membershipStatus === 'membership_expired' ? 'expired' : $membershipStatus;
        $membershipStatus = $membershipStatus === 'membership_paused' ? 'paused' : $membershipStatus;

        $membershipStatusTone = match ($membershipStatus) {
            'active' => 'success',
            'paused', 'suspended', 'pending', 'awaiting_reception_payment' => 'warning',
            'expired', 'cancelled', 'no_membership' => 'danger',
            default => $checkIn->status === 'failed' ? 'danger' : 'muted',
        };

        $expiryState = 'unknown';
        if ($expiryAt) {
            if ($expiryAt->isPast()) {
                $expiryState = 'expired';
            } elseif ($expiryAt->lte($now->copy()->addDays(7))) {
                $expiryState = 'expiring_soon';
            } else {
                $expiryState = 'active';
            }
        }

        $qrAttemptContext = $this->resolveQrAttemptContext($checkIn);
        $photoPresentation = $this->resolveSignInPhotoPresentation($user, $checkIn, $canSeeWebcam);

        return [
            'id' => $checkIn->id,
            'name' => $name,
            'member_number' => $user?->member_number,
            'initials' => $this->deriveInitials($name, $user),
            'member_profile_url' => $this->resolveMemberProfileUrl($user, $checkIn),
            'method' => $this->formatCheckInMethod($checkIn->check_in_method),
            'check_in_status' => $checkIn->status,
            'check_in_status_label' => $checkIn->status === 'failed' ? 'Failed attempt' : 'Successful sign-in',
            'attempt_tone' => $checkIn->status === 'failed' ? 'danger' : 'success',
            'failure_reason' => $checkIn->failure_reason_display,
            'failure_reason_key' => $checkIn->failure_reason,
            'attempted_code' => $qrAttemptContext['code'],
            'attempted_code_source' => $qrAttemptContext['source'],
            'checked_in_at' => $checkedInAt?->toIso8601String(),
            'checked_in_label' => $checkedInAt?->format('D d M, H:i'),
            'checked_in_relative' => $checkedInAt?->diffForHumans($now),
            'photo_url' => $photoPresentation['primary'],
            'photo_pip_url' => $photoPresentation['pip'],
            'plan_name' => $membership?->membershipPlan?->name,
            'membership_status' => $membershipStatus !== '' ? $membershipStatus : 'unknown',
            'membership_status_label' => $membershipStatusLabel,
            'membership_status_tone' => $membershipStatusTone,
            'expiry_date' => $expiryAt?->toDateString(),
            'expiry_label' => $expiryAt ? $expiryAt->format('d M Y') : 'No expiry date',
            'expiry_relative' => $expiryAt ? $expiryAt->diffForHumans($now) : null,
            'expiry_state' => $expiryState,
        ];
    }

    /**
     * @return array{code: string|null, source: string|null}
     */
    private function resolveQrAttemptContext(CheckIn $checkIn): array
    {
        if (
            $checkIn->status !== 'failed'
            || $checkIn->check_in_method !== 'qr_code'
            || $checkIn->failure_reason !== 'invalid_qr_code'
        ) {
            return ['code' => null, 'source' => null];
        }

        $rawContext = trim((string) ($checkIn->guest_reason_for_visit ?? ''));
        if ($rawContext === '' || $rawContext === 'invalid_qr_code') {
            return ['code' => null, 'source' => null];
        }

        $decoded = json_decode($rawContext, true);
        $code = null;
        $source = null;

        if (is_array($decoded)) {
            $candidateCode = trim((string) ($decoded['qr_code'] ?? ''));
            $code = $candidateCode !== '' ? $candidateCode : null;
            $source = $this->normalizeQrAttemptSource($decoded['entry_mode'] ?? null);
        } else {
            $code = $rawContext;
        }

        $formattedCode = $code !== null ? $this->formatAttemptCodeForDisplay($code) : null;

        return [
            'code' => $formattedCode,
            'source' => $formattedCode !== null ? $source : null,
        ];
    }

    private function normalizeQrAttemptSource(mixed $value): ?string
    {
        $source = strtolower(trim((string) $value));

        return in_array($source, ['manual', 'scanner'], true) ? $source : null;
    }

    private function formatAttemptCodeForDisplay(string $code): ?string
    {
        $normalized = trim($code);
        if ($normalized === '') {
            return null;
        }

        $normalized = preg_replace('/\s+/', ' ', $normalized) ?? $normalized;
        if (mb_strlen($normalized) <= 42) {
            return $normalized;
        }

        $prefix = mb_substr($normalized, 0, 26);
        $suffix = mb_substr($normalized, -10);

        return $prefix . '...' . $suffix;
    }

    /**
     * @return array{primary: string|null, pip: string|null}
     */
    private function resolveSignInPhotoPresentation(?User $user, ?CheckIn $checkIn, bool $canSeeWebcam): array
    {
        $profilePhotoUrl = $user?->photo_url;
        $capturePhotoUrl = ($canSeeWebcam && $checkIn?->webcamCapture)
            ? route('webcam-captures.image', $checkIn->webcamCapture, false)
            : null;

        $isFailedPinWithoutReliableIdentity = $checkIn
            && $checkIn->status === 'failed'
            && $checkIn->check_in_method === 'pin'
            && in_array((string) $checkIn->failure_reason, ['invalid_pin', 'rate_limited'], true);

        if ($isFailedPinWithoutReliableIdentity) {
            return [
                'primary' => $capturePhotoUrl,
                'pip' => null,
            ];
        }

        $isRecognizedSuccessfulSignIn = $checkIn
            && $checkIn->status === 'success'
            && $user?->getKey()
            && is_string($profilePhotoUrl)
            && $profilePhotoUrl !== '';

        if ($isRecognizedSuccessfulSignIn) {
            return [
                'primary' => $profilePhotoUrl,
                'pip' => ($capturePhotoUrl && $capturePhotoUrl !== $profilePhotoUrl) ? $capturePhotoUrl : null,
            ];
        }

        if ($capturePhotoUrl) {
            return [
                'primary' => $capturePhotoUrl,
                'pip' => null,
            ];
        }

        if ($profilePhotoUrl) {
            return [
                'primary' => $profilePhotoUrl,
                'pip' => null,
            ];
        }

        return [
            'primary' => null,
            'pip' => null,
        ];
    }

    private function resolveMemberProfileUrl(?User $user, ?CheckIn $checkIn = null): ?string
    {
        $memberId = $user?->getKey() ?: $checkIn?->user_id;
        if (!$memberId) {
            return null;
        }

        return route('members.show', ['member' => $memberId], false);
    }

    private function resolveCheckInName(CheckIn $checkIn): string
    {
        if ($checkIn->status === 'failed' && !$checkIn->user && !$checkIn->is_guest) {
            return $this->fallbackFailedAttemptName($checkIn->failure_reason);
        }

        return $checkIn->user?->full_name
            ?? ($checkIn->is_guest ? ($checkIn->guest_name ?? 'Guest') : 'Unknown');
    }

    private function fallbackFailedAttemptName(?string $reason): string
    {
        return match ($reason) {
            'invalid_pin', 'rate_limited' => 'Incorrect PIN Entry',
            'fingerprint_not_recognized' => 'Invalid Fingerprint',
            'fingerprint_ambiguous' => 'Fingerprint Mismatch',
            'fingerprint_service_offline' => 'Fingerprint Unavailable',
            'invalid_qr_code' => 'Invalid QR Entry',
            default => 'Failed Sign-In Attempt',
        };
    }

    private function applyResolvedGymTimezone(int $gymId): string
    {
        $timezone = $this->resolveGymTimezone($gymId);
        TenantContext::applyGymTimezone($timezone);

        return $timezone;
    }

    private function resolveGymTimezone(int $gymId): string
    {
        $timezone = Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($gymId)
            ->value('timezone');

        return $this->normalizeTimezone(is_string($timezone) ? $timezone : null);
    }

    private function normalizeTimezone(?string $timezone): string
    {
        $fallback = (string) config('app.timezone', 'UTC');
        $fallback = trim($fallback) !== '' ? trim($fallback) : 'UTC';

        $candidate = is_string($timezone) ? trim($timezone) : '';
        if ($candidate === '') {
            return $fallback;
        }

        try {
            new \DateTimeZone($candidate);
            return $candidate;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private function toTimezoneCarbon(mixed $value, string $timezone): ?Carbon
    {
        if ($value instanceof Carbon) {
            return $value->copy()->setTimezone($timezone);
        }

        if ($value === null || $value === '') {
            return null;
        }

        try {
            return Carbon::parse((string) $value)->setTimezone($timezone);
        } catch (\Throwable) {
            return null;
        }
    }

    private function deriveInitials(string $name, ?User $user = null): string
    {
        if ($user?->first_name || $user?->last_name) {
            $firstInitial = $user->first_name ? mb_substr($user->first_name, 0, 1) : 'G';
            $lastInitial = $user->last_name ? mb_substr($user->last_name, 0, 1) : '';
            $initials = trim($firstInitial . $lastInitial);

            return $initials !== '' ? mb_strtoupper($initials) : '?';
        }

        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $firstInitial = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : 'G';
        $lastInitial = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';
        $initials = trim($firstInitial . $lastInitial);

        return $initials !== '' ? mb_strtoupper($initials) : '?';
    }

    private function formatCheckInMethod(?string $method): ?string
    {
        if (!is_string($method) || trim($method) === '') {
            return null;
        }

        return match ($method) {
            'pin' => 'PIN',
            'qr_code' => 'QR code',
            'biometric', 'fingerprint' => 'Fingerprint',
            'guest' => 'Guest',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    /**
     * Get chart data for AJAX updates.
     */
    public function chartData(Request $request, string $type)
    {
        // Revenue charts are the gym's money, which staff without finance
        // access do not get on the dashboard either.
        if (in_array($type, ['revenue', 'revenue-momentum'], true)) {
            abort_unless($request->user()->can('view-finance'), 403);
        }

        $gymId = $this->resolveGymId($request);
        $this->applyResolvedGymTimezone($gymId);
        $days = (int) $request->query('days', 7);
        if (!in_array($days, [7, 14, 30], true)) {
            $days = 7;
        }

        // Revenue momentum offers a wider set of ranges than the legacy charts.
        $momentumDays = (int) $request->query('days', 7);
        if (!in_array($momentumDays, [7, 30, 90], true)) {
            $momentumDays = 7;
        }

        $data = match ($type) {
            'check-ins' => $this->reportingService->getCheckInTrends($gymId, $days),
            'revenue' => $this->reportingService->getRevenueTrends($gymId, $days),
            'revenue-momentum' => $this->reportingService->getRevenueMomentum($gymId, $momentumDays),
            'memberships' => $this->reportingService->getMembershipBreakdown($gymId),
            'hourly' => $this->reportingService->getHourlyDistribution($gymId, $days),
            default => abort(404),
        };

        return response()->json([
            'success' => true,
            'data' => $data,
        ]);
    }
}
