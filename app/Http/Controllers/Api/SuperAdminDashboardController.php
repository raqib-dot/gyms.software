<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Admin\ReadsScalarQueryInput;
use App\Http\Controllers\Controller;
use App\Models\Gym;
use App\Models\GymPackage;
use App\Models\Membership;
use App\Models\Payment;
use App\Models\ServerNode;
use App\Models\ServerNodeOutage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\PlatformMrrService;
use App\Support\CsvCell;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Response;
use Illuminate\Support\Facades\Schema;
use Symfony\Component\HttpFoundation\StreamedResponse;

class SuperAdminDashboardController extends Controller
{
    use ReadsScalarQueryInput;

    public function dashboard(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $filters = $this->filtersFromRequest($request);

        return response()->json($this->buildDashboardPayload($filters));
    }

    public function search(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $query = trim($this->scalarInput($request, 'q', ''));
        if ($query === '') {
            return response()->json(['results' => []]);
        }

        $like = '%' . str_replace(['%', '_'], ['\\%', '\\_'], $query) . '%';
        $results = collect();

        Gym::query()
            ->with('gymPackage:id,name')
            ->where(function (Builder $builder) use ($like): void {
                $builder->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('city', 'like', $like)
                    ->orWhere('country', 'like', $like);
            })
            ->orderBy('name')
            ->limit(6)
            ->get()
            ->each(function (Gym $gym) use ($results): void {
                $results->push([
                    'type' => 'gym',
                    'title' => $gym->name,
                    'subtitle' => trim($this->formatLocation($gym) . ' - ' . ($gym->gymPackage?->name ?? $this->statusLabel($gym)), ' -'),
                    'route' => "/super-admin/gyms/{$gym->id}",
                ]);
            });

        User::query()
            ->where(function (Builder $builder) use ($like): void {
                $builder->where('name', 'like', $like)
                    ->orWhere('email', 'like', $like)
                    ->orWhere('member_number', 'like', $like);
            })
            ->with('gym:id,name')
            ->orderBy('name')
            ->limit(6)
            ->get()
            ->each(function (User $user) use ($results): void {
                $results->push([
                    'type' => $user->isMember() ? 'member' : 'user',
                    'title' => $user->full_name,
                    'subtitle' => trim(($user->email ?? '') . ' - ' . ($user->gym?->name ?? 'Platform user'), ' -'),
                    'route' => $user->isMember()
                        ? "/super-admin/reports/members?user_id={$user->id}"
                        : "/super-admin/users/{$user->id}",
                ]);
            });

        Payment::withoutGymScope()
            ->where(function (Builder $builder) use ($like): void {
                $builder->where('payment_reference', 'like', $like)
                    ->orWhere('status', 'like', $like)
                    ->orWhere('amount', 'like', $like);
            })
            ->with('gym:id,name')
            ->orderByDesc('created_at')
            ->limit(6)
            ->get()
            ->each(function (Payment $payment) use ($results): void {
                $results->push([
                    'type' => 'payment',
                    'title' => "Payment {$payment->payment_reference}",
                    'subtitle' => $this->money((float) $payment->amount, $payment->currency ?: 'GBP') . ' - ' . ucfirst((string) $payment->status),
                    'route' => "/super-admin/billing/payments?payment_id={$payment->id}",
                ]);
            });

        SupportTicket::query()
            ->where('subject', 'like', $like)
            ->with('gym:id,name')
            ->orderByDesc('updated_at')
            ->limit(6)
            ->get()
            ->each(function (SupportTicket $ticket) use ($results): void {
                $results->push([
                    'type' => 'support_ticket',
                    'title' => $ticket->subject,
                    'subtitle' => trim(($ticket->gym?->name ?? 'Platform support') . ' - ' . $this->ticketStatusLabel($ticket->status), ' -'),
                    'route' => "/super-admin/support/tickets?ticket_id={$ticket->id}",
                ]);
            });

        foreach ($this->reportSearchResults($query) as $result) {
            $results->push($result);
        }

        return response()->json([
            'results' => $results->take(18)->values()->all(),
        ]);
    }

    public function notifications(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $user = $request->user();
        $items = $user->notifications()
            ->latest()
            ->limit(15)
            ->get()
            ->map(function ($notification): array {
                $data = is_array($notification->data) ? $notification->data : [];

                return [
                    'id' => (string) $notification->id,
                    'title' => (string) ($data['title'] ?? class_basename($notification->type)),
                    'description' => (string) ($data['message'] ?? $data['description'] ?? ''),
                    'createdAt' => $notification->created_at?->toIso8601String(),
                    'read' => $notification->read_at !== null,
                    'route' => $this->normalizeRoute((string) ($data['action_url'] ?? '/super-admin/notifications')),
                ];
            })
            ->values()
            ->all();

        return response()->json([
            'unreadCount' => $user->unreadNotifications()->count(),
            'items' => $items,
        ]);
    }

    public function markAllNotificationsRead(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $request->user()->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'unreadCount' => 0,
            'items' => [],
        ]);
    }

    public function adminNodes(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $nodes = collect([
            [
                'id' => null,
                'name' => 'Global (All Gyms)',
                'region' => null,
                'status' => 'available',
                'description' => 'All platform gyms across every admin node',
            ],
        ])->merge(
            ServerNode::query()
                ->orderByDesc('is_admin_node')
                ->orderBy('name')
                ->get()
                ->map(fn (ServerNode $node): array => [
                    'id' => $node->id,
                    'name' => $node->name,
                    'region' => $node->region,
                    'status' => (string) ($node->health_status ?: $node->status ?: 'unknown'),
                    'description' => $node->url,
                ])
        );

        return response()->json([
            'nodes' => $nodes->values()->all(),
        ]);
    }

    public function topGyms(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $filters = $this->filtersFromRequest($request);
        $sort = $this->scalarInput($request, 'sort', 'mrr');
        $period = $this->scalarInput($request, 'period', 'this_month');

        [$from, $to] = $this->periodDates($period, $filters['from'], $filters['to']);
        $filters['from'] = $from;
        $filters['to'] = $to;

        return response()->json([
            'items' => $this->topGymsForFilters($filters, $sort),
        ]);
    }

    public function activity(Request $request): JsonResponse
    {
        $this->authorizeSuperAdmin($request);

        $filters = $this->filtersFromRequest($request);

        return response()->json([
            'items' => $this->recentActivityForFilters($filters),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $this->authorizeSuperAdmin($request);

        $filters = $this->filtersFromRequest($request);
        $payload = $this->buildDashboardPayload($filters);
        $filename = sprintf(
            'gym-software-super-admin-dashboard-%s-to-%s.csv',
            $filters['from'],
            $filters['to']
        );

        return Response::streamDownload(function () use ($payload): void {
            $handle = fopen('php://output', 'w');
            if (! $handle) {
                return;
            }

            fputcsv($handle, ['Section', 'Metric', 'Value']);
            foreach ($payload['kpis'] as $key => $kpi) {
                fputcsv($handle, ['KPI', $kpi['label'] ?? $key, $kpi['value'] ?? '']);
            }

            fputcsv($handle, ['Billing', 'Outstanding invoices', $payload['billingSnapshot']['outstandingInvoices']['amount'] ?? 0]);
            fputcsv($handle, ['Billing', 'Failed payments', $payload['billingSnapshot']['failedPayments']['count'] ?? 0]);
            fputcsv($handle, ['Support', 'Open', $payload['supportTickets']['open']['count'] ?? 0]);
            fputcsv($handle, ['Support', 'In progress', $payload['supportTickets']['inProgress']['count'] ?? 0]);
            fputcsv($handle, ['Support', 'Resolved today', $payload['supportTickets']['resolvedToday']['count'] ?? 0]);

            fputcsv($handle, []);
            fputcsv($handle, ['Recent Gyms', 'Name', 'Location', 'Plan', 'Status', 'MRR']);
            foreach ($payload['recentGyms'] as $gym) {
                // Gym names and locations are typed in at signup.
                fputcsv($handle, CsvCell::row([
                    'Recent Gyms',
                    $gym['name'] ?? '',
                    $gym['location'] ?? '',
                    $gym['plan'] ?? '',
                    $gym['status'] ?? '',
                    $gym['mrr'] ?? 0,
                ]));
            }

            fclose($handle);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * @return array<string, mixed>
     */
    private function buildDashboardPayload(array $filters): array
    {
        $gymQuery = $this->filteredGymQuery($filters);
        $gyms = $gymQuery->with([
            // The annual columns price gyms that pay yearly (PlatformMrrService).
            'gymPackage:id,name,code,currency,price,prices,billing_period,annual_price,annual_stripe_price_id',
            'owners:id,gym_id,name,email',
            'serverNode:id,is_admin_node,stats',
        ])->get();
        $gymIds = $gyms->pluck('id')->map(fn ($id): int => (int) $id)->values()->all();
        $remoteGymStats = $this->remoteGymStatsByGym($gyms);
        $localKpiGymIds = $this->gymIdsWithoutRemoteStats($gymIds, $remoteGymStats);
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        // diffInDays() is a float just under the whole number here; uncast it
        // steps the previous window back one day too many.
        $previousFrom = $from->copy()->subDays((int) $from->diffInDays($to) + 1);
        $previousTo = $from->copy()->subSecond();

        $totalGyms = $gyms->count();
        $newGymsCurrent = $this->gymCountCreatedBetween($filters, $from, $to);
        $newGymsPrevious = $this->gymCountCreatedBetween($filters, $previousFrom, $previousTo);
        $totalMembers = $this->platformMemberCount($localKpiGymIds, $remoteGymStats);
        $newMembersCurrent = $this->memberQuery($localKpiGymIds)->whereBetween('created_at', [$from, $to])->count();
        $newMembersPrevious = $this->memberQuery($localKpiGymIds)->whereBetween('created_at', [$previousFrom, $previousTo])->count();
        $activeMemberships = $this->platformActiveMembershipCount($localKpiGymIds, $remoteGymStats);
        $activeMembershipsCurrent = $this->membershipQuery($localKpiGymIds)
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereBetween('created_at', [$from, $to])
            ->count();
        $activeMembershipsPrevious = $this->membershipQuery($localKpiGymIds)
            ->where('status', Membership::STATUS_ACTIVE)
            ->whereBetween('created_at', [$previousFrom, $previousTo])
            ->count();
        [$monthlyRevenue, $previousRevenue, $revenueSubtitle, $revenueCurrency] = $this->platformRevenueForKpi(
            $gyms,
            $gymIds,
            $filters,
            $from,
            $to,
            $previousFrom,
            $previousTo
        );
        $churnRate = $this->platformChurnRate($gyms, $from, $to);
        $previousChurnRate = $this->platformChurnRate($gyms, $previousFrom, $previousTo);

        return [
            'filters' => $filters,
            'filterOptions' => $this->filterOptions(),
            'permissions' => $this->permissions(),
            'routes' => $this->dashboardRoutes(),
            'kpis' => [
                'totalGyms' => [
                    'value' => $totalGyms,
                    'label' => 'Total Gyms',
                    'subtitle' => $this->countrySubtitle($gyms),
                    'trend' => $this->trendPercent($newGymsCurrent, $newGymsPrevious),
                    'trendDirection' => $this->trendDirection($newGymsCurrent, $newGymsPrevious),
                    'trendLabel' => 'vs previous period',
                    'route' => '/super-admin/gyms',
                ],
                'totalMembers' => [
                    'value' => $totalMembers,
                    'label' => 'Total Members',
                    'subtitle' => 'All registered members',
                    'trend' => $this->trendPercent($newMembersCurrent, $newMembersPrevious),
                    'trendDirection' => $this->trendDirection($newMembersCurrent, $newMembersPrevious),
                    'trendLabel' => 'vs previous period',
                    'route' => '/super-admin/reports/members',
                ],
                'activeMemberships' => [
                    'value' => $activeMemberships,
                    'label' => 'Active Memberships',
                    'subtitle' => 'Active across all gyms',
                    'trend' => $this->trendPercent($activeMembershipsCurrent, $activeMembershipsPrevious),
                    'trendDirection' => $this->trendDirection($activeMembershipsCurrent, $activeMembershipsPrevious),
                    'trendLabel' => 'vs previous period',
                    'route' => '/super-admin/reports/memberships?status=active',
                ],
                'monthlyRevenue' => [
                    'value' => (float) $monthlyRevenue,
                    'currency' => $revenueCurrency,
                    'label' => 'Monthly Revenue',
                    'subtitle' => $revenueSubtitle,
                    'trend' => $this->trendPercent((float) $monthlyRevenue, (float) $previousRevenue),
                    'trendDirection' => $this->trendDirection((float) $monthlyRevenue, (float) $previousRevenue),
                    'trendLabel' => 'vs previous period',
                    'route' => '/super-admin/billing',
                ],
                'churnRate' => [
                    'value' => round($churnRate, 2),
                    'suffix' => '%',
                    'label' => 'Churn Rate',
                    'subtitle' => 'Selected date range',
                    'trend' => round($churnRate - $previousChurnRate, 2),
                    'trendDirection' => $churnRate <= $previousChurnRate ? 'down' : 'up',
                    'trendLabel' => 'percentage points',
                    'route' => '/super-admin/reports/churn',
                ],
            ],
            'growthChart' => $this->growthChart($filters, $gymIds),
            'recentGyms' => $this->recentGyms($gyms, $gymIds, $filters),
            'platformHealth' => $this->platformHealth(),
            'billingSnapshot' => $this->billingSnapshot($gyms, $gymIds, $filters),
            'recentActivity' => $this->recentActivityForFilters($filters),
            'topGyms' => $this->topGymsForFilters($filters, 'mrr'),
            'supportTickets' => $this->supportTickets($gymIds, $filters),
            'quickActions' => $this->quickActions(),
        ];
    }

    private function filteredGymQuery(array $filters): Builder
    {
        return Gym::query()
            ->when($filters['gym_id'] !== null, fn (Builder $query) => $query->whereKey((int) $filters['gym_id']))
            ->when($filters['node_id'] !== null, fn (Builder $query) => $query->where('server_node_id', (int) $filters['node_id']))
            ->when($filters['country'] !== null, fn (Builder $query) => $query->where('country', $filters['country']))
            ->when($filters['plan'] !== null, function (Builder $query) use ($filters): void {
                $plan = strtolower((string) $filters['plan']);
                $query->whereHas('gymPackage', function (Builder $packageQuery) use ($plan): void {
                    $packageQuery->whereRaw('LOWER(code) = ?', [$plan])
                        ->orWhereRaw('LOWER(name) = ?', [$plan]);
                });
            })
            ->when($filters['status'] !== null, function (Builder $query) use ($filters): void {
                match ($filters['status']) {
                    'active' => $query->where('is_active', true),
                    'suspended' => $query->where('is_active', false),
                    'trial' => $query->whereIn('subscription_status', ['trial', 'active_trial']),
                    'cancelled' => $query->whereIn('subscription_status', ['cancelled', 'expired']),
                    'pending_setup' => $query->whereIn('subscription_status', ['none', 'incomplete', 'pending']),
                    default => $query->where('subscription_status', $filters['status']),
                };
            });
    }

    private function memberQuery(array $gymIds): Builder
    {
        return User::query()
            ->where('role', User::ROLE_MEMBER)
            ->when($gymIds === [], fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($gymIds !== [], fn (Builder $query) => $query->whereIn('gym_id', $gymIds));
    }

    private function membershipQuery(array $gymIds): Builder
    {
        return Membership::withoutGymScope()
            ->when($gymIds === [], fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($gymIds !== [], fn (Builder $query) => $query->whereIn('gym_id', $gymIds));
    }

    private function paymentQuery(array $gymIds, array $filters): Builder
    {
        return Payment::withoutGymScope()
            ->when($gymIds === [], fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($gymIds !== [], fn (Builder $query) => $query->whereIn('gym_id', $gymIds))
            ->when($filters['payment_status'] !== null, fn (Builder $query) => $query->where('status', $this->normalizePaymentStatus($filters['payment_status'])));
    }

    private function remoteGymStatsByGym(Collection $gyms): Collection
    {
        return $gyms
            ->mapWithKeys(function (Gym $gym): array {
                $node = $gym->serverNode;
                $uuid = trim((string) $gym->uuid);

                if (! $node || $node->is_admin_node || $uuid === '') {
                    return [];
                }

                $stats = $node->getGymStatsByUuid($uuid);

                return is_array($stats) ? [(int) $gym->id => $stats] : [];
            });
    }

    private function gymIdsWithoutRemoteStats(array $gymIds, Collection $remoteGymStats): array
    {
        $remoteGymIds = $remoteGymStats
            ->keys()
            ->map(fn ($id): int => (int) $id)
            ->all();

        return array_values(array_diff($gymIds, $remoteGymIds));
    }

    private function platformMemberCount(array $localGymIds, Collection $remoteGymStats): int
    {
        $localCount = $this->memberQuery($localGymIds)->count();
        $remoteCount = $remoteGymStats->sum(fn (array $stats): int => $this->statInt($stats, [
            'member_count',
            'total_members',
            'total_users',
            'user_count',
        ]));

        return (int) $localCount + (int) $remoteCount;
    }

    private function platformActiveMembershipCount(array $localGymIds, Collection $remoteGymStats): int
    {
        $localCount = $this->membershipQuery($localGymIds)
            ->where('status', Membership::STATUS_ACTIVE)
            ->count();
        $remoteCount = $remoteGymStats->sum(fn (array $stats): int => $this->statInt($stats, [
            'active_membership_count',
            'active_memberships',
        ]));

        return (int) $localCount + (int) $remoteCount;
    }

    /**
     * @return array{0: float, 1: float, 2: string}
     */
    /**
     * Payments (and the package-price fallback) are recorded in each gym's own
     * currency, and package price lists differ per currency, so amounts are
     * never summed across currencies: the figure covers the currency holding
     * the most revenue and the subtitle names any others.
     *
     * @return array{0: float, 1: float, 2: string, 3: string}
     */
    private function platformRevenueForKpi(Collection $gyms, array $gymIds, array $filters, Carbon $from, Carbon $to, Carbon $previousFrom, Carbon $previousTo): array
    {
        $collectedByCurrency = function (Carbon $windowFrom, Carbon $windowTo) use ($gymIds, $filters): array {
            return $this->paymentQuery($gymIds, $filters)
                ->where('status', 'succeeded')
                ->whereBetween('processed_at', [$windowFrom, $windowTo])
                ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') as code, SUM(amount - COALESCE(refund_amount, 0)) as total")
                ->groupBy('code')
                ->orderByDesc('total')
                ->pluck('total', 'code')
                ->map(fn ($total): float => (float) $total)
                ->all();
        };

        $current = $collectedByCurrency($from, $to);
        $previous = $collectedByCurrency($previousFrom, $previousTo);

        $hasCollected = array_filter($current, fn (float $total): bool => $total > 0) !== []
            || array_filter($previous, fn (float $total): bool => $total > 0) !== [];

        if ($filters['payment_status'] !== null || $hasCollected) {
            $currency = array_key_first($current) ?? array_key_first($previous) ?? 'GBP';
            $otherCodes = array_keys(array_diff_key($current, [$currency => true]));
            $subtitle = $otherCodes === []
                ? 'From subscriptions and platform payments'
                : sprintf('%s payments; also collected in %s', $currency, implode(', ', $otherCodes));

            return [
                (float) ($current[$currency] ?? 0),
                (float) ($previous[$currency] ?? 0),
                $subtitle,
                $currency,
            ];
        }

        $buckets = app(PlatformMrrService::class)->byCurrency(
            $gyms->filter(fn (Gym $gym): bool => $this->isBillableGym($gym)),
        );
        $top = $buckets[0] ?? null;
        $amount = $top !== null ? $top['amountMinor'] / 100 : 0.0;
        $otherCodes = array_column(array_slice($buckets, 1), 'currency');

        $subtitle = match (true) {
            $otherCodes !== [] => sprintf('From active package assignments; more billed in %s', implode(', ', $otherCodes)),
            $amount > 0.0 => 'From active package assignments',
            default => 'No platform payments yet',
        };

        return [$amount, $amount, $subtitle, $top['currency'] ?? 'GBP'];
    }

    private function platformChurnRate(Collection $gyms, Carbon $from, Carbon $to): float
    {
        $churnedInPeriod = $gyms
            ->filter(fn (Gym $gym): bool => $this->gymChurnedBetween($gym, $from, $to))
            ->count();
        $billableGyms = $gyms
            ->filter(fn (Gym $gym): bool => $this->isBillableGym($gym))
            ->count();
        $denominator = $billableGyms + $churnedInPeriod;

        return $denominator > 0 ? ($churnedInPeriod / $denominator) * 100 : 0.0;
    }

    private function gymChurnedBetween(Gym $gym, Carbon $from, Carbon $to): bool
    {
        if (! in_array((string) $gym->subscription_status, ['cancelled', 'expired'], true)) {
            return false;
        }

        $dates = [
            $gym->subscription_ends_at,
            $gym->deactivated_at,
            $gym->updated_at,
        ];

        foreach ($dates as $date) {
            if ($date instanceof \DateTimeInterface && Carbon::instance($date)->betweenIncluded($from, $to)) {
                return true;
            }
        }

        return false;
    }

    private function isBillableGym(Gym $gym): bool
    {
        // Skipped billing puts a gym live on an active subscription status
        // with nothing charged for it, so it is not billable until Stripe
        // starts billing the package.
        if ($gym->isBillingSkipped()) {
            return false;
        }

        return in_array((string) $gym->subscription_status, ['active', 'past_due', 'unpaid', 'cancelling'], true)
            && (bool) $gym->is_active;
    }

    private function statInt(array $stats, array $keys): int
    {
        foreach ($keys as $key) {
            if (array_key_exists($key, $stats) && is_numeric($stats[$key])) {
                return max(0, (int) $stats[$key]);
            }
        }

        return 0;
    }

    private function supportTicketQuery(array $gymIds, array $filters): Builder
    {
        return SupportTicket::query()
            ->platformSupport()
            ->when($gymIds === [], fn (Builder $query) => $query->whereRaw('1 = 0'))
            ->when($gymIds !== [], fn (Builder $query) => $query->whereIn('gym_id', $gymIds))
            ->when($filters['support_status'] !== null, function (Builder $query) use ($filters): void {
                $this->applySupportStatus($query, $filters['support_status']);
            });
    }

    private function growthChart(array $filters, array $gymIds): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $days = max(1, (int) $from->diffInDays($to) + 1);
        $bucketCount = min(8, max(4, (int) ceil($days / 7)));
        $bucketDays = max(1, (int) ceil($days / $bucketCount));
        $labels = [];
        $newMembers = [];
        $activeMemberships = [];
        $revenue = [];

        // Payments arrive in each gym's own currency; the revenue series
        // charts the currency that collected the most over the range.
        $revenueCurrency = $this->paymentQuery($gymIds, $filters)
            ->where('status', 'succeeded')
            ->whereBetween('processed_at', [$from, $to])
            ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') as code, SUM(amount - COALESCE(refund_amount, 0)) as total")
            ->groupBy('code')
            ->orderByDesc('total')
            ->value('code') ?? 'GBP';

        for ($i = 0; $i < $bucketCount; $i++) {
            $bucketStart = $from->copy()->addDays($i * $bucketDays)->startOfDay();
            if ($bucketStart->gt($to)) {
                break;
            }

            $bucketEnd = $bucketStart->copy()->addDays($bucketDays - 1)->endOfDay();
            if ($bucketEnd->gt($to)) {
                $bucketEnd = $to->copy();
            }

            $labels[] = $bucketEnd->format('M j');
            $newMembers[] = $this->memberQuery($gymIds)
                ->whereBetween('created_at', [$bucketStart, $bucketEnd])
                ->count();
            $activeMemberships[] = $this->membershipQuery($gymIds)
                ->where('status', Membership::STATUS_ACTIVE)
                ->where('created_at', '<=', $bucketEnd)
                ->count();
            $revenue[] = (float) $this->paymentQuery($gymIds, $filters)
                ->where('status', 'succeeded')
                ->whereBetween('processed_at', [$bucketStart, $bucketEnd])
                ->whereRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') = ?", [$revenueCurrency])
                ->sum(DB::raw('amount - COALESCE(refund_amount, 0)'));
        }

        return [
            'labels' => $labels,
            'series' => [
                ['name' => 'New Members', 'key' => 'newMembers', 'data' => $newMembers],
                ['name' => 'Active Memberships', 'key' => 'activeMemberships', 'data' => $activeMemberships],
                ['name' => 'Revenue', 'key' => 'revenue', 'data' => $revenue],
            ],
            'currency' => $revenueCurrency,
        ];
    }

    private function recentGyms(Collection $gyms, array $gymIds, array $filters): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();

        return $gyms
            ->sortByDesc(fn (Gym $gym) => $gym->created_at?->timestamp ?? 0)
            ->take(6)
            ->map(function (Gym $gym) use ($from, $to): array {
                $owner = $gym->owners->first();
                // A single gym's payments are one currency in practice; take
                // the largest currency bucket so the label matches the amount.
                $mrrRow = Payment::withoutGymScope()
                    ->where('gym_id', $gym->id)
                    ->where('status', 'succeeded')
                    ->whereBetween('processed_at', [$from, $to])
                    ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') as code, SUM(amount - COALESCE(refund_amount, 0)) as total")
                    ->groupBy('code')
                    ->orderByDesc('total')
                    ->first();

                return [
                    'id' => $gym->id,
                    'name' => $gym->name,
                    'location' => $this->formatLocation($gym),
                    'ownerName' => $owner?->full_name ?? $owner?->name ?? $gym->email ?? 'Platform Admin',
                    'ownerInitials' => $this->initials($owner?->full_name ?? $owner?->name ?? $gym->name),
                    'plan' => $gym->gymPackage?->name ?? $this->statusLabel($gym),
                    'activeMembers' => Membership::withoutGymScope()->where('gym_id', $gym->id)->where('status', Membership::STATUS_ACTIVE)->count(),
                    'mrr' => (float) ($mrrRow->total ?? 0),
                    'currency' => (string) ($mrrRow->code ?? (strtoupper(trim((string) $gym->currency)) ?: 'GBP')),
                    'status' => $this->gymStatus($gym),
                    'joinedAt' => $gym->created_at?->toDateString(),
                    'routes' => [
                        'view' => "/super-admin/gyms/{$gym->id}",
                        'edit' => "/super-admin/gyms/{$gym->id}/edit",
                        'billing' => "/super-admin/billing?gym_id={$gym->id}",
                        'impersonate' => "/super-admin/gyms/{$gym->id}/impersonate",
                    ],
                    'permissions' => [
                        'view' => true,
                        'edit' => true,
                        'billing' => true,
                        'impersonate' => true,
                        'suspend' => true,
                    ],
                ];
            })
            ->values()
            ->all();
    }

    private function platformHealth(): array
    {
        $dbStatus = 'operational';
        $dbValue = 'Operational';
        try {
            DB::select('select 1');
        } catch (\Throwable $exception) {
            $dbStatus = 'down';
            $dbValue = 'Unavailable';
        }

        $openIncidents = Schema::hasTable('server_node_outages')
            ? ServerNodeOutage::query()->where('active', true)->count()
            : 0;
        $degradedNodes = ServerNode::query()
            ->whereIn('health_status', ['degraded', 'draining', 'unreachable', 'down'])
            ->count();
        $failedJobs = Schema::hasTable('failed_jobs') ? DB::table('failed_jobs')->count() : 0;
        $mailConfigured = trim((string) config('mail.default')) !== '';

        $items = [
            ['label' => 'API Uptime', 'value' => $degradedNodes > 0 ? "{$degradedNodes} node issue(s)" : 'Available', 'status' => $degradedNodes > 0 ? 'degraded' : 'operational', 'route' => '/super-admin/infrastructure'],
            ['label' => 'Web Application', 'value' => 'Operational', 'status' => 'operational', 'route' => '/super-admin/infrastructure'],
            ['label' => 'Database', 'value' => $dbValue, 'status' => $dbStatus, 'route' => '/super-admin/infrastructure'],
            ['label' => 'Email Delivery', 'value' => $mailConfigured ? 'Configured' : 'Not configured', 'status' => $mailConfigured ? 'operational' : 'warning', 'route' => '/super-admin/settings'],
            ['label' => 'Background Jobs', 'value' => $failedJobs > 0 ? "{$failedJobs} failed" : 'Operational', 'status' => $failedJobs > 0 ? 'warning' : 'operational', 'route' => '/super-admin/infrastructure'],
            ['label' => 'Open Incidents', 'value' => $openIncidents, 'status' => $openIncidents > 0 ? 'warning' : 'operational', 'route' => '/super-admin/infrastructure'],
        ];

        $overall = collect($items)->contains(fn (array $item) => in_array($item['status'], ['down', 'degraded', 'warning'], true))
            ? 'warning'
            : 'operational';

        return [
            'overallStatus' => $overall,
            'items' => $items,
            'route' => '/super-admin/infrastructure',
        ];
    }

    private function billingSnapshot(Collection $gyms, array $gymIds, array $filters): array
    {
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $pending = $this->paymentQuery($gymIds, array_merge($filters, ['payment_status' => null]))
            ->where('status', 'pending')
            ->whereBetween('created_at', [$from, $to]);
        $successCount = $this->paymentQuery($gymIds, array_merge($filters, ['payment_status' => null]))
            ->where('status', 'succeeded')
            ->whereBetween('processed_at', [$from, $to])
            ->count();
        $failedCount = $this->paymentQuery($gymIds, array_merge($filters, ['payment_status' => null]))
            ->where('status', 'failed')
            ->whereBetween('created_at', [$from, $to])
            ->count();
        $totalProcessed = $successCount + $failedCount;
        $planDistribution = $gyms
            ->groupBy(fn (Gym $gym): string => $gym->gymPackage?->name ?? 'Unassigned')
            ->map(fn (Collection $group, string $name): array => [
                'name' => $name,
                'count' => $group->count(),
            ])
            ->sortBy('name')
            ->values()
            ->all();

        // Pending amounts are per-gym currencies; report the largest bucket
        // with its own currency code rather than a cross-currency sum.
        $pendingRow = (clone $pending)
            ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') as code, SUM(amount) as total")
            ->groupBy('code')
            ->orderByDesc('total')
            ->first();

        return [
            'outstandingInvoices' => [
                'amount' => (float) ($pendingRow->total ?? 0),
                'currency' => (string) ($pendingRow->code ?? 'GBP'),
                'count' => (clone $pending)->count(),
                'route' => '/super-admin/billing/invoices?status=open',
            ],
            'successfulPayments' => [
                'percentage' => $totalProcessed > 0 ? round(($successCount / $totalProcessed) * 100, 1) : 0,
                'label' => 'vs selected date range',
                'route' => '/super-admin/billing/payments?status=paid',
            ],
            'failedPayments' => [
                'percentage' => $totalProcessed > 0 ? round(($failedCount / $totalProcessed) * 100, 1) : 0,
                'count' => $failedCount,
                'route' => '/super-admin/billing/payments?status=failed',
            ],
            'planDistribution' => $planDistribution,
            'totalGyms' => $gyms->count(),
            'route' => '/super-admin/billing',
        ];
    }

    private function recentActivityForFilters(array $filters): array
    {
        $gymIds = $this->filteredGymQuery($filters)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();
        $events = collect();

        Gym::query()
            ->whereIn('id', $gymIds)
            ->whereBetween('created_at', [$from, $to])
            ->latest()
            ->limit(8)
            ->get()
            ->each(function (Gym $gym) use ($events): void {
                $events->push([
                    'id' => "gym-{$gym->id}",
                    'type' => 'gym_created',
                    'title' => 'New gym registered',
                    'description' => "{$gym->name} joined the platform",
                    'createdAt' => $gym->created_at?->toIso8601String(),
                    'route' => "/super-admin/gyms/{$gym->id}",
                ]);
            });

        Payment::withoutGymScope()
            ->whereIn('gym_id', $gymIds)
            ->whereIn('status', ['succeeded', 'failed'])
            ->whereBetween('created_at', [$from, $to])
            ->with('gym:id,name')
            ->latest()
            ->limit(8)
            ->get()
            ->each(function (Payment $payment) use ($events): void {
                $events->push([
                    'id' => "payment-{$payment->id}",
                    'type' => $payment->status === 'failed' ? 'payment_failed' : 'payment_received',
                    'title' => $payment->status === 'failed' ? 'Payment failed' : 'Payment received',
                    'description' => $this->money((float) $payment->amount, $payment->currency ?: 'GBP') . ' from ' . ($payment->gym?->name ?? 'a gym'),
                    'createdAt' => ($payment->processed_at ?? $payment->created_at)?->toIso8601String(),
                    'route' => '/super-admin/billing/payments?status=' . ($payment->status === 'failed' ? 'failed' : 'paid'),
                ]);
            });

        SupportTicket::query()
            ->platformSupport()
            ->whereIn('gym_id', $gymIds)
            ->whereBetween('created_at', [$from, $to])
            ->with('gym:id,name')
            ->latest()
            ->limit(8)
            ->get()
            ->each(function (SupportTicket $ticket) use ($events): void {
                $events->push([
                    'id' => "support-{$ticket->id}",
                    'type' => 'support_ticket_opened',
                    'title' => 'Support ticket created',
                    'description' => $ticket->subject,
                    'createdAt' => $ticket->created_at?->toIso8601String(),
                    'route' => "/super-admin/support/tickets?ticket_id={$ticket->id}",
                ]);
            });

        return $events
            ->sortByDesc(fn (array $event) => $event['createdAt'] ?? '')
            ->take(8)
            ->values()
            ->all();
    }

    private function topGymsForFilters(array $filters, string $sort): array
    {
        $gymIds = $this->filteredGymQuery($filters)->pluck('id')->map(fn ($id): int => (int) $id)->all();
        $from = Carbon::parse($filters['from'])->startOfDay();
        $to = Carbon::parse($filters['to'])->endOfDay();

        $items = Gym::query()
            ->whereIn('id', $gymIds)
            ->get()
            ->map(function (Gym $gym) use ($from, $to): array {
                // Largest currency bucket per gym, so the amount and its
                // currency label always match.
                $mrrRow = Payment::withoutGymScope()
                    ->where('gym_id', $gym->id)
                    ->where('status', 'succeeded')
                    ->whereBetween('processed_at', [$from, $to])
                    ->selectRaw("COALESCE(NULLIF(UPPER(TRIM(currency)), ''), 'GBP') as code, SUM(amount - COALESCE(refund_amount, 0)) as total")
                    ->groupBy('code')
                    ->orderByDesc('total')
                    ->first();
                $activeMembers = Membership::withoutGymScope()
                    ->where('gym_id', $gym->id)
                    ->where('status', Membership::STATUS_ACTIVE)
                    ->count();
                $newMembers = User::query()
                    ->where('gym_id', $gym->id)
                    ->where('role', User::ROLE_MEMBER)
                    ->whereBetween('created_at', [$from, $to])
                    ->count();

                return [
                    'id' => $gym->id,
                    'name' => $gym->name,
                    'activeMembers' => $activeMembers,
                    'mrr' => (float) ($mrrRow->total ?? 0),
                    'currency' => (string) ($mrrRow->code ?? (strtoupper(trim((string) $gym->currency)) ?: 'GBP')),
                    'newMembers' => $newMembers,
                    'route' => "/super-admin/gyms/{$gym->id}",
                ];
            });

        $sorted = match ($sort) {
            'active_members' => $items->sortByDesc('activeMembers'),
            'new_members' => $items->sortByDesc('newMembers'),
            default => $items->sortByDesc('mrr'),
        };

        return $sorted->take(5)->values()->all();
    }

    private function supportTickets(array $gymIds, array $filters): array
    {
        $open = $this->supportTicketQuery($gymIds, array_merge($filters, ['support_status' => null]))
            ->where('status', SupportTicket::STATUS_OPEN)
            ->count();
        $inProgress = $this->supportTicketQuery($gymIds, array_merge($filters, ['support_status' => null]))
            ->whereIn('status', [SupportTicket::STATUS_WAITING_ON_STAFF, SupportTicket::STATUS_WAITING_ON_REQUESTER])
            ->count();
        $resolvedToday = $this->supportTicketQuery($gymIds, array_merge($filters, ['support_status' => null]))
            ->where('status', SupportTicket::STATUS_CLOSED)
            ->whereBetween('closed_at', [now()->startOfDay(), now()->endOfDay()])
            ->count();

        return [
            'open' => ['count' => $open, 'route' => '/super-admin/support/tickets?status=open'],
            'inProgress' => ['count' => $inProgress, 'route' => '/super-admin/support/tickets?status=in_progress'],
            'resolvedToday' => ['count' => $resolvedToday, 'route' => '/super-admin/support/tickets?status=resolved_today'],
            'route' => '/super-admin/support/tickets',
        ];
    }

    private function filterOptions(): array
    {
        return [
            'countries' => Gym::query()->whereNotNull('country')->distinct()->orderBy('country')->pluck('country')->values()->all(),
            'plans' => GymPackage::query()->orderBy('display_order')->orderBy('name')->get(['code', 'name'])->map(fn (GymPackage $package): array => [
                'value' => $package->code ?: strtolower($package->name),
                'label' => $package->name,
            ])->values()->all(),
            'gymStatuses' => [
                ['value' => 'active', 'label' => 'Active'],
                ['value' => 'trial', 'label' => 'Trial'],
                ['value' => 'pending_setup', 'label' => 'Pending Setup'],
                ['value' => 'suspended', 'label' => 'Suspended'],
                ['value' => 'cancelled', 'label' => 'Cancelled'],
            ],
            'paymentStatuses' => [
                ['value' => 'paid', 'label' => 'Paid'],
                ['value' => 'open', 'label' => 'Open'],
                ['value' => 'failed', 'label' => 'Failed'],
                ['value' => 'refunded', 'label' => 'Refunded'],
            ],
            'supportStatuses' => [
                ['value' => 'open', 'label' => 'Open'],
                ['value' => 'in_progress', 'label' => 'In Progress'],
                ['value' => 'resolved_today', 'label' => 'Resolved Today'],
                ['value' => 'closed', 'label' => 'Closed'],
            ],
            'gyms' => Gym::query()->orderBy('name')->limit(100)->get(['id', 'name'])->map(fn (Gym $gym): array => [
                'value' => $gym->id,
                'label' => $gym->name,
            ])->values()->all(),
        ];
    }

    private function filtersFromRequest(Request $request): array
    {
        $to = $this->parseDate($request->query('to')) ?? now();
        $from = $this->parseDate($request->query('from')) ?? $to->copy()->subDays(29);

        if ($from->gt($to)) {
            [$from, $to] = [$to, $from];
        }

        return [
            'from' => $from->toDateString(),
            'to' => $to->toDateString(),
            'node_id' => $this->nullableInt($request->query('node_id')),
            'gym_id' => $this->nullableInt($request->query('gym_id')),
            'country' => $this->nullableString($request->query('country')),
            'plan' => $this->nullableString($request->query('plan')),
            'status' => $this->nullableString($request->query('status')),
            'payment_status' => $this->nullableString($request->query('payment_status')),
            'support_status' => $this->nullableString($request->query('support_status')),
        ];
    }

    private function quickActions(): array
    {
        return [
            ['label' => 'Add New Gym', 'description' => 'Onboard a new gym', 'icon' => 'plus', 'route' => '/super-admin/gyms/create', 'permission' => 'create_gym'],
            ['label' => 'View Reports', 'description' => 'Analytics and insights', 'icon' => 'chart', 'route' => '/super-admin/reports', 'permission' => 'view_reports'],
            ['label' => 'Manage Users', 'description' => 'Platform user management', 'icon' => 'users', 'route' => '/super-admin/users', 'permission' => 'manage_users'],
            ['label' => 'Platform Settings', 'description' => 'System configuration', 'icon' => 'settings', 'route' => '/super-admin/settings', 'permission' => 'platform_settings'],
            ['label' => 'Send Announcement', 'description' => 'Broadcast to gyms', 'icon' => 'megaphone', 'route' => '/super-admin/reach/announcements/create', 'permission' => 'send_announcement'],
        ];
    }

    private function dashboardRoutes(): array
    {
        return [
            'dashboard' => '/super-admin/dashboard',
            'gyms' => '/super-admin/gyms',
            'billing' => '/super-admin/billing',
            'shop' => '/super-admin/shop',
            'reach' => '/super-admin/reach',
            'reports' => '/super-admin/reports',
            'infrastructure' => '/super-admin/infrastructure',
            'support' => '/super-admin/support',
            'settings' => '/super-admin/settings',
            'notifications' => '/super-admin/notifications',
            'activity' => '/super-admin/activity',
        ];
    }

    private function permissions(): array
    {
        return [
            'impersonate_gym' => true,
            'suspend_gym' => true,
            'delete_gym' => true,
            'edit_billing' => true,
            'send_announcement' => true,
            'manage_users' => true,
            'platform_settings' => true,
            'export_reports' => true,
        ];
    }

    private function gymCountCreatedBetween(array $filters, Carbon $from, Carbon $to): int
    {
        return $this->filteredGymQuery($filters)
            ->whereBetween('created_at', [$from, $to])
            ->count();
    }

    private function applySupportStatus(Builder $query, string $status): void
    {
        match ($status) {
            'open' => $query->where('status', SupportTicket::STATUS_OPEN),
            'in_progress' => $query->whereIn('status', [SupportTicket::STATUS_WAITING_ON_STAFF, SupportTicket::STATUS_WAITING_ON_REQUESTER]),
            'resolved_today' => $query->where('status', SupportTicket::STATUS_CLOSED)->whereBetween('closed_at', [now()->startOfDay(), now()->endOfDay()]),
            'closed' => $query->where('status', SupportTicket::STATUS_CLOSED),
            default => $query->where('status', $status),
        };
    }

    private function normalizePaymentStatus(?string $status): ?string
    {
        return match ($status) {
            'paid' => 'succeeded',
            'open' => 'pending',
            default => $status,
        };
    }

    private function trendPercent(float|int $current, float|int $previous): float
    {
        if ((float) $previous === 0.0) {
            return (float) $current > 0 ? 100.0 : 0.0;
        }

        return round((((float) $current - (float) $previous) / abs((float) $previous)) * 100, 1);
    }

    private function trendDirection(float|int $current, float|int $previous): string
    {
        return (float) $current >= (float) $previous ? 'up' : 'down';
    }

    private function countrySubtitle(Collection $gyms): string
    {
        $countries = $gyms->pluck('country')->filter()->unique()->count();

        if ($countries <= 0) {
            return 'No countries yet';
        }

        return 'Across ' . $countries . ' ' . ($countries === 1 ? 'country' : 'countries');
    }

    private function formatLocation(Gym $gym): string
    {
        $parts = array_values(array_filter([$gym->city, $gym->country]));

        return $parts !== [] ? implode(', ', $parts) : 'Global';
    }

    private function statusLabel(Gym $gym): string
    {
        return ucfirst(str_replace('_', ' ', (string) ($gym->subscription_status ?: 'Unassigned')));
    }

    private function gymStatus(Gym $gym): string
    {
        if (! $gym->is_active) {
            return 'suspended';
        }

        return match ((string) $gym->subscription_status) {
            'trial', 'active_trial' => 'trial',
            'cancelled', 'expired' => 'cancelled',
            'none', 'incomplete', 'pending' => 'pending_setup',
            default => 'active',
        };
    }

    private function ticketStatusLabel(?string $status): string
    {
        return ucfirst(str_replace('_', ' ', (string) $status));
    }

    private function money(float $amount, string $currency = 'GBP'): string
    {
        $symbol = strtoupper($currency) === 'GBP' ? 'GBP ' : strtoupper($currency) . ' ';

        return $symbol . number_format($amount, 2);
    }

    private function initials(string $name): string
    {
        $parts = preg_split('/\s+/', trim($name)) ?: [];
        $first = $parts[0] ?? 'A';
        $second = $parts[1] ?? '';

        return strtoupper(substr($first, 0, 1) . substr($second, 0, 1));
    }

    private function normalizeRoute(string $route): string
    {
        if (str_starts_with($route, '/admin/servers')) {
            return str_replace('/admin/servers', '/super-admin/infrastructure', $route);
        }

        if (str_starts_with($route, '/admin/')) {
            return str_replace('/admin/', '/super-admin/', $route);
        }

        return $route !== '' ? $route : '/super-admin/notifications';
    }

    private function reportSearchResults(string $query): array
    {
        $reports = [
            ['type' => 'report', 'title' => 'Member reports', 'subtitle' => 'Platform members and registrations', 'route' => '/super-admin/reports/members'],
            ['type' => 'report', 'title' => 'Membership reports', 'subtitle' => 'Active, cancelled, and expired memberships', 'route' => '/super-admin/reports/memberships'],
            ['type' => 'report', 'title' => 'Revenue reports', 'subtitle' => 'Platform billing and payments', 'route' => '/super-admin/reports/revenue'],
            ['type' => 'report', 'title' => 'Churn reports', 'subtitle' => 'Membership churn analysis', 'route' => '/super-admin/reports/churn'],
        ];

        $needle = strtolower($query);

        return array_values(array_filter($reports, fn (array $report): bool => str_contains(strtolower($report['title'] . ' ' . $report['subtitle']), $needle)));
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function periodDates(string $period, string $fallbackFrom, string $fallbackTo): array
    {
        return match ($period) {
            'last_month' => [now()->subMonthNoOverflow()->startOfMonth(), now()->subMonthNoOverflow()->endOfMonth()],
            'this_month' => [now()->startOfMonth(), now()->endOfMonth()],
            default => [Carbon::parse($fallbackFrom)->startOfDay(), Carbon::parse($fallbackTo)->endOfDay()],
        };
    }

    private function parseDate(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function nullableInt(mixed $value): ?int
    {
        if ($value === null || $value === '' || $value === 'null') {
            return null;
        }

        return is_numeric($value) ? (int) $value : null;
    }

    private function nullableString(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        return $value !== '' && $value !== 'null' ? $value : null;
    }

    private function authorizeSuperAdmin(Request $request): void
    {
        abort_unless($request->user()?->isSoftwareAdmin(), 403);
    }
}
