<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Mail\GymOwnerWelcomeMail;
use App\Mail\ReachCampaignMail;
use App\Models\AuditLog;
use App\Models\ClusterSyncJob;
use App\Models\EmailLog;
use App\Models\Gym;
use App\Models\GymNetwork;
use App\Models\GymPackage;
use App\Models\GymPaymentConnection;
use App\Models\ReachAutomationSetting;
use App\Models\ReachEmailTemplate;
use App\Models\ServerNode;
use App\Models\TenantMigration;
use App\Models\User;
use App\Notifications\GymSignupFormNotification;
use App\Services\AdminGymOwnerClusterService;
use App\Services\CloudflareSaasService;
use App\Services\CloudflareTunnelService;
use App\Services\ClusterSessionLogoutService;
use App\Services\CustomDomainHostnames;
use App\Services\GymDataPurgeService;
use App\Services\GymPlatformSubscriptionCanceller;
use App\Services\MailcowProvisioningService;
use App\Services\MemberCsvService;
use App\Services\PackageAddonConfigService;
use App\Services\PlatformMrrService;
use App\Services\SkipBillingService;
use App\Services\ReachConversationAliasService;
use App\Services\ReachEmailPersonalization;
use App\Services\ReachMailcastSetupService;
use App\Services\ServerConnector;
use App\Services\SoftDeletePurgeService;
use App\Services\TenantMigrationService;
use App\Services\TenantProvisioningService;
use App\Support\Billing\MembershipPlanCurrencySync;
use App\Support\CsvCell;
use App\Support\EmailConsent;
use App\Support\PlatformSubdomains;
use App\Support\Settings\GymGeneralOptions;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminGymController extends Controller
{
    use BuildsPaginationWindow;
    use ReadsScalarQueryInput;

    /**
     * The migration form's target field. Both renderers of the gym view take
     * this from the payload rather than spelling it out, so a rename here
     * cannot leave the form posting a name moveTenant does not validate.
     */
    public const MOVE_TENANT_TARGET_FIELD = 'target_server_id';

    /**
     * Said when an admin asks for an onboarding reminder or domain email.
     * Neither email exists yet, so nothing is sent and nothing is recorded.
     */
    public const ONBOARDING_EMAILS_NOT_AVAILABLE = 'Reminder emails are not available yet, so nothing was sent. Please email or call the gym owner yourself.';

    /**
     * Billing states an admin can pick on the Edit gym form.
     */
    private const SUBSCRIPTION_STATUS_LABELS = [
        'active' => 'Active',
        'trial' => 'Trial',
        'active_trial' => 'Active Trial',
        'past_due' => 'Past Due',
        'cancelled' => 'Cancelled',
    ];

    /**
     * The statuses the Edit gym form offers and accepts for this gym: the
     * pickable list plus whatever the gym holds now. Other code stores states
     * the list lacks (Stop skip billing leaves "inactive", signup leaves
     * "none"), and the form sends the stored value back on every save, so
     * without it those gyms could not be saved at all. Keeping the current
     * value is allowed; moving another gym into such a state still is not.
     *
     * @return list<string>
     */
    private function editableSubscriptionStatuses(Gym $gym): array
    {
        $statuses = array_keys(self::SUBSCRIPTION_STATUS_LABELS);
        $current = trim((string) $gym->getOriginal('subscription_status'));

        if ($current !== '' && ! in_array($current, $statuses, true)) {
            $statuses[] = $current;
        }

        return $statuses;
    }

    /**
     * Ensure user is a software admin.
     */
    protected function authorizeAdmin(Request $request): void
    {
        if (! $request->user()->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * Ensure this action can only be performed on the admin node.
     */
    protected function requireAdminNode(): void
    {
        if (config('cluster.node_role') !== 'admin') {
            abort(403, 'This action is only available on the admin node.');
        }
    }

    /**
     * Sync admin-side gym metadata/settings to the hosting child node when needed.
     *
     * @param  array<int, string>  $clearedGymFields  Fields this edit emptied; see TenantProvisioningService::syncGymToNode.
     * @return string|null Warning message when sync fails, otherwise null.
     */
    protected function syncGymToHostingNodeIfNeeded(Gym $gym, bool $forceBiometricClear = false, array $clearedGymFields = []): ?string
    {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $gym->loadMissing('serverNode');
        $targetNode = $gym->serverNode;
        if (! $targetNode || $targetNode->is_admin_node) {
            return null;
        }

        $result = app(TenantProvisioningService::class)->syncGymToNode($gym, $targetNode, $forceBiometricClear, $clearedGymFields);
        if ((bool) ($result['success'] ?? false)) {
            return isset($result['warning']) ? 'Gym settings were saved. '.$result['warning'] : null;
        }

        $reason = (string) ($result['message'] ?? 'unknown error');

        return "Gym settings were saved on the admin node, but sync to {$targetNode->name} failed: {$reason}";
    }

    /**
     * What a hosting node is sent about each gym's network: the network it
     * is in, that network's package and the gym's database.
     *
     * @param  array<int, int>  $gymIds
     * @return array<int, array{0: mixed, 1: mixed, 2: mixed}>
     */
    private function networkStateOfGyms(array $gymIds): array
    {
        if ($gymIds === []) {
            return [];
        }

        return Gym::query()
            ->with('gymNetwork')
            ->whereIn('id', $gymIds)
            ->get()
            ->mapWithKeys(static fn (Gym $gym): array => [
                (int) $gym->id => [$gym->gym_network_id, $gym->gymNetwork?->gym_package_id, $gym->tenant_database],
            ])
            ->all();
    }

    /**
     * Editing one gym's network also changes the gyms linked to it or
     * unlinked from it. A node only learns a gym's network package and
     * database from that gym's own push, so each other gym this save changed
     * is pushed to its node as well.
     *
     * @param  array<int, array{0: mixed, 1: mixed, 2: mixed}>  $stateBefore  From networkStateOfGyms(), read before the save.
     * @return list<string> One warning per gym whose node did not take the change.
     */
    private function syncOtherGymsChangedByNetworkEdit(array $stateBefore): array
    {
        $warnings = [];

        foreach ($this->networkStateOfGyms(array_keys($stateBefore)) as $gymId => $stateNow) {
            if ($stateNow == $stateBefore[$gymId]) {
                continue;
            }

            $otherGym = Gym::query()->find($gymId);
            if (! $otherGym) {
                continue;
            }

            $warning = $this->syncGymToHostingNodeIfNeeded($otherGym);
            if ($warning !== null) {
                $warnings[] = "{$otherGym->name}: {$warning}";
            }
        }

        return $warnings;
    }

    /**
     * The gym columns an edit empties: a value the gym has now that the edit
     * sets to null or blank.
     *
     * @param  array<string, mixed>  $gymUpdate
     * @return list<string>
     */
    private function gymFieldsEmptiedBy(Gym $gym, array $gymUpdate): array
    {
        $emptied = [];
        foreach ($gymUpdate as $key => $value) {
            if (! is_string($key) || ($value !== null && $value !== '')) {
                continue;
            }

            $current = $gym->getAttribute($key);
            if ($current !== null && $current !== '') {
                $emptied[] = $key;
            }
        }

        return $emptied;
    }

    /**
     * After the admin changes a gym's currency: which membership plans are
     * still in their old currency, and why. Null when every plan moved.
     *
     * Run after the save has been sent to the hosting node, because for a gym
     * hosted elsewhere the plans only move once the change arrives there.
     */
    private function planCurrencyWarningForEditedGym(Gym $gym, ?string $syncWarning): ?string
    {
        $currency = (string) $gym->currency;
        $command = 'php artisan membership-plans:follow-gym-currency';

        // The plans live on the hosting node, which moves them when this save
        // reaches it. The admin node cannot see which ones stayed.
        if (MembershipPlanCurrencySync::gymIsHostedOnAnotherNode($gym)) {
            $nodeName = (string) ($gym->serverNode?->name ?? 'the hosting server');

            if ($syncWarning !== null) {
                return "The membership plans on {$nodeName} are still in the old currency, because this change did not reach {$nodeName}. They move when it does.";
            }

            return "Membership plans move to {$currency} on {$nodeName}, except plans the gym is still collecting on in the old currency. "
                ."To see which plans stayed, run {$command} {$gym->uuid} --dry-run on {$nodeName}.";
        }

        try {
            $offCurrency = MembershipPlanCurrencySync::plansOffGymCurrency($gym);
            if ($offCurrency === []) {
                return null;
            }

            // What the automatic move does with these plans now: plans the gym
            // is still collecting on are held on purpose. Any other plan still
            // here means the move failed as the gym was saved (it is logged
            // and not raised), so it must not be reported as held.
            $preview = MembershipPlanCurrencySync::alignForGym($gym, 'admin_edit_check', false, true);
        } catch (\Throwable $e) {
            report($e);

            return "Could not check which membership plans moved to {$currency}. Run {$command} {$gym->id} --dry-run on this server to see.";
        }

        $held = array_flip($preview['held']);
        $heldPlans = array_values(array_filter($offCurrency, static fn (array $plan): bool => isset($held[$plan['id']])));
        $stuckPlans = array_values(array_filter($offCurrency, static fn (array $plan): bool => ! isset($held[$plan['id']])));

        $lines = [];
        if ($heldPlans !== []) {
            $lines[] = sprintf(
                'These membership plans still charge in their old currency, because the gym is still collecting in it: %s. '
                .'Once the owner agrees to the switch, run %s %d --dry-run on this server to check what moves, then run it again with --force.',
                $this->planCurrencyList($heldPlans),
                $command,
                (int) $gym->id,
            );
        }
        if ($stuckPlans !== []) {
            $lines[] = sprintf(
                'These membership plans did not move to %s, although nothing is collecting in their old currency: %s. '
                .'Run %s %d on this server to move them.',
                $currency,
                $this->planCurrencyList($stuckPlans),
                $command,
                (int) $gym->id,
            );
        }

        return implode(' ', $lines);
    }

    /**
     * "Peak Monthly (GBP), Old Plan (GBP, deleted)", at most ten named.
     *
     * @param  list<array{id: int, name: string, currency: string, deleted: bool}>  $plans
     */
    private function planCurrencyList(array $plans): string
    {
        $shown = array_map(
            static fn (array $plan): string => sprintf(
                '%s (%s%s)',
                $plan['name'] !== '' ? $plan['name'] : 'Plan #'.$plan['id'],
                $plan['currency'],
                $plan['deleted'] ? ', deleted' : '',
            ),
            array_slice($plans, 0, 10),
        );

        return implode(', ', $shown).(count($plans) > 10 ? sprintf(' and %d more', count($plans) - 10) : '');
    }

    /**
     * Display a listing of all gyms.
     */
    public function index(Request $request): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $perPage = (int) $request->input('per_page', 25);
        if (! in_array($perPage, [10, 25, 50, 100], true)) {
            $perPage = 25;
        }

        $query = Gym::withTrashed()
            ->with('serverNode')
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')]);

        // Search
        if ($search = $this->scalarInput($request, 'search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('subdomain', 'like', "%{$search}%")
                    ->orWhere('custom_domain', 'like', "%{$search}%");
            });
        }

        // Status filter (including deleted rows)
        $status = $this->scalarInput($request, 'status', '');
        if ($status === 'active') {
            $query->where('is_active', true)->whereNull('deleted_at');
        } elseif ($status === 'inactive') {
            $query->where('is_active', false)->whereNull('deleted_at');
        } elseif ($status === 'deleted') {
            $query->onlyTrashed();
        }

        $plan = $this->scalarInput($request, 'plan', '');
        if ($plan === 'pro') {
            $query->where('subscription_status', 'active');
        } elseif ($plan === 'starter') {
            $query->whereIn('subscription_status', ['trial', 'active_trial', 'none', '']);
        }

        $region = trim($this->scalarInput($request, 'region', ''));
        if ($region !== '') {
            $query->where('country', $region);
        }

        $server = trim($this->scalarInput($request, 'server', ''));
        if ($server === 'local') {
            $query->whereNull('server_node_id');
        } elseif (ctype_digit($server)) {
            $query->where('server_node_id', (int) $server);
        }

        $customDomain = $this->scalarInput($request, 'custom_domain', '');
        if ($customDomain === 'custom') {
            $query->whereNotNull('custom_domain')->where('custom_domain', '!=', '');
        } elseif ($customDomain === 'platform') {
            $query->where(function ($domainQuery): void {
                $domainQuery->whereNull('custom_domain')->orWhere('custom_domain', '');
            })->whereNotNull('subdomain')->where('subdomain', '!=', '');
        } elseif ($customDomain === 'missing') {
            $query->where(function ($domainQuery): void {
                $domainQuery->where(function ($customQuery): void {
                    $customQuery->whereNull('custom_domain')->orWhere('custom_domain', '');
                })->where(function ($subdomainQuery): void {
                    $subdomainQuery->whereNull('subdomain')->orWhere('subdomain', '');
                });
            });
        }

        $subscription = trim($this->scalarInput($request, 'subscription', ''));
        if ($subscription !== '') {
            $query->where('subscription_status', $subscription);
        }

        $gyms = $query->orderBy('created_at', 'desc')->paginate($perPage)->withQueryString();

        // Build a lookup of gym stats from remote server nodes so that the
        // index view can show accurate member/membership counts for gyms
        // hosted on client nodes.
        //
        // Strategy:
        // 1. Start with cached heartbeat data (cheap, no network call).
        // 2. For any remote gym whose UUID is missing from heartbeat data,
        //    make a live API call to the relevant node to fetch real-time stats.
        $remoteGymStats = [];
        if (config('cluster.node_role') === 'admin') {
            $remoteNodeIds = $gyms->pluck('server_node_id')->filter()->unique()->values()->toArray();
            if (! empty($remoteNodeIds)) {
                $nodes = ServerNode::whereIn('id', $remoteNodeIds)->where('is_admin_node', false)->get()->keyBy('id');

                // Phase 1: heartbeat-based stats.
                foreach ($nodes as $node) {
                    foreach ($node->getGymStats() as $uuid => $stats) {
                        $remoteGymStats[$uuid] = $stats;
                    }
                }

                // Phase 2: live-fetch for any gyms still missing from heartbeat data.
                $missingByNode = [];
                foreach ($gyms as $gym) {
                    if ($gym->server_node_id && isset($nodes[$gym->server_node_id]) && ! isset($remoteGymStats[$gym->uuid])) {
                        $missingByNode[$gym->server_node_id][] = $gym->uuid;
                    }
                }

                if (! empty($missingByNode)) {
                    $connector = app(ServerConnector::class);
                    foreach ($missingByNode as $nodeId => $uuids) {
                        $node = $nodes[$nodeId] ?? null;
                        if (! $node) {
                            continue;
                        }
                        try {
                            $response = $connector->toNode($node)
                                ->timeout(10)
                                ->post('/api/internal/gym-stats', ['gym_uuids' => $uuids]);

                            if ($response->successful() && $response->json('success')) {
                                foreach ($response->json('gym_stats', []) as $uuid => $stats) {
                                    $remoteGymStats[$uuid] = $stats;
                                }
                            }
                        } catch (\Throwable $e) {
                            // Silently ignore; the view will fall back to the local (zero) counts.
                        }
                    }
                }
            }
        }

        $softDeletedRowsByTable = app(SoftDeletePurgeService::class)->countAllSoftDeletedRows();
        $totalSoftDeletedRows = array_sum($softDeletedRowsByTable);
        $softDeletedGymCount = Gym::onlyTrashed()->count();
        $subdomainBaseDomain = app(CloudflareSaasService::class)->baseDomain();
        $adminGymsPayload = $this->buildAdminGymsPayload(
            $request,
            $gyms,
            $remoteGymStats,
            $subdomainBaseDomain,
            $softDeletedRowsByTable,
            $totalSoftDeletedRows,
            $softDeletedGymCount
        );

        if ($request->expectsJson()) {
            return response()->json($adminGymsPayload);
        }

        return view('admin.gyms.index', compact('adminGymsPayload'));
    }

    private function buildAdminGymsPayload(
        Request $request,
        mixed $gyms,
        array $remoteGymStats,
        string $subdomainBaseDomain,
        array $softDeletedRowsByTable,
        int $totalSoftDeletedRows,
        int $softDeletedGymCount
    ): array {
        $allGyms = Gym::withTrashed()
            ->with(['serverNode', 'gymPackage'])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('created_at')
            ->get();
        $liveGyms = $allGyms->filter(fn (Gym $gym): bool => $gym->deleted_at === null);
        $activeGyms = $liveGyms->filter(fn (Gym $gym): bool => (bool) ($gym->is_active ?? true));
        $pendingApprovalGymIds = $this->adminPendingApprovalGymIds();
        $pendingApproval = $pendingApprovalGymIds->count();
        $trialExpiringSoon = $liveGyms
            ->filter(fn (Gym $gym): bool => in_array((string) $gym->subscription_status, ['trial', 'active_trial'], true))
            ->filter(fn (Gym $gym): bool => $gym->trial_ends_at !== null && $gym->trial_ends_at->isBetween(now(), now()->addDays(7)))
            ->count();
        $onboardingInProgress = $liveGyms
            ->filter(fn (Gym $gym): bool => ! (bool) ($gym->is_active ?? true))
            ->count();
        $failedPayments = $liveGyms
            ->filter(fn (Gym $gym): bool => in_array((string) $gym->subscription_status, ['past_due', 'unpaid', 'incomplete'], true))
            ->count();
        // Each gym is priced in its own billing currency and price lists differ
        // per currency, so the KPI reports the largest currency bucket and
        // names the others instead of summing across currencies.
        $mrrBuckets = app(PlatformMrrService::class)->byCurrency(
            $liveGyms->filter(fn (Gym $gym): bool => (string) $gym->subscription_status === 'active'),
        );
        $topMrrBucket = $mrrBuckets[0] ?? null;
        $platformMrr = $topMrrBucket !== null ? $topMrrBucket['amountMinor'] / 100 : 0.0;
        $platformMrrCurrency = $topMrrBucket['currency'] ?? 'GBP';
        $otherMrrCurrencies = array_column(array_slice($mrrBuckets, 1), 'currency');
        $hasPlatformMrrData = $platformMrr > 0;
        $recentWindowStart = now()->subDays(30);
        $previousWindowStart = now()->subDays(60);
        $recentSignups = Gym::query()->where('created_at', '>=', $recentWindowStart)->count();
        $previousSignups = Gym::query()
            ->whereBetween('created_at', [$previousWindowStart, $recentWindowStart])
            ->count();
        $growthTrend = $this->formatAdminTrend($recentSignups, $previousSignups);
        $activeTrend = $this->formatAdminTrend(
            $activeGyms->filter(fn (Gym $gym): bool => $gym->created_at !== null && $gym->created_at->greaterThanOrEqualTo($recentWindowStart))->count(),
            $activeGyms->filter(fn (Gym $gym): bool => $gym->created_at !== null && $gym->created_at->between($previousWindowStart, $recentWindowStart))->count()
        );
        $pendingTrend = $this->formatAdminTrend(
            $this->adminPendingApprovalGymIds($recentWindowStart)->count(),
            $this->adminPendingApprovalGymIds($previousWindowStart, $recentWindowStart)->count()
        );
        $onboardingTrend = $this->formatAdminTrend(
            $liveGyms->filter(fn (Gym $gym): bool => ! (bool) ($gym->is_active ?? true) && $gym->created_at !== null && $gym->created_at->greaterThanOrEqualTo($recentWindowStart))->count(),
            $liveGyms->filter(fn (Gym $gym): bool => ! (bool) ($gym->is_active ?? true) && $gym->created_at !== null && $gym->created_at->between($previousWindowStart, $recentWindowStart))->count()
        );

        $tableRows = $gyms->getCollection()
            ->map(fn (Gym $gym): array => $this->buildAdminGymRow($gym, $remoteGymStats, $subdomainBaseDomain))
            ->values()
            ->all();

        return [
            'meta' => [
                'title' => 'All Gyms',
                'subtitle' => 'Manage and monitor all signed-up gyms across the platform.',
                'generatedAt' => now()->toIso8601String(),
            ],
            'routes' => [
                'index' => route('admin.gyms.index', absolute: false),
                'create' => route('admin.gyms.create', absolute: false),
                'users' => route('admin.users.index', absolute: false),
                'infrastructure' => route('admin.servers.index', absolute: false),
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'status' => $this->scalarInput($request, 'status', ''),
                'plan' => $this->scalarInput($request, 'plan', ''),
                'region' => $this->scalarInput($request, 'region', ''),
                'server' => $this->scalarInput($request, 'server', ''),
                'custom_domain' => $this->scalarInput($request, 'custom_domain', ''),
                'subscription' => $this->scalarInput($request, 'subscription', ''),
                'per_page' => (int) $gyms->perPage(),
            ],
            'filterOptions' => $this->buildAdminGymFilterOptions(),
            'metrics' => [
                [
                    'id' => 'totalGyms',
                    'label' => 'Total Gyms',
                    'value' => number_format($liveGyms->count()),
                    'trend' => $growthTrend['label'],
                    'direction' => $growthTrend['direction'],
                    'tone' => 'blue',
                    'icon' => 'building',
                ],
                [
                    'id' => 'activeGyms',
                    'label' => 'Active Gyms',
                    'value' => number_format($activeGyms->count()),
                    'trend' => $activeTrend['label'],
                    'direction' => $activeTrend['direction'],
                    'tone' => 'green',
                    'icon' => 'check',
                ],
                [
                    'id' => 'pendingApproval',
                    'label' => 'Pending Approval',
                    'value' => number_format($pendingApproval),
                    'trend' => $pendingTrend['label'],
                    'direction' => $pendingTrend['direction'],
                    'tone' => 'orange',
                    'icon' => 'clock',
                ],
                [
                    'id' => 'onboarding',
                    'label' => 'Onboarding In Progress',
                    'value' => number_format($onboardingInProgress),
                    'trend' => $onboardingTrend['label'],
                    'direction' => $onboardingTrend['direction'],
                    'tone' => 'purple',
                    'icon' => 'rocket',
                ],
                [
                    'id' => 'trialExpiring',
                    'label' => 'Trial Expiring Soon',
                    'value' => number_format($trialExpiringSoon),
                    'trend' => 'Unavailable',
                    'direction' => 'flat',
                    'tone' => 'red',
                    'icon' => 'alert',
                ],
                [
                    'id' => 'mrr',
                    'label' => 'MRR (Platform)',
                    'value' => $hasPlatformMrrData ? $platformMrrCurrency.' '.number_format($platformMrr, 0) : '-',
                    'trend' => match (true) {
                        $otherMrrCurrencies !== [] => 'More billed in '.implode(', ', $otherMrrCurrencies),
                        $hasPlatformMrrData => 'Unavailable',
                        default => 'No billing data',
                    },
                    'direction' => 'flat',
                    'tone' => 'green',
                    'icon' => 'money',
                ],
            ],
            'insights' => $this->buildAdminGymInsights($liveGyms),
            'table' => [
                'rows' => $tableRows,
                'total' => (int) $gyms->total(),
                'from' => (int) ($gyms->firstItem() ?? 0),
                'to' => (int) ($gyms->lastItem() ?? 0),
            ],
            'pagination' => [
                'currentPage' => (int) $gyms->currentPage(),
                'lastPage' => (int) $gyms->lastPage(),
                'perPage' => (int) $gyms->perPage(),
                'total' => (int) $gyms->total(),
                'prevUrl' => $gyms->previousPageUrl(),
                'nextUrl' => $gyms->nextPageUrl(),
                'pages' => $this->paginationWindow($gyms),
            ],
            'sidebar' => [
                'recentSignups' => $this->buildAdminRecentSignupPanel($liveGyms),
                'actionRequired' => [
                    'badge' => $pendingApproval + $onboardingInProgress + $trialExpiringSoon + $failedPayments + $softDeletedGymCount,
                    'items' => [
                        [
                            'label' => number_format($pendingApproval).' gyms awaiting approval',
                            'description' => 'Review and approve new signups',
                            'tone' => 'red',
                        ],
                        [
                            'label' => number_format($onboardingInProgress).' onboarding in progress',
                            'description' => 'Follow up on stalled onboarding',
                            'tone' => 'orange',
                        ],
                        [
                            'label' => number_format($trialExpiringSoon).' trials expiring soon',
                            'description' => 'Reach out before trial ends',
                            'tone' => 'amber',
                        ],
                        [
                            'label' => number_format($failedPayments).' payment issues',
                            'description' => 'Subscriptions with failed payments',
                            'tone' => 'red',
                        ],
                    ],
                ],
                'infrastructure' => $this->buildAdminInfrastructurePanel(),
                'growth' => [
                    'total' => number_format($liveGyms->count()),
                    'trend' => $growthTrend['label'],
                    'direction' => $growthTrend['direction'],
                    'series' => $this->buildAdminGymGrowthSeries(),
                ],
            ],
            'softDeletes' => [
                'totalRows' => $totalSoftDeletedRows,
                'gymCount' => $softDeletedGymCount,
                'tables' => $softDeletedRowsByTable,
            ],
        ];
    }

    private function adminPendingApprovalGymIds(?Carbon $createdFrom = null, ?Carbon $createdUntil = null): Collection
    {
        $query = User::query()
            ->awaitingApproval()
            ->whereIn('role', [User::ROLE_GYM_OWNER, User::ROLE_GYM_MANAGER])
            ->whereNotNull('gym_id')
            ->whereHas('gym', fn ($gymQuery) => $gymQuery->whereNull('deleted_at'));

        if ($createdFrom !== null && $createdUntil !== null) {
            $query->whereBetween('created_at', [$createdFrom, $createdUntil]);
        } elseif ($createdFrom !== null) {
            $query->where('created_at', '>=', $createdFrom);
        }

        return $query
            ->distinct()
            ->pluck('gym_id')
            ->filter(fn ($gymId): bool => $gymId !== null)
            ->map(fn ($gymId): int => (int) $gymId)
            ->unique()
            ->values();
    }

    private function buildAdminGymEditPayload(
        Request $request,
        Gym $gym,
        mixed $allGyms,
        mixed $packages,
        array $linkedGymIds,
        ?int $networkPackageId,
        string $subdomainBaseDomain,
        array $customDomainSetup,
        ?string $gymPublicHostname,
        ?string $sourceNodeUrlHost,
        bool $sourceNodeHostnameConflict,
        ?string $hostingNodeUrl,
        string $hostingNodeLabel,
        array $biometricTunnel,
        bool $biometricTunnelExists
    ): array {
        $baseDomain = trim(mb_strtolower($subdomainBaseDomain), '.');
        $subdomain = (string) old('subdomain', $gym->subdomain);
        $customDomain = (string) old('custom_domain', $gym->custom_domain);
        $platformHostname = trim($subdomain) !== '' && $baseDomain !== ''
            ? trim(mb_strtolower($subdomain), '.').'.'.$baseDomain
            : null;
        $activeLoginUrl = trim($customDomain) !== ''
            ? 'https://'.trim(mb_strtolower($customDomain), '.')
            : ($platformHostname !== null ? 'https://'.$platformHostname.'/login' : null);
        $reachPackage = $gym->effectiveGymPackage();
        $errorBag = $request->session()->get('errors');
        $errors = is_object($errorBag) && method_exists($errorBag, 'getBag')
            ? $errorBag->getBag('default')->getMessages()
            : [];
        $trialEndsAt = old(
            'trial_ends_at',
            $this->formatAdminGymEditDateTime($gym->trial_ends_at)
        );
        $supportEmail = (string) old('support_email', $gym->getSetting('support.email', ''));
        if ($supportEmail === '') {
            $domainForSupportEmail = trim((string) ($gym->custom_domain ?: ''), '.');
            if ($domainForSupportEmail === '' && str_contains((string) $gym->email, '@')) {
                $domainForSupportEmail = substr(strrchr((string) $gym->email, '@'), 1) ?: '';
            }

            $supportEmail = $domainForSupportEmail !== ''
                ? 'support@'.mb_strtolower($domainForSupportEmail)
                : (string) $gym->email;
        }

        return [
            'csrf' => csrf_token(),
            'errors' => $errors,
            'routes' => [
                'index' => route('admin.gyms.index', absolute: false),
                'show' => route('admin.gyms.show', $gym, false),
                'update' => route('admin.gyms.update', $gym, false),
                'destroy' => route('admin.gyms.destroy', $gym, false),
                'createBiometricTunnel' => route('admin.gyms.biometric-tunnel.create', $gym, false),
                'deleteBiometricTunnel' => route('admin.gyms.biometric-tunnel.delete', $gym, false),
                'regenerateBiometricEngineKey' => route('admin.gyms.biometric-engine-key.regenerate', $gym, false),
                'provisionMailcowReply' => route('admin.gyms.mailcow.provision', $gym, false),
                'skipBilling' => route('admin.gyms.skip-billing.store', $gym, false),
                'stopSkipBilling' => route('admin.gyms.skip-billing.destroy', $gym, false),
                'package' => $reachPackage ? route('admin.packages.edit', $reachPackage, false) : null,
            ],
            'gym' => [
                'id' => $gym->id,
                'slug' => $gym->slug,
                'uuid' => $gym->uuid,
                'name' => (string) old('name', $gym->name),
                'initials' => $this->initialsFromName($gym->name),
                'email' => (string) old('email', $gym->email),
                'supportEmail' => $supportEmail,
                'phone' => (string) old('phone', $gym->phone),
                'website' => (string) old('website', $gym->website),
                'description' => (string) old('description', $gym->description),
                'addressLine1' => (string) old('address_line_1', $gym->address_line_1),
                'addressLine2' => (string) old('address_line_2', $gym->address_line_2),
                'city' => (string) old('city', $gym->city),
                'county' => (string) old('county', $gym->county),
                'postcode' => (string) old('postcode', $gym->postcode),
                'country' => (string) old('country', $gym->country ?: 'GB'),
                'countryLabel' => $this->formatAdminGymCountry((string) ($gym->country ?: 'GB')),
                'tenantDatabase' => (string) old('tenant_database', $gym->tenant_database),
                'isActive' => (bool) old('is_active', $gym->is_active),
                'created' => $gym->created_at?->format('M d, Y'),
            ],
            'domain' => [
                'mode' => trim($customDomain) !== '' ? 'custom_domain' : 'subdomain',
                'baseDomain' => $baseDomain,
                'subdomain' => $subdomain,
                'customDomain' => $customDomain,
                'platformHostname' => $platformHostname,
                'activeLoginUrl' => $activeLoginUrl,
                'hostnameConflict' => $sourceNodeHostnameConflict,
                'hostnameConflictMessage' => $sourceNodeHostnameConflict
                    ? "This gym public hostname ({$gymPublicHostname}) currently matches its hosting node URL host ({$sourceNodeUrlHost})."
                    : null,
                'hostingNode' => [
                    'label' => $hostingNodeLabel,
                    'url' => $hostingNodeUrl,
                ],
                'customDomainSetup' => $this->mapCustomDomainSetupForClient($customDomainSetup),
            ],
            'services' => [
                'cloudflareTunnelActive' => $biometricTunnelExists,
                'biometricEnabled' => $biometricTunnelExists,
                'biometricTunnel' => $biometricTunnel,
                'biometricEngineApiKey' => $this->biometricEngineApiKey($gym),
                'ipAllowlistEnabled' => (bool) $gym->getSetting('security.ip_allowlist_enabled', false),
                'ssoSamlEnabled' => (bool) $gym->getSetting('security.sso_saml_enabled', false),
            ],
            'linkedGyms' => collect($allGyms)
                ->map(fn (Gym $linkedGym): array => [
                    'id' => $linkedGym->id,
                    'name' => $linkedGym->name,
                    'subdomain' => $linkedGym->subdomain,
                    'tenantDatabase' => $linkedGym->tenant_database,
                    'checked' => in_array($linkedGym->id, $linkedGymIds, true),
                    'isCurrent' => $linkedGym->id === $gym->id,
                ])
                ->values()
                ->all(),
            'settings' => [
                'timezone' => (string) old('timezone', $gym->timezone ?: (string) \App\Models\Setting::get('localization.timezone.default_gym', 'Europe/London')),
                'currency' => (string) old('currency', $gym->currency ?: 'GBP'),
                'reachEnabled' => $gym->hasFeature('reach'),
                'memberImportEnabled' => (bool) old(
                    'member_import_enabled',
                    $gym->getSetting('features.member_import_enabled', false)
                ),
                // The "Member & Booking Rules" switches (new member sign-ups,
                // online payments, class and PT bookings, public directory,
                // staff 2FA, auto-approve) are gone. They were saved but nothing
                // obeyed them, so a gym switched off here kept taking payments
                // and sign-ups, and staff 2FA showed as on for every gym when
                // no gym enforced it. Classes follow the package and add-ons.
                'activationRule' => 'standard_email_verification',
                'package' => $reachPackage ? [
                    'id' => $reachPackage->id,
                    'name' => $reachPackage->name,
                    'code' => $reachPackage->code,
                ] : null,
            ],
            'billing' => [
                'gymPackageId' => (string) old('gym_package_id', $gym->gym_package_id),
                'networkPackageId' => (string) old('gym_network_package_id', $networkPackageId),
                'subscriptionStatus' => (string) old('subscription_status', $gym->subscription_status ?: 'active'),
                'trialEndsAt' => (string) $trialEndsAt,
                // A leftover skip on a gym Stripe bills is over (see
                // Gym::isBillingSkipped), so the page must not say it is charged nothing.
                'billingSkippedAt' => $gym->isBillingSkipped()
                    ? (string) data_get($gym->settings, 'billing.skipped.skipped_at', '')
                    : '',
                'shareDataset' => (bool) old('share_dataset', $gym->gymNetwork?->share_dataset),
            ],
            'options' => [
                'packages' => collect($packages)
                    ->map(fn (GymPackage $package): array => [
                        'id' => $package->id,
                        'name' => $package->name,
                        'code' => $package->code,
                        'billingPeriod' => $package->billing_period,
                    ])
                    ->values()
                    ->all(),
                'timezones' => [
                    ['value' => 'Europe/London', 'label' => '(GMT+01:00) Europe/London'],
                    ['value' => 'America/New_York', 'label' => 'America/New York'],
                    ['value' => 'America/Los_Angeles', 'label' => 'America/Los Angeles'],
                    ['value' => 'Europe/Paris', 'label' => 'Europe/Paris'],
                    ['value' => 'Europe/Berlin', 'label' => 'Europe/Berlin'],
                    ['value' => 'Asia/Tokyo', 'label' => 'Asia/Tokyo'],
                ],
                'currencies' => [
                    ['value' => 'GBP', 'label' => 'GBP (pounds)'],
                    ['value' => 'USD', 'label' => 'USD ($)'],
                    ['value' => 'EUR', 'label' => 'EUR (euros)'],
                ],
                'countries' => [
                    ['value' => 'GB', 'label' => 'United Kingdom'],
                    ['value' => 'US', 'label' => 'United States'],
                    ['value' => 'FR', 'label' => 'France'],
                    ['value' => 'DE', 'label' => 'Germany'],
                    ['value' => 'ES', 'label' => 'Spain'],
                ],
                'subscriptionStatuses' => collect($this->editableSubscriptionStatuses($gym))
                    ->map(fn (string $status): array => [
                        'value' => $status,
                        'label' => self::SUBSCRIPTION_STATUS_LABELS[$status] ?? ucwords(str_replace('_', ' ', $status)),
                    ])
                    ->values()
                    ->all(),
            ],
        ];
    }

    private function buildAdminGymViewPayload(
        Gym $gym,
        array $stats,
        mixed $serverNodes,
        ?array $remoteStats,
        mixed $migrations,
        ?array $ownerProfile,
        ?string $ownerSource,
        ?string $ownerFetchError,
        string $subdomainBaseDomain,
        array $customDomainSetup,
        ?array $goCardlessWhitelistReminder
    ): array {
        $baseDomain = trim(mb_strtolower($subdomainBaseDomain), '.');
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        $customDomain = trim(mb_strtolower((string) ($gym->custom_domain ?? '')), '.');
        $platformHostname = ($subdomain !== '' && $baseDomain !== '') ? $subdomain.'.'.$baseDomain : null;
        $primaryDomain = $customDomain !== '' ? $customDomain : $platformHostname;
        $tenantBaseUrl = $primaryDomain ? 'https://'.$primaryDomain : null;
        $serverNode = $gym->serverNode;
        $plan = $gym->effectiveGymPackage();
        $isActive = (bool) ($gym->is_active ?? true);
        $subscriptionStatus = (string) ($gym->subscription_status ?: 'active');
        $checkInsLast30 = (int) ($remoteStats['check_ins'] ?? $remoteStats['checkin_count'] ?? $gym->checkIns()->where('checked_in_at', '>=', now()->subDays(30))->count());
        $newSignupsLast30 = (int) $gym->users()->where('created_at', '>=', now()->subDays(30))->count();
        $revenueLast30 = (float) $gym->payments()
            ->where('status', 'succeeded')
            ->where('processed_at', '>=', now()->subDays(30))
            ->sum('amount');
        $created = $gym->created_at?->format('M d, Y') ?? 'Unknown';
        $nextBilling = $gym->trial_ends_at
            ? $gym->trial_ends_at->format('M d, Y')
            : ($gym->created_at?->copy()->addMonth()->format('M d, Y') ?? null);
        $setupTasks = [
            $platformHostname !== null,
            $primaryDomain !== null,
            $serverNode !== null || (bool) config('cluster.admin_hosts_tenants', true),
            $customDomain === '' || (bool) ($customDomainSetup['enabled'] ?? false),
            $customDomain === '' || in_array((string) ($customDomainSetup['hostname_status'] ?? ''), ['active', 'verified'], true),
            $customDomain === '' || in_array((string) ($customDomainSetup['ssl_status'] ?? ''), ['active', 'valid'], true),
        ];
        $completedSetupTasks = collect($setupTasks)->filter()->count();
        $totalSetupTasks = count($setupTasks);
        $setupCompletion = $totalSetupTasks > 0 ? (int) round(($completedSetupTasks / $totalSetupTasks) * 100) : 0;

        return [
            'csrf' => csrf_token(),
            'meta' => [
                'title' => $gym->name,
                'subtitle' => 'Gym Details',
                'breadcrumb' => ['All Gyms', $gym->name],
                'notice' => $isActive ? [
                    'title' => 'This is a production gym. Changes may affect live members and operations.',
                    'body' => 'Please review settings carefully. Use Magic Login to access the gym as an owner or staff.',
                ] : null,
            ],
            'routes' => [
                'index' => route('admin.gyms.index', absolute: false),
                'edit' => route('admin.gyms.edit', $gym, false),
                'update' => route('admin.gyms.update', $gym, false),
                'membersExport' => route('admin.gyms.members.export', $gym, false),
                'magicLogin' => $tenantBaseUrl
                    ? \Illuminate\Support\Facades\URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false)
                    : null,
                'assignServer' => route('admin.gyms.assign-server', $gym, false),
                'moveTenant' => route('admin.gyms.move-tenant', $gym, false),
                'migrationStatus' => route('admin.gyms.migrations.status', $gym, false),
                'ownerAction' => route('admin.gyms.owner.account-action', $gym, false),
                'ownerProfile' => isset($ownerProfile['id']) ? route('admin.users.show', $ownerProfile['id'], false) : null,
                'serverManagement' => $serverNode ? route('admin.servers.show', $serverNode, false) : route('admin.servers.index', absolute: false),
                'integrations' => route('admin.settings.integrations', absolute: false),
                'billing' => route('admin.billing.payments', absolute: false),
            ],
            'gym' => [
                'id' => $gym->id,
                'uuid' => $gym->uuid,
                'slug' => $gym->slug,
                'name' => $gym->name,
                'initials' => $this->initialsFromName($gym->name),
                'email' => $gym->email ?: 'No email address',
                'phone' => $gym->phone ?: 'Not set',
                'subdomain' => $gym->subdomain ?: 'Not set',
                'platformHostname' => $platformHostname,
                'customDomain' => $customDomain !== '' ? $customDomain : 'Not set',
                'primaryDomain' => $primaryDomain,
                'tenantBaseUrl' => $tenantBaseUrl,
                'address' => $this->formatAdminGymViewAddress($gym),
                'timezone' => $gym->timezone ?: (string) \App\Models\Setting::get('localization.timezone.default_gym', 'Europe/London'),
                'currency' => $this->formatAdminGymCurrency((string) ($gym->currency ?: 'GBP')),
                'language' => 'English',
                'created' => $created,
                'gymId' => $gym->uuid ?: 'gym_'.$gym->id,
                'location' => $this->formatAdminGymLocation($gym),
                'country' => $gym->country ?: 'GB',
            ],
            'domain' => [
                'customDomain' => $customDomain !== '' ? $customDomain : null,
                'customDomainStatus' => $customDomain !== '' ? 'Verified' : 'Not configured',
                'sslCertificate' => $customDomain !== '' ? "Let's Encrypt" : 'Platform managed',
                'sslStatus' => $customDomain !== '' ? 'Auto-renewal on' : 'Managed automatically',
                'dnsStatus' => $customDomain !== '' ? 'All Records Active' : 'Platform records active',
                'lastChecked' => null,
                'setupCompletion' => $setupCompletion,
                'completedTasks' => $completedSetupTasks,
                'totalTasks' => $totalSetupTasks,
                'primaryDomain' => $primaryDomain,
                'cdnProxy' => $customDomain !== '' ? 'Cloudflare' : 'Platform routing',
                'records' => $customDomainSetup['dns_records'] ?? [],
                'lookupError' => $customDomainSetup['lookup_error'] ?? null,
            ],
            'stats' => [
                'cards' => [
                    [
                        'label' => 'Active Members',
                        'value' => number_format((int) ($stats['total_members'] ?? 0)),
                        'trend' => null,
                        'direction' => 'flat',
                    ],
                    [
                        'label' => 'Check-ins',
                        'value' => number_format($checkInsLast30),
                        'trend' => null,
                        'direction' => 'flat',
                    ],
                    [
                        'label' => 'New Signups',
                        'value' => number_format($newSignupsLast30),
                        'trend' => null,
                        'direction' => 'flat',
                    ],
                    [
                        'label' => 'Revenue',
                        'value' => $revenueLast30 > 0 ? 'GBP '.number_format($revenueLast30, 2) : '-',
                        'trend' => null,
                        'direction' => 'flat',
                    ],
                ],
                'chartLabel' => 'Active Members',
                'series' => $this->buildAdminGymViewMemberSeries($gym),
            ],
            'timeline' => $this->buildAdminGymViewTimeline($gym),
            'network' => [
                'name' => $gym->gymNetwork?->name ?? ($gym->name.' Group'),
                'summary' => $gym->gymNetwork ? $gym->gymNetwork->gyms()->count().' gyms in network' : '1 gym in network',
                'related' => $gym->gymNetwork
                    ? $gym->gymNetwork->gyms()->orderBy('name')->limit(4)->get()->map(fn (Gym $relatedGym): array => [
                        'name' => $relatedGym->name,
                        'initials' => $this->initialsFromName($relatedGym->name),
                    ])->values()->all()
                    : [[
                        'name' => $gym->name,
                        'initials' => $this->initialsFromName($gym->name),
                    ]],
                'extraCount' => $gym->gymNetwork ? max(0, $gym->gymNetwork->gyms()->count() - 4) : 0,
                'ownerDomain' => $primaryDomain ?: 'Not configured',
            ],
            'status' => [
                'pill' => $isActive ? 'Active' : 'Inactive',
                'tone' => $isActive ? 'active' : 'inactive',
                'rows' => [
                    ['label' => 'Operational Status', 'value' => $isActive ? 'All Systems Operational' : 'Suspended', 'tone' => $isActive ? 'good' : 'danger'],
                    ['label' => 'Subscription Status', 'value' => ucfirst(str_replace('_', ' ', $subscriptionStatus)), 'tone' => in_array($subscriptionStatus, ['active', 'trial', 'active_trial'], true) ? 'good' : 'warning'],
                    ['label' => 'Onboarding Status', 'value' => $isActive ? 'Completed' : 'Pending', 'tone' => $isActive ? 'good' : 'warning'],
                    ['label' => 'Plan', 'value' => $plan?->name ?? $this->formatAdminGymPlan($gym)['label'].' Plan', 'tone' => 'neutral'],
                    ['label' => 'Next Billing', 'value' => $nextBilling ?? 'Not scheduled', 'tone' => 'neutral'],
                ],
            ],
            'hosting' => [
                'server' => $serverNode?->name ?? 'Admin (local)',
                'region' => $serverNode?->region ?: $this->formatAdminGymLocation($gym),
                'serverType' => $serverNode ? 'Premium Dedicated' : 'Admin Local',
                'uptime' => $serverNode?->last_heartbeat_at ? 'Healthy heartbeat' : 'No data available',
                'uptimeDots' => $serverNode?->last_heartbeat_at ? 1 : 0,
                'lastBackup' => 'No data available',
                'database' => 'No data available',
            ],
            'owner' => [
                'source' => $ownerSource,
                'fetchError' => $ownerFetchError,
                'initials' => $this->initialsFromName((string) ($ownerProfile['name'] ?? 'Owner')),
                'name' => (string) ($ownerProfile['name'] ?? 'No owner assigned'),
                'email' => (string) ($ownerProfile['email'] ?? 'Not assigned'),
                'role' => (string) ($ownerProfile['role_label'] ?? $ownerProfile['role'] ?? 'Owner'),
                'status' => ! empty($ownerProfile['approved_at']) || ! empty($ownerProfile['email_verified_at']) ? 'Verified' : 'Pending',
                'memberSince' => (string) ($ownerProfile['created_at'] ?? $created),
            ],
            'actions' => [
                [
                    'label' => 'Magic Login as Owner',
                    'description' => 'Access the gym as the owner',
                    'tone' => 'blue',
                    'href' => $tenantBaseUrl
                        ? \Illuminate\Support\Facades\URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false)
                        : null,
                    'method' => 'GET',
                ],
                [
                    'label' => 'Impersonate Staff',
                    'description' => 'Log in as staff or trainer',
                    'tone' => 'slate',
                    'href' => null,
                    'method' => 'GET',
                ],
                [
                    'label' => $isActive ? 'Deactivate Gym' : 'Activate Gym',
                    'description' => $isActive ? 'Temporarily suspend gym operation' : 'Restore gym operation',
                    'tone' => $isActive ? 'red' : 'green',
                    'href' => route('admin.gyms.set-active', $gym, false),
                    'method' => 'POST',
                    'payload' => [
                        'is_active' => $isActive ? '0' : '1',
                    ],
                ],
                [
                    'label' => 'Move Gym Cache',
                    'description' => 'Move this gym to another server',
                    'tone' => 'slate',
                    'href' => null,
                    'method' => 'POST',
                ],
                [
                    'label' => 'Reset Gym Cache',
                    'description' => 'Clear cache and temporary data',
                    'tone' => 'blue',
                    'href' => null,
                    'method' => 'POST',
                ],
            ],
            'integrations' => [
                // Read from the gym's real Stripe and GoCardless connections.
                // The old "online payments" switch this used to read was never
                // obeyed and is gone.
                $this->adminGymPaymentGatewayRow($gym),
                ['label' => 'Email Service', 'provider' => $gym->getSetting('mail.provider', 'Not configured'), 'status' => $gym->getSetting('mail.provider') ? 'Configured' : 'No data available', 'tone' => $gym->getSetting('mail.provider') ? 'good' : 'neutral'],
                ['label' => 'SMS Service', 'provider' => $gym->getSetting('sms.provider', 'Not configured'), 'status' => $gym->hasFeature('reach') ? 'Available' : 'No data available', 'tone' => $gym->hasFeature('reach') ? 'neutral' : 'neutral'],
            ],
            'migration' => [
                'label' => 'Migrate Tenant Data',
                'canMove' => config('cluster.node_role') === 'admin' && $serverNodes !== null && $serverNodes->count() > 0,
                'targetField' => self::MOVE_TENANT_TARGET_FIELD,
                'serverTargets' => collect($serverNodes ?? [])
                    ->map(fn (ServerNode $node): array => [
                        'value' => (string) $node->id,
                        'label' => $node->is_admin_node ? $node->name.' (admin node)' : $node->name,
                    ])
                    ->values()
                    ->all(),
                'history' => collect($migrations)
                    ->map(fn (TenantMigration $migration): array => [
                        'id' => $migration->id,
                        'status' => ucwords(str_replace('_', ' ', (string) $migration->status)),
                        'from' => $migration->fromNode?->name ?? 'Admin (local)',
                        'to' => $migration->toNode?->name ?? 'Admin (local)',
                        'created' => $migration->created_at?->format('M d, Y H:i') ?? '',
                        'canResume' => $migration->canResume(),
                        'resumeUrl' => $migration->canResume()
                            ? route('admin.gyms.migrations.resume', [$gym, $migration])
                            : null,
                    ])
                    ->values()
                    ->all(),
            ],
            'gocardlessReminder' => $goCardlessWhitelistReminder,
        ];
    }

    private function buildAdminGymRow(Gym $gym, array $remoteGymStats, string $subdomainBaseDomain): array
    {
        $baseDomain = trim(mb_strtolower($subdomainBaseDomain), '.');
        $customDomain = trim(mb_strtolower((string) ($gym->custom_domain ?? '')), '.');
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        $platformHostname = ($subdomain !== '' && $baseDomain !== '') ? ($subdomain.'.'.$baseDomain) : null;
        $hostnameLabel = $customDomain !== '' ? $customDomain : $platformHostname;
        $tenantBaseUrl = $hostnameLabel !== null ? 'https://'.$hostnameLabel : null;
        $serverLabel = $gym->serverNode?->name ?? 'Admin (local)';
        $remoteStats = $remoteGymStats[$gym->uuid] ?? null;
        $userCount = (int) ($remoteStats['user_count'] ?? $remoteStats['total_users'] ?? $remoteStats['member_count'] ?? $gym->users_count ?? 0);
        $membershipCount = (int) ($remoteStats['active_membership_count'] ?? $gym->memberships_count ?? 0);
        $trashed = $gym->trashed();

        return [
            'id' => $gym->id,
            'name' => $gym->name,
            'email' => $gym->email ?: 'No email address',
            'initials' => $this->initialsFromName($gym->name),
            'hostname' => $hostnameLabel,
            'hostnameUrl' => $tenantBaseUrl,
            'server' => $serverLabel,
            'serverTone' => $gym->serverNode?->is_admin_node ? 'local' : 'remote',
            'location' => $this->formatAdminGymLocation($gym),
            'country' => $gym->country,
            'users' => $userCount,
            'memberships' => $membershipCount,
            'plan' => $this->formatAdminGymPlan($gym),
            'status' => [
                'label' => $trashed ? 'Soft Deleted' : ((bool) ($gym->is_active ?? true) ? 'Active' : 'Inactive'),
                'tone' => $trashed ? 'muted' : ((bool) ($gym->is_active ?? true) ? 'active' : 'inactive'),
            ],
            'created' => $gym->created_at?->format('M d, Y') ?? '',
            'createdIso' => $gym->created_at?->toDateString(),
            'deleted' => $gym->deleted_at?->format('M d, Y'),
            'actions' => $trashed ? [] : [
                'view' => route('admin.gyms.show', $gym, false),
                'edit' => route('admin.gyms.edit', $gym, false),
                'ssoLogin' => $tenantBaseUrl
                    ? \Illuminate\Support\Facades\URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false)
                    : null,
            ],
        ];
    }

    private function buildAdminGymFilterOptions(): array
    {
        return [
            'regions' => Gym::withTrashed()
                ->whereNotNull('country')
                ->where('country', '!=', '')
                ->distinct()
                ->orderBy('country')
                ->pluck('country')
                ->map(fn (string $country): array => ['value' => $country, 'label' => $country])
                ->values()
                ->all(),
            'servers' => ServerNode::query()
                ->orderByDesc('is_admin_node')
                ->orderBy('name')
                ->get(['id', 'name', 'is_admin_node'])
                ->map(fn (ServerNode $node): array => [
                    'value' => (string) $node->id,
                    'label' => $node->name.($node->is_admin_node ? ' (admin)' : ''),
                ])
                ->prepend(['value' => 'local', 'label' => 'Admin (local)'])
                ->values()
                ->all(),
        ];
    }

    private function buildAdminGymInsights(mixed $liveGyms): array
    {
        $total = max(1, $liveGyms->count());
        $serverGroups = $liveGyms
            ->groupBy(fn (Gym $gym): string => $gym->serverNode?->name ?? 'Admin (local)')
            ->map(fn ($items, string $label): array => [
                'label' => $label,
                'value' => (int) $items->count(),
                'percent' => (int) round(($items->count() / $total) * 100),
            ])
            ->sortByDesc('value')
            ->take(3)
            ->values()
            ->all();
        $customDomainCount = $liveGyms
            ->filter(fn (Gym $gym): bool => trim((string) ($gym->custom_domain ?? '')) !== '')
            ->count();
        $byodCount = $liveGyms
            ->filter(fn (Gym $gym): bool => $gym->server_node_id !== null || trim((string) ($gym->custom_domain ?? '')) !== '')
            ->count();
        $last24h = $liveGyms
            ->filter(fn (Gym $gym): bool => $gym->created_at !== null && $gym->created_at->greaterThanOrEqualTo(now()->subDay()))
            ->count();
        $previous24h = Gym::query()
            ->whereBetween('created_at', [now()->subDays(2), now()->subDay()])
            ->count();
        $last24hTrend = $this->formatAdminTrend($last24h, $previous24h);

        return [
            'serverDistribution' => $serverGroups,
            'customDomain' => [
                'percent' => (int) round(($customDomainCount / $total) * 100),
                'label' => number_format($customDomainCount).' / '.number_format($liveGyms->count()).' gyms',
            ],
            'byod' => [
                'percent' => (int) round(($byodCount / $total) * 100),
                'label' => number_format($byodCount).' / '.number_format($liveGyms->count()).' gyms',
            ],
            'last24h' => [
                'value' => $last24h,
                'trend' => $last24hTrend['label'],
                'series' => $this->buildAdminSignupSparkline(),
            ],
        ];
    }

    private function buildAdminRecentSignupPanel(mixed $liveGyms): array
    {
        return $liveGyms
            ->sortByDesc(fn (Gym $gym): int => $gym->created_at?->timestamp ?? 0)
            ->take(5)
            ->map(fn (Gym $gym): array => [
                'name' => $gym->name,
                'location' => $this->formatAdminGymLocation($gym),
                'initials' => $this->initialsFromName($gym->name),
                'relative' => $gym->created_at?->diffForHumans(['short' => true]) ?? '',
            ])
            ->values()
            ->all();
    }

    private function buildAdminInfrastructurePanel(): array
    {
        $nodes = ServerNode::query()
            ->orderByDesc('is_admin_node')
            ->orderBy('name')
            ->get()
            ->map(fn (ServerNode $node): array => [
                'label' => $node->name,
                'status' => in_array((string) $node->health_status, ['healthy', 'degraded', ''], true) && (string) $node->status !== 'inactive'
                    ? 'Healthy'
                    : ucfirst((string) ($node->health_status ?: $node->status ?: 'Review')),
                'tone' => in_array((string) $node->health_status, ['healthy', 'degraded', ''], true) && (string) $node->status !== 'inactive'
                    ? 'healthy'
                    : 'warning',
            ])
            ->values();

        $nodes->push(['label' => 'Database', 'status' => 'Healthy', 'tone' => 'healthy']);

        return [
            'status' => $nodes->contains(fn (array $node): bool => $node['tone'] !== 'healthy')
                ? 'Review infrastructure'
                : 'All systems operational',
            'items' => $nodes->all(),
        ];
    }

    private function buildAdminGymGrowthSeries(): array
    {
        $start = now()->subDays(29)->startOfDay();

        return collect(range(0, 5))
            ->map(function (int $index) use ($start): array {
                $date = $start->copy()->addDays($index * 6);
                $count = Gym::query()->where('created_at', '<=', $date->copy()->endOfDay())->count();

                return [
                    'label' => $date->format('M j'),
                    'value' => $count,
                ];
            })
            ->values()
            ->all();
    }

    private function buildAdminSignupSparkline(): array
    {
        $start = now()->subDays(6)->startOfDay();

        return collect(range(0, 6))
            ->map(function (int $index) use ($start): int {
                $date = $start->copy()->addDays($index);

                return Gym::query()
                    ->whereBetween('created_at', [$date->copy()->startOfDay(), $date->copy()->endOfDay()])
                    ->count();
            })
            ->all();
    }

    private function formatAdminTrend(int $current, int $previous): array
    {
        if ($previous <= 0 && $current <= 0) {
            return ['label' => '0%', 'direction' => 'flat'];
        }

        if ($previous <= 0) {
            return ['label' => '100%', 'direction' => 'up'];
        }

        $change = (($current - $previous) / $previous) * 100;

        return [
            'label' => number_format(abs($change), 1).'%',
            'direction' => $change < 0 ? 'down' : ($change > 0 ? 'up' : 'flat'),
        ];
    }

    private function formatAdminGymEditDateTime(mixed $value): string
    {
        if ($value === null || $value === '') {
            return '';
        }

        try {
            return Carbon::parse($value)->format('Y-m-d\TH:i');
        } catch (\Throwable) {
            return '';
        }
    }

    private function formatAdminGymCountry(string $country): string
    {
        return match (mb_strtoupper(trim($country))) {
            'GB' => 'United Kingdom',
            'US' => 'United States',
            'FR' => 'France',
            'DE' => 'Germany',
            'ES' => 'Spain',
            default => $country !== '' ? $country : 'United Kingdom',
        };
    }

    private function formatAdminGymLocation(Gym $gym): string
    {
        $parts = array_values(array_filter([$gym->city, $gym->country]));

        return $parts === [] ? 'Global' : implode(', ', $parts);
    }

    private function formatAdminGymPlan(Gym $gym): array
    {
        return match ((string) $gym->subscription_status) {
            'active' => ['label' => 'Pro', 'tone' => 'pro'],
            'past_due', 'unpaid', 'incomplete' => ['label' => 'Starter', 'tone' => 'starter'],
            default => ['label' => 'Starter', 'tone' => 'starter'],
        };
    }

    private function formatAdminGymViewAddress(Gym $gym): string
    {
        $lines = array_values(array_filter([
            $gym->address_line_1,
            $gym->address_line_2,
            implode(' ', array_values(array_filter([$gym->city, $gym->postcode]))),
            $gym->country ?: 'GB',
        ]));

        return $lines === [] ? 'Not set' : implode(', ', $lines);
    }

    private function formatAdminGymCurrency(string $currency): string
    {
        $code = mb_strtoupper(trim($currency));

        return match ($code) {
            'GBP' => 'GBP (pounds)',
            'USD' => 'USD (dollars)',
            'EUR' => 'EUR (euros)',
            default => $code !== '' ? $code : 'GBP (pounds)',
        };
    }

    private function buildAdminGymViewMemberSeries(Gym $gym): array
    {
        $start = now()->subDays(29)->startOfDay();

        return collect(range(0, 5))
            ->map(function (int $index) use ($gym, $start): array {
                $date = $start->copy()->addDays($index * 6);

                return [
                    'label' => $date->format('M j'),
                    'value' => (int) $gym->users()->where('created_at', '<=', $date->copy()->endOfDay())->count(),
                ];
            })
            ->values()
            ->all();
    }

    private function buildAdminGymViewTimeline(Gym $gym): array
    {
        $events = collect();

        $gym->checkIns()
            ->with('user')
            ->latest('checked_in_at')
            ->limit(2)
            ->get()
            ->each(function ($checkIn) use ($events): void {
                $name = trim((string) ($checkIn->user?->name ?? $checkIn->guest_name ?? 'Member'));
                $time = $checkIn->checked_in_at ?? $checkIn->created_at;
                $events->push([
                    'timestamp' => $time?->timestamp ?? 0,
                    'time' => $time?->format('M d, H:i') ?? 'Recent',
                    'label' => $name.' checked in',
                    'tag' => 'Check-in',
                    'tone' => 'blue',
                ]);
            });

        $gym->payments()
            ->where('status', 'succeeded')
            ->latest('processed_at')
            ->limit(2)
            ->get()
            ->each(function ($payment) use ($events): void {
                $time = $payment->processed_at ?? $payment->created_at;
                $currency = mb_strtoupper((string) ($payment->currency ?: 'GBP'));
                $events->push([
                    'timestamp' => $time?->timestamp ?? 0,
                    'time' => $time?->format('M d, H:i') ?? 'Recent',
                    'label' => 'Payment received: '.$currency.' '.number_format((float) $payment->amount, 2),
                    'tag' => 'Payment',
                    'tone' => 'green',
                ]);
            });

        $gym->users()
            ->latest('created_at')
            ->limit(2)
            ->get()
            ->each(function (User $user) use ($events): void {
                $time = $user->created_at;
                $name = trim((string) ($user->name ?: $user->email ?: 'Member'));
                $events->push([
                    'timestamp' => $time?->timestamp ?? 0,
                    'time' => $time?->format('M d, H:i') ?? 'Recent',
                    'label' => $name.' joined',
                    'tag' => 'Signup',
                    'tone' => 'blue',
                ]);
            });

        if ($gym->created_at) {
            $events->push([
                'timestamp' => $gym->created_at->timestamp,
                'time' => $gym->created_at->format('M d, H:i'),
                'label' => 'Gym profile was created',
                'tag' => 'Setup',
                'tone' => 'purple',
            ]);
        }

        return $events
            ->sortByDesc('timestamp')
            ->take(6)
            ->map(fn (array $event): array => collect($event)->except('timestamp')->all())
            ->values()
            ->all();
    }

    private function initialsFromName(?string $name): string
    {
        $parts = preg_split('/\s+/', trim((string) $name)) ?: [];
        $first = isset($parts[0]) && $parts[0] !== '' ? mb_substr($parts[0], 0, 1) : 'G';
        $second = isset($parts[1]) && $parts[1] !== '' ? mb_substr($parts[1], 0, 1) : '';

        return mb_strtoupper($first.$second);
    }

    /**
     * Purge soft-deleted rows with explicit hard-delete of soft-deleted gyms first.
     */
    public function purgeSoftDeleted(Request $request, SoftDeletePurgeService $purgeService): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $connectionCandidates = array_values(array_unique(array_filter([
            DB::getDefaultConnection(),
            (string) config('tenancy.tenant_connection', 'tenant'),
        ])));

        $processedDatabases = [];
        $results = [];
        $errors = [];

        foreach ($connectionCandidates as $connectionName) {
            try {
                $connection = DB::connection($connectionName);
                $databaseName = (string) ($connection->getDatabaseName() ?? '');

                if ($databaseName !== '' && in_array($databaseName, $processedDatabases, true)) {
                    continue;
                }

                if ($databaseName !== '') {
                    $processedDatabases[] = $databaseName;
                }

                $schema = Schema::connection($connectionName);
                if ($schema->hasTable('gyms') && $schema->hasColumn('gyms', 'deleted_at')) {
                    $deletedGymRows = (int) Gym::on($connectionName)->onlyTrashed()->forceDelete();
                    if ($deletedGymRows > 0) {
                        $key = $connectionName.'.gyms';
                        $results[$key] = ($results[$key] ?? 0) + $deletedGymRows;
                    }
                }

                foreach ($purgeService->purgeAllSoftDeletedRows($connectionName) as $table => $count) {
                    $key = $connectionName.'.'.$table;
                    $results[$key] = ($results[$key] ?? 0) + (int) $count;
                }
            } catch (\Throwable $e) {
                $errors[] = $connectionName.': '.$e->getMessage();
            }
        }

        if (! $results && ! $errors) {
            return redirect()->route('admin.gyms.index')
                ->with('success', 'Soft-delete purge complete; nothing to remove.');
        }

        $redirect = redirect()->route('admin.gyms.index');

        if ($results) {
            $total = array_sum($results);
            $tableCount = count($results);
            $redirect = $redirect
                ->with('success', "Soft-delete purge complete; removed {$total} row(s) across {$tableCount} table(s).")
                ->with('purge_soft_deletes_results', $results);
        }

        if ($errors) {
            $redirect = $redirect->with('error', 'Soft-delete purge connection errors: '.implode(' | ', $errors));
        }

        return $redirect;
    }

    /**
     * Display a listing of new gyms (created in the last 30 days).
     */
    public function newGyms(Request $request): View
    {
        $this->authorizeAdmin($request);

        $perPage = (int) $request->input('per_page', 10);
        if (! in_array($perPage, [10, 15, 25, 50], true)) {
            $perPage = 10;
        }

        $recentWindowStart = now()->subDays(30);
        $query = Gym::query()
            ->where('created_at', '>=', $recentWindowStart)
            ->with([
                'serverNode',
                'users' => fn ($q) => $q
                    ->whereIn('role', ['gym_owner', 'gym_admin'])
                    ->orderByRaw("CASE WHEN role = 'gym_owner' THEN 0 ELSE 1 END")
                    ->select([
                        'id',
                        'gym_id',
                        'name',
                        'first_name',
                        'last_name',
                        'email',
                        'role',
                        'is_active',
                        'approved_at',
                        'email_verified_at',
                        'account_status',
                        'onboarding_checkout_completed_at',
                        'onboarding_completed_at',
                    ]),
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')]);

        if ($search = $this->scalarInput($request, 'search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%");
            });
        }

        $plan = $this->scalarInput($request, 'plan', '');
        if ($plan === 'pro' || $plan === 'enterprise') {
            $query->where('subscription_status', 'active');
        } elseif ($plan === 'starter') {
            $query->whereIn('subscription_status', ['trial', 'active_trial', 'none', '']);
        }

        $region = trim($this->scalarInput($request, 'region', ''));
        if ($region !== '') {
            $query->where('country', $region);
        }

        $status = $this->scalarInput($request, 'status', '');
        if ($status === 'activated') {
            $query->where('is_active', true);
        } elseif ($status === 'setup') {
            $query->where('is_active', false)
                ->whereHas('users', fn ($q) => $q
                    ->where('role', 'gym_owner')
                    ->whereNotNull('approved_at'));
        } elseif ($status === 'awaiting_approval') {
            $query->whereHas('users', fn ($q) => $q
                ->where('role', 'gym_owner')
                ->where(function ($ownerQuery): void {
                    $ownerQuery->whereNull('approved_at')
                        ->orWhere('is_active', false);
                }));
        } elseif ($status === 'payment_due') {
            $query->whereIn('subscription_status', ['past_due', 'unpaid', 'incomplete']);
        }

        match ($this->scalarInput($request, 'sort', 'newest')) {
            'oldest' => $query->orderBy('created_at'),
            'name' => $query->orderBy('name'),
            'users' => $query->orderByDesc('users_count')->orderByDesc('created_at'),
            default => $query->orderByDesc('created_at'),
        };

        $gyms = $query->paginate($perPage)->withQueryString();

        $allNewGyms = Gym::query()
            ->where('created_at', '>=', $recentWindowStart)
            ->with([
                'serverNode',
                'gymPackage',
                'users' => fn ($q) => $q
                    ->whereIn('role', ['gym_owner', 'gym_admin'])
                    ->orderByRaw("CASE WHEN role = 'gym_owner' THEN 0 ELSE 1 END")
                    ->select([
                        'id',
                        'gym_id',
                        'name',
                        'first_name',
                        'last_name',
                        'email',
                        'role',
                        'is_active',
                        'approved_at',
                        'email_verified_at',
                        'account_status',
                        'onboarding_checkout_completed_at',
                        'onboarding_completed_at',
                    ]),
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('created_at')
            ->get();

        $adminNewGymsPayload = $this->buildAdminNewGymsPayload(
            $request,
            $gyms,
            $allNewGyms,
            app(CloudflareSaasService::class)->baseDomain()
        );

        return view('admin.gyms.new', compact('adminNewGymsPayload'));
    }

    private function buildAdminNewGymsPayload(Request $request, mixed $gyms, mixed $allNewGyms, string $subdomainBaseDomain): array
    {
        $previousWindowStart = now()->subDays(60);
        $recentWindowStart = now()->subDays(30);
        $previousGyms = Gym::query()
            ->whereBetween('created_at', [$previousWindowStart, $recentWindowStart])
            ->with([
                'gymPackage',
                'users' => fn ($q) => $q
                    ->whereIn('role', ['gym_owner', 'gym_admin'])
                    ->select([
                        'id',
                        'gym_id',
                        'name',
                        'first_name',
                        'last_name',
                        'email',
                        'role',
                        'is_active',
                        'approved_at',
                        'email_verified_at',
                        'account_status',
                        'onboarding_checkout_completed_at',
                        'onboarding_completed_at',
                    ]),
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')])
            ->get();

        $rows = $gyms->getCollection()
            ->map(fn (Gym $gym): array => $this->buildAdminNewGymRow($gym, $subdomainBaseDomain))
            ->values()
            ->all();

        return [
            'meta' => [
                'title' => 'New Gyms',
                'subtitle' => 'Monitor and manage newly registered gyms and their onboarding progress.',
                'badge' => 'Last 30 days',
                'generatedAt' => now()->toIso8601String(),
            ],
            'routes' => [
                'new' => route('admin.gyms.new', absolute: false),
                'index' => route('admin.gyms.index', absolute: false),
                'create' => route('admin.gyms.create', absolute: false),
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'plan' => $this->scalarInput($request, 'plan', ''),
                'region' => $this->scalarInput($request, 'region', ''),
                'status' => $this->scalarInput($request, 'status', ''),
                'sort' => $this->scalarInput($request, 'sort', 'newest'),
                'per_page' => (int) $gyms->perPage(),
            ],
            'filterOptions' => $this->buildAdminNewGymFilterOptions($allNewGyms),
            'metrics' => $this->buildAdminNewGymMetrics($allNewGyms, $previousGyms),
            'signupChart' => [
                'rangeLabel' => 'Last 30 days',
                'series' => $this->buildAdminNewGymSignupSeries($allNewGyms),
            ],
            'onboardingFunnel' => $this->buildAdminNewGymFunnel($allNewGyms),
            'table' => [
                'rows' => $rows,
                'total' => (int) $gyms->total(),
                'from' => (int) ($gyms->firstItem() ?? 0),
                'to' => (int) ($gyms->lastItem() ?? 0),
            ],
            'pagination' => [
                'currentPage' => (int) $gyms->currentPage(),
                'lastPage' => (int) $gyms->lastPage(),
                'perPage' => (int) $gyms->perPage(),
                'total' => (int) $gyms->total(),
                'prevUrl' => $gyms->previousPageUrl(),
                'nextUrl' => $gyms->nextPageUrl(),
                'pages' => $this->paginationWindow($gyms),
            ],
            'recentActivity' => $this->buildAdminNewGymRecentActivity($allNewGyms),
        ];
    }

    private function buildAdminNewGymMetrics(mixed $currentGyms, mixed $previousGyms): array
    {
        $currentActivated = $currentGyms->filter(fn (Gym $gym): bool => (bool) ($gym->is_active ?? false))->count();
        $previousActivated = $previousGyms->filter(fn (Gym $gym): bool => (bool) ($gym->is_active ?? false))->count();
        $currentAwaitingApproval = $currentGyms->filter(fn (Gym $gym): bool => $this->adminNewGymNeedsApproval($gym))->count();
        $previousAwaitingApproval = $previousGyms->filter(fn (Gym $gym): bool => $this->adminNewGymNeedsApproval($gym))->count();
        // Real package prices in each gym's billing currency. Buckets stay per
        // currency; the headline covers the largest one and the trend compares
        // that same currency across periods.
        $mrrService = app(PlatformMrrService::class);
        $currentBuckets = $mrrService->byCurrency($currentGyms);
        $previousBuckets = $mrrService->byCurrency($previousGyms);
        $mrrCurrency = $currentBuckets[0]['currency'] ?? ($previousBuckets[0]['currency'] ?? 'GBP');
        $bucketAmount = static function (array $buckets, string $currency): int {
            foreach ($buckets as $bucket) {
                if ($bucket['currency'] === $currency) {
                    return (int) round($bucket['amountMinor'] / 100);
                }
            }

            return 0;
        };
        $currentMrr = $bucketAmount($currentBuckets, $mrrCurrency);
        $previousMrr = $bucketAmount($previousBuckets, $mrrCurrency);
        $mrrSparklineSeries = $this->buildAdminNewGymMrrSparklineSeries($currentGyms, $mrrService, $currentBuckets);

        return [
            [
                'id' => 'new',
                'label' => 'New Gyms This Month',
                'value' => number_format($currentGyms->count()),
                'trend' => $this->formatAdminTrend($currentGyms->count(), $previousGyms->count()),
                'tone' => 'blue',
                'icon' => 'building',
                'sparkline' => $this->buildAdminNewGymMetricSparkline($currentGyms),
            ],
            [
                'id' => 'activated',
                'label' => 'Activated Gyms',
                'value' => number_format($currentActivated),
                'trend' => $this->formatAdminTrend($currentActivated, $previousActivated),
                'tone' => 'green',
                'icon' => 'check',
                'sparkline' => $this->buildAdminNewGymMetricSparkline($currentGyms, fn (Gym $gym): bool => (bool) ($gym->is_active ?? false)),
            ],
            [
                'id' => 'awaiting',
                'label' => 'Awaiting Approval',
                'value' => number_format($currentAwaitingApproval),
                'trend' => $this->formatAdminTrend($currentAwaitingApproval, $previousAwaitingApproval),
                'tone' => 'orange',
                'icon' => 'clock',
                'sparkline' => $this->buildAdminNewGymMetricSparkline($currentGyms, fn (Gym $gym): bool => $this->adminNewGymNeedsApproval($gym)),
            ],
            [
                'id' => 'mrr',
                'label' => 'MRR from New Gyms',
                'value' => $this->formatAdminMoney($mrrCurrency, $currentMrr),
                'trend' => $this->formatAdminTrend($currentMrr, $previousMrr),
                'tone' => 'purple',
                'icon' => 'pound',
                'sparkline' => $mrrSparklineSeries[0]['values'] ?? array_fill(0, 14, 0),
                'sparklineSeries' => $mrrSparklineSeries,
            ],
        ];
    }

    private function formatAdminMoney(string $currency, int $amount): string
    {
        $symbols = ['GBP' => "\u{00A3}", 'USD' => '$', 'EUR' => "\u{20AC}"];
        $symbol = $symbols[$currency] ?? ($currency.' ');

        return $symbol.number_format($amount);
    }

    /**
     * One 14-day sparkline series per billing currency, largest total first,
     * each entry labelled with its formatted total for the card legend.
     *
     * @param  array<int, array{currency: string, amountMinor: int, gyms: int}>  $buckets
     * @return array<int, array{currency: string, totalLabel: string, values: array<int, int>}>
     */
    private function buildAdminNewGymMrrSparklineSeries(mixed $gyms, PlatformMrrService $mrrService, array $buckets): array
    {
        $start = now()->subDays(13)->startOfDay();

        $perGym = $gyms
            ->map(function (Gym $gym) use ($mrrService): ?array {
                $monthly = $mrrService->gymMonthlyMinor($gym);
                if ($monthly === null || $gym->created_at === null) {
                    return null;
                }

                return [
                    'currency' => $monthly['currency'],
                    'amount' => (int) round($monthly['minor'] / 100),
                    'createdAt' => $gym->created_at,
                ];
            })
            ->filter();

        return collect($buckets)
            ->map(function (array $bucket) use ($perGym, $start): array {
                $values = collect(range(0, 13))
                    ->map(function (int $index) use ($perGym, $start, $bucket): int {
                        $date = $start->copy()->addDays($index);

                        return (int) $perGym
                            ->filter(fn (array $row): bool => $row['currency'] === $bucket['currency']
                                && $row['createdAt']->isSameDay($date))
                            ->sum('amount');
                    })
                    ->all();

                return [
                    'currency' => $bucket['currency'],
                    'totalLabel' => $this->formatAdminMoney($bucket['currency'], (int) round($bucket['amountMinor'] / 100)),
                    'values' => $values,
                ];
            })
            ->values()
            ->all();
    }

    private function buildAdminNewGymMetricSparkline(mixed $gyms, ?callable $filter = null): array
    {
        $start = now()->subDays(13)->startOfDay();

        return collect(range(0, 13))
            ->map(function (int $index) use ($gyms, $start, $filter): int {
                $date = $start->copy()->addDays($index);
                $dailyGyms = $gyms->filter(fn (Gym $gym): bool => $gym->created_at !== null && $gym->created_at->isSameDay($date));

                if ($filter !== null) {
                    $dailyGyms = $dailyGyms->filter($filter);
                }

                return (int) $dailyGyms->count();
            })
            ->all();
    }

    private function buildAdminNewGymSignupSeries(mixed $gyms): array
    {
        $start = now()->subDays(30)->startOfDay();

        return collect(range(0, 30))
            ->map(function (int $index) use ($gyms, $start): array {
                $date = $start->copy()->addDays($index);

                return [
                    'label' => $date->format('M j'),
                    'value' => (int) $gyms->filter(fn (Gym $gym): bool => $gym->created_at !== null && $gym->created_at->isSameDay($date))->count(),
                ];
            })
            ->values()
            ->all();
    }

    private function buildAdminNewGymFunnel(mixed $gyms): array
    {
        $total = max(1, $gyms->count());
        $emailVerified = $gyms->filter(function (Gym $gym): bool {
            $owner = $this->adminNewGymOwner($gym);

            return $owner !== null && $owner->email_verified_at !== null;
        })->count();
        $setupStarted = $gyms->filter(function (Gym $gym): bool {
            $owner = $this->adminNewGymOwner($gym);

            return (bool) ($gym->is_active ?? false)
                || $owner?->onboarding_checkout_completed_at !== null
                || in_array((string) ($owner?->account_status ?? ''), [
                    User::ACCOUNT_STATUS_ONBOARDING,
                    User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                    User::ACCOUNT_STATUS_ACTIVE,
                ], true);
        })->count();
        $awaitingApproval = $gyms->filter(fn (Gym $gym): bool => $this->adminNewGymNeedsApproval($gym))->count();
        $activated = $gyms->filter(fn (Gym $gym): bool => (bool) ($gym->is_active ?? false))->count();

        return [
            $this->formatAdminNewGymFunnelStep('Signed Up', $gyms->count(), $total, 'user'),
            $this->formatAdminNewGymFunnelStep('Email Verified', $emailVerified, $total, 'mail'),
            $this->formatAdminNewGymFunnelStep('Setup Started', $setupStarted, $total, 'document'),
            $this->formatAdminNewGymFunnelStep('Awaiting Approval', $awaitingApproval, $total, 'clock'),
            $this->formatAdminNewGymFunnelStep('Activated', $activated, $total, 'check'),
        ];
    }

    private function formatAdminNewGymFunnelStep(string $label, int $value, int $total, string $icon): array
    {
        return [
            'label' => $label,
            'value' => number_format($value),
            'percent' => (int) round(($value / max(1, $total)) * 100),
            'icon' => $icon,
        ];
    }

    private function buildAdminNewGymFilterOptions(mixed $gyms): array
    {
        return [
            'plans' => [
                ['value' => '', 'label' => 'All Plans'],
                ['value' => 'enterprise', 'label' => 'Enterprise'],
                ['value' => 'pro', 'label' => 'Pro'],
                ['value' => 'starter', 'label' => 'Starter'],
            ],
            'regions' => $gyms
                ->pluck('country')
                ->filter()
                ->unique()
                ->sort()
                ->map(fn (string $country): array => ['value' => $country, 'label' => $country])
                ->prepend(['value' => '', 'label' => 'All Regions'])
                ->values()
                ->all(),
            'statuses' => [
                ['value' => '', 'label' => 'All Statuses'],
                ['value' => 'setup', 'label' => 'Setup in Progress'],
                ['value' => 'awaiting_approval', 'label' => 'Awaiting Approval'],
                ['value' => 'activated', 'label' => 'Activated'],
                ['value' => 'payment_due', 'label' => 'Payment Due'],
            ],
            'sorts' => [
                ['value' => 'newest', 'label' => 'Sort: Newest'],
                ['value' => 'oldest', 'label' => 'Sort: Oldest'],
                ['value' => 'name', 'label' => 'Sort: Name'],
                ['value' => 'users', 'label' => 'Sort: Users'],
            ],
        ];
    }

    private function buildAdminNewGymRow(Gym $gym, string $subdomainBaseDomain): array
    {
        $owner = $this->adminNewGymOwner($gym);
        $baseDomain = trim(mb_strtolower($subdomainBaseDomain), '.');
        $customDomain = trim(mb_strtolower((string) ($gym->custom_domain ?? '')), '.');
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        $platformHostname = ($subdomain !== '' && $baseDomain !== '') ? ($subdomain.'.'.$baseDomain) : null;
        $hostnameLabel = $customDomain !== '' ? $customDomain : $platformHostname;
        $tenantBaseUrl = $hostnameLabel !== null ? 'https://'.$hostnameLabel : null;
        $created = $gym->created_at;
        $onboardingStatus = $this->formatAdminNewGymOnboardingStatus($gym);
        $billingStatus = $this->formatAdminNewGymBillingStatus($gym);

        return [
            'id' => $gym->id,
            'name' => $gym->name,
            'email' => $gym->email ?: 'No email address',
            'initials' => $this->initialsFromName($gym->name),
            'hostnameUrl' => $tenantBaseUrl,
            'server' => $gym->serverNode?->name ?? 'Admin (local)',
            'owner' => [
                'name' => $this->formatAdminNewGymOwnerName($owner),
                'email' => $owner?->email ?: ($gym->email ?: 'No owner email'),
                'initials' => $this->initialsFromName($this->formatAdminNewGymOwnerName($owner)),
            ],
            'location' => $this->formatAdminNewGymLocation($gym),
            'package' => $this->formatAdminNewGymPackage($gym),
            'users' => (int) ($gym->users_count ?? 0),
            'onboardingStatus' => $onboardingStatus,
            'billingStatus' => $billingStatus,
            'created' => [
                'date' => $created?->format('M d, Y') ?? '',
                'relative' => $created?->diffForHumans() ?? '',
                'iso' => $created?->toDateString() ?? '',
            ],
            'actions' => [
                'view' => route('admin.gyms.show', $gym, false),
                'edit' => route('admin.gyms.edit', $gym, false),
                'ssoLogin' => $tenantBaseUrl
                    ? \Illuminate\Support\Facades\URL::temporarySignedRoute('admin.gyms.magic-login', now()->addMinutes(10), ['gym' => $gym], false)
                    : null,
            ],
            'activity' => [
                'label' => $gym->name,
                'description' => $onboardingStatus['activity'],
                'time' => $created?->diffForHumans(['short' => true]) ?? '',
                'tone' => $onboardingStatus['tone'],
                'icon' => $onboardingStatus['icon'],
            ],
        ];
    }

    private function buildAdminNewGymRecentActivity(mixed $gyms): array
    {
        return $gyms
            ->sortByDesc(fn (Gym $gym): int => $gym->created_at?->timestamp ?? 0)
            ->take(5)
            ->map(function (Gym $gym): array {
                $row = $this->buildAdminNewGymRow($gym, app(CloudflareSaasService::class)->baseDomain());

                return $row['activity'];
            })
            ->values()
            ->all();
    }

    private function adminNewGymOwner(Gym $gym): ?User
    {
        $users = $gym->relationLoaded('users') ? $gym->users : collect();

        return $users->firstWhere('role', 'gym_owner') ?? $users->first();
    }

    private function adminNewGymNeedsApproval(Gym $gym): bool
    {
        $owner = $this->adminNewGymOwner($gym);

        return $owner !== null && ($owner->approved_at === null || ! (bool) $owner->is_active);
    }

    private function formatAdminNewGymOwnerName(?User $owner): string
    {
        if (! $owner) {
            return 'Unassigned Owner';
        }

        $name = trim((string) ($owner->full_name ?? ''));

        return $name !== '' ? $name : (trim((string) $owner->email) ?: 'Unassigned Owner');
    }

    private function formatAdminNewGymLocation(Gym $gym): string
    {
        $city = trim((string) $gym->city);
        $postcode = trim((string) $gym->postcode);
        $country = trim((string) $gym->country);

        if ($city !== '' && $postcode !== '') {
            return "{$city}, {$postcode}";
        }

        if ($city !== '') {
            return $country !== '' ? "{$city}, {$country}" : $city;
        }

        return $country !== '' ? $country : 'Global';
    }

    private function formatAdminNewGymPackage(Gym $gym): array
    {
        $memberships = (int) ($gym->memberships_count ?? 0);

        if ((string) $gym->subscription_status === 'active' && $memberships >= 80) {
            return ['label' => 'Enterprise', 'tone' => 'enterprise', 'icon' => 'crown'];
        }

        if ((string) $gym->subscription_status === 'active') {
            return ['label' => 'Pro', 'tone' => 'pro', 'icon' => 'diamond'];
        }

        return ['label' => 'Starter', 'tone' => 'starter', 'icon' => 'leaf'];
    }

    private function formatAdminNewGymOnboardingStatus(Gym $gym): array
    {
        if ((bool) ($gym->is_active ?? false)) {
            return [
                'label' => 'Activated',
                'tone' => 'green',
                'icon' => 'check',
                'activity' => 'Gym activated',
            ];
        }

        if ($this->adminNewGymNeedsApproval($gym)) {
            return [
                'label' => 'Awaiting Approval',
                'tone' => 'orange',
                'icon' => 'clock',
                'activity' => 'Awaiting admin approval',
            ];
        }

        return [
            'label' => 'Setup in Progress',
            'tone' => 'green',
            'icon' => 'document',
            'activity' => 'Started onboarding',
        ];
    }

    private function formatAdminNewGymBillingStatus(Gym $gym): array
    {
        $status = (string) $gym->subscription_status;

        if (in_array($status, ['past_due', 'unpaid', 'incomplete'], true)) {
            return ['label' => 'Payment Due', 'tone' => 'red'];
        }

        if ($status === 'active') {
            return ['label' => 'Active', 'tone' => 'green'];
        }

        $days = $gym->trial_ends_at ? max(0, (int) now()->diffInDays($gym->trial_ends_at, false)) : 14;

        return ['label' => "Trial ({$days} days)", 'tone' => 'blue'];
    }

    /**
     * Display a listing of gyms awaiting onboarding (post-approval, pre-activation).
     */
    public function awaitingOnboarding(Request $request): View
    {
        $this->authorizeAdmin($request);

        $perPage = (int) $request->input('per_page', 8);
        if (! in_array($perPage, [8, 10, 15, 20, 25, 50], true)) {
            $perPage = 8;
        }

        $ownerRelation = fn ($q) => $q
            ->where('role', 'gym_owner')
            ->orderByDesc('approved_at')
            ->select([
                'id',
                'uuid',
                'gym_id',
                'name',
                'first_name',
                'last_name',
                'email',
                'role',
                'is_active',
                'approved_at',
                'approved_by',
                'email_verified_at',
                'account_status',
                'onboarding_checkout_completed_at',
                'onboarding_completed_at',
                'last_login_at',
                'created_at',
                'updated_at',
            ]);

        // Awaiting-onboarding queue:
        // 1) Owner is approved.
        // 2) Owner still needs onboarding activation (any status that is not onboarding/active_trial).
        // 3) Owner has not completed onboarding yet.
        // Checkout/card setup may be incomplete for manually approved owners.
        $baseQuery = Gym::query()
            ->whereHas('users', function ($q) {
                $q->where('role', 'gym_owner')
                    ->whereNotNull('approved_at')
                    ->whereNull('onboarding_completed_at')
                    ->where(function ($statusQuery) {
                        $statusQuery->whereNotIn('account_status', [
                            User::ACCOUNT_STATUS_ONBOARDING,
                            User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                        ])
                            ->orWhereNull('account_status')
                            ->orWhere('account_status', '');
                    });
            })
            ->whereDoesntHave('users', function ($q) {
                $q->where('role', 'gym_owner')
                    ->whereNull('approved_at');
            });

        $allAwaitingGyms = (clone $baseQuery)
            ->with([
                'gymPackage',
                'users' => $ownerRelation,
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('created_at')
            ->get();

        $query = (clone $baseQuery)
            ->with([
                'gymPackage',
                'users' => $ownerRelation,
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')]);

        // Search
        if ($search = $this->scalarInput($request, 'search')) {
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")
                    ->orWhere('email', 'like', "%{$search}%")
                    ->orWhere('city', 'like', "%{$search}%")
                    ->orWhere('subdomain', 'like', "%{$search}%")
                    ->orWhere('custom_domain', 'like', "%{$search}%")
                    ->orWhereHas('users', fn ($ownerQuery) => $ownerQuery
                        ->where('role', 'gym_owner')
                        ->where(function ($ownerSearch) use ($search): void {
                            $ownerSearch->where('name', 'like', "%{$search}%")
                                ->orWhere('email', 'like', "%{$search}%");
                        }));
            });
        }

        $status = $this->scalarInput($request, 'status', 'all');
        if ($status === 'billing_missing') {
            $query->whereHas('users', fn ($q) => $q
                ->where('role', 'gym_owner')
                ->whereNull('onboarding_checkout_completed_at'));
        } elseif ($status === 'ready_to_finish') {
            $query->whereHas('users', fn ($q) => $q
                ->where('role', 'gym_owner')
                ->whereNotNull('onboarding_checkout_completed_at'))
                ->where(function ($domainQuery): void {
                    $domainQuery->whereNotNull('custom_domain')
                        ->where('custom_domain', '<>', '')
                        ->orWhere(function ($subdomainQuery): void {
                            $subdomainQuery->whereNotNull('subdomain')
                                ->where('subdomain', '<>', '');
                        });
                })
                ->has('users', '>=', 2);
        } elseif ($status === 'not_started') {
            $query->whereHas('users', fn ($q) => $q
                ->where('role', 'gym_owner')
                ->whereNull('onboarding_checkout_completed_at'))
                ->where(function ($domainQuery): void {
                    $domainQuery->whereNull('subdomain')
                        ->orWhere('subdomain', '');
                });
        } elseif ($status === 'in_progress') {
            $query->where(function ($progressQuery): void {
                $progressQuery->whereHas('users', fn ($q) => $q
                    ->where('role', 'gym_owner')
                    ->whereNotNull('onboarding_checkout_completed_at'))
                    ->orWhereNotNull('subdomain')
                    ->orWhereNotNull('custom_domain');
            });
        }

        match ($this->scalarInput($request, 'sort', 'newest')) {
            'oldest' => $query->orderBy('created_at')->orderBy('name'),
            'name' => $query->orderBy('name')->orderByDesc('created_at'),
            'users' => $query->orderByDesc('users_count')->orderByDesc('created_at'),
            default => $query->orderByDesc('created_at')->orderBy('name'),
        };

        $gyms = $query->paginate($perPage)->withQueryString();

        $adminAwaitingOnboardingPayload = $this->buildAdminAwaitingOnboardingPayload(
            $request,
            $gyms,
            $allAwaitingGyms
        );

        return view('admin.gyms.awaiting-onboarding', compact('adminAwaitingOnboardingPayload'));
    }

    public function apiAwaitingOnboarding(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->buildAdminAwaitingOnboardingApiPayload($request));
    }

    public function apiExportAwaitingOnboarding(Request $request): StreamedResponse
    {
        $this->authorizeAdmin($request);

        $rows = $this->sortAdminAwaitingOnboardingRows(
            $this->filterAdminAwaitingOnboardingRows($this->buildAdminAwaitingOnboardingApiRows(), $request),
            $this->scalarInput($request, 'sort', 'newest')
        );

        return new StreamedResponse(function () use ($rows): void {
            $handle = fopen('php://output', 'w');
            fputcsv($handle, [
                'Gym',
                'Gym Email',
                'Owner',
                'Owner Email',
                'Location',
                'Plan',
                'Onboarding Status',
                'Completed Steps',
                'Total Steps',
                'Completion %',
                'Billing Status',
                'Domain',
                'Domain Status',
                'Users',
                'Created',
                'Last Activity',
            ]);

            $rows->each(function (array $row) use ($handle): void {
                // Gym and owner details are typed in at signup.
                fputcsv($handle, CsvCell::row([
                    $row['name'],
                    $row['email'],
                    data_get($row, 'owner.name'),
                    data_get($row, 'owner.email'),
                    trim(implode(', ', array_filter([
                        data_get($row, 'location.city'),
                        data_get($row, 'location.country'),
                        data_get($row, 'location.postcode'),
                    ]))),
                    data_get($row, 'plan.name'),
                    data_get($row, 'onboarding.status'),
                    data_get($row, 'onboarding.completed_steps'),
                    data_get($row, 'onboarding.total_steps'),
                    data_get($row, 'onboarding.completion_percentage'),
                    data_get($row, 'billing_setup.label'),
                    data_get($row, 'domain.domain') ?: 'Not added',
                    data_get($row, 'domain.label'),
                    data_get($row, 'users_count'),
                    data_get($row, 'created_at'),
                    data_get($row, 'last_activity_at'),
                ]));
            });

            fclose($handle);
        }, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="awaiting-onboarding-gyms-' . now()->toDateString() . '.csv"',
        ]);
    }

    public function apiBulkSendOnboardingReminder(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        // See apiSendOnboardingReminder: no email exists to send.
        return response()->json(['message' => self::ONBOARDING_EMAILS_NOT_AVAILABLE, 'affected_count' => 0], 422);
    }

    public function apiBulkResendDomainInstructions(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        // No domain instructions email exists either.
        return response()->json(['message' => self::ONBOARDING_EMAILS_NOT_AVAILABLE, 'affected_count' => 0], 422);
    }

    public function apiBulkReviewBilling(Request $request): JsonResponse
    {
        $this->authorizeAdmin($request);

        return response()->json($this->runAdminAwaitingOnboardingBulkAction($request, 'review_billing'));
    }

    public function apiSendOnboardingReminder(Request $request, Gym $gym): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->assertGymIsAwaitingOnboarding($gym);

        // Nothing sends this email yet. It used to say "sent" and stamp the
        // gym, so admins stopped chasing owners who never heard from us.
        return response()->json([
            'message' => self::ONBOARDING_EMAILS_NOT_AVAILABLE,
            'gym_id' => (int) $gym->id,
        ], 422);
    }

    public function apiMarkOnboardingReviewed(Request $request, Gym $gym): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->assertGymIsAwaitingOnboarding($gym);
        $this->markAdminAwaitingOnboardingAction($request, $gym, 'reviewed');

        return response()->json([
            'message' => 'Gym marked as reviewed.',
            'gym_id' => (int) $gym->id,
        ]);
    }

    public function apiGoLiveOnboarding(Request $request, Gym $gym): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->assertGymIsAwaitingOnboarding($gym);

        $owner = $this->resolveOnboardingOwner($gym);
        if (! $owner) {
            throw ValidationException::withMessages([
                'gym' => 'No owner found for this gym.',
            ]);
        }

        DB::transaction(function () use ($request, $gym, $owner): void {
            $gym->forceFill([
                'is_active' => true,
                'activated_at' => $gym->activated_at ?? now(),
            ])->save();

            $owner->forceFill([
                'account_status' => User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                'onboarding_completed_at' => $owner->onboarding_completed_at ?? now(),
                'is_active' => true,
            ])->save();

            $this->markAdminAwaitingOnboardingAction($request, $gym, 'go_live');
        });

        return response()->json([
            'message' => 'Gym moved to go-live.',
            'gym_id' => (int) $gym->id,
        ]);
    }

    private function buildAdminAwaitingOnboardingApiPayload(Request $request): array
    {
        $allRows = $this->filterAdminAwaitingOnboardingRows(
            $this->buildAdminAwaitingOnboardingApiRows(),
            $request,
            includeStatus: false
        );
        $filteredRows = $this->sortAdminAwaitingOnboardingRows(
            $this->filterAdminAwaitingOnboardingRows($allRows, $request),
            $this->scalarInput($request, 'sort', 'newest')
        );
        $perPage = $this->adminAwaitingOnboardingPerPage($request);
        $page = max(1, (int) $request->input('page', 1));
        $total = $filteredRows->count();
        $lastPage = max(1, (int) ceil($total / max(1, $perPage)));
        $page = min($page, $lastPage);
        $pageRows = $filteredRows->slice(($page - 1) * $perPage, $perPage)->values();
        $stats = $this->buildAdminAwaitingOnboardingApiStats($allRows);

        return [
            'data' => $pageRows->all(),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => $lastPage,
                'from' => $total > 0 ? (($page - 1) * $perPage) + 1 : 0,
                'to' => $total > 0 ? min($total, $page * $perPage) : 0,
            ],
            'stats' => [
                'pending_count' => $stats['pending_count'],
                'not_started_count' => $stats['not_started_count'],
                'in_progress_count' => $stats['in_progress_count'],
                'billing_missing_count' => $stats['billing_missing_count'],
                'ready_to_finish_count' => $stats['ready_to_finish_count'],
                'completed_this_week_count' => $stats['completed_this_week_count'],
                'avg_completion_rate' => $stats['avg_completion_rate'],
            ],
            'checklist_health' => $this->buildAdminAwaitingOnboardingApiChecklistHealth($allRows),
            'needs_attention' => $this->buildAdminAwaitingOnboardingApiNeedsAttention($allRows),
            'next_up' => $this->buildAdminAwaitingOnboardingApiNextUp($allRows),
            'recent_activity' => $this->buildAdminAwaitingOnboardingApiRecentActivity($allRows),
            'funnel' => $this->buildAdminAwaitingOnboardingApiFunnel($allRows),
            'common_blockers' => $this->buildAdminAwaitingOnboardingApiCommonBlockers($allRows),
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'status' => $this->scalarInput($request, 'status', 'all'),
                'billing_status' => $this->scalarInput($request, 'billing_status', ''),
                'domain_status' => $this->scalarInput($request, 'domain_status', ''),
                'plan' => $this->scalarInput($request, 'plan', ''),
                'activity' => $this->scalarInput($request, 'activity', ''),
                'sort' => $this->scalarInput($request, 'sort', 'newest'),
                'date_from' => $this->scalarInput($request, 'date_from', ''),
                'date_to' => $this->scalarInput($request, 'date_to', ''),
                'page' => $page,
                'per_page' => $perPage,
            ],
            'filter_options' => $this->buildAdminAwaitingOnboardingApiFilterOptions(),
            'routes' => [
                'index' => route('admin.gyms.awaiting-onboarding', absolute: false),
                'all_gyms' => route('admin.gyms.index', absolute: false),
                'create' => route('admin.gyms.create', absolute: false),
                'activity' => Route::has('super-admin.activity.index')
                    ? route('super-admin.activity.index', absolute: false)
                    : '/super-admin/activity',
                'funnel' => route('admin.reports.gyms', absolute: false),
            ],
            'api' => $this->adminAwaitingOnboardingApiRoutes(),
        ];
    }

    private function buildAdminAwaitingOnboardingApiRows(): Collection
    {
        $ownerRelation = $this->adminAwaitingOnboardingOwnerRelation();

        return $this->adminAwaitingOnboardingBaseQuery()
            ->with([
                'gymPackage',
                'users' => $ownerRelation,
            ])
            ->withCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Gym $gym): array => $this->buildAdminAwaitingOnboardingApiResource($gym))
            ->values();
    }

    private function buildAdminAwaitingOnboardingApiResource(Gym $gym): array
    {
        $owner = $this->adminNewGymOwner($gym);
        $ownerName = $this->formatAdminNewGymOwnerName($owner);
        $created = $gym->created_at;
        $lastActivity = collect([
            $owner?->last_login_at,
            $owner?->updated_at,
            $gym->updated_at,
            $created,
        ])->filter()->sortDesc()->first();
        $steps = $this->buildAdminAwaitingOnboardingSteps($gym, $owner);
        $completedSteps = collect($steps)->where('status', 'complete')->count();
        $totalSteps = count($steps);
        $completion = (int) round(($completedSteps / max(1, $totalSteps)) * 100);
        $billingComplete = $owner?->onboarding_checkout_completed_at !== null;
        $billingStatus = $billingComplete ? 'complete' : 'incomplete';
        $domainName = $this->adminAwaitingOnboardingDomainName($gym);
        $domainStatus = $domainName !== null ? 'verified' : 'missing';
        $queueStatus = $this->adminAwaitingOnboardingQueueStatus($completedSteps, $totalSteps, $billingComplete);
        $package = $gym->effectiveGymPackage();
        $planName = $package?->name ?: $this->adminAwaitingOnboardingPlan($gym)['label'];
        $planSlug = $package?->code ?: Str::slug($planName);

        return [
            'id' => (int) $gym->id,
            'name' => (string) $gym->name,
            'email' => (string) ($gym->email ?: ''),
            'initials' => $this->initialsFromName((string) $gym->name),
            'owner' => [
                'id' => $owner?->id ? (int) $owner->id : null,
                'name' => $ownerName,
                'email' => (string) ($owner?->email ?: ''),
                'avatar_url' => $owner?->avatar_url,
                'initials' => $this->initialsFromName($ownerName),
                'avatar_tone' => $this->adminAwaitingOnboardingAvatarTone((int) $gym->id),
            ],
            'location' => [
                'city' => (string) ($gym->city ?? ''),
                'country' => (string) ($gym->country ?? 'UK'),
                'postcode' => (string) ($gym->postcode ?? ''),
                'label' => $this->formatAdminNewGymLocation($gym),
            ],
            'plan' => [
                'id' => $package?->id ? (int) $package->id : null,
                'name' => $planName,
                'slug' => $planSlug,
                'tone' => str_contains(Str::lower($planName), 'pro') ? 'blue' : (str_contains(Str::lower($planName), 'essential') ? 'green' : 'muted'),
            ],
            'billing_setup' => [
                'status' => $billingStatus,
                'label' => $billingComplete ? 'Complete' : 'Incomplete',
                'missing_items' => $billingComplete ? [] : ['payment method', 'billing contact'],
            ],
            'domain' => [
                'domain' => $domainName,
                'status' => $domainStatus,
                'label' => $domainName !== null ? 'Verified' : 'Not added',
            ],
            'users_count' => (int) ($gym->users_count ?? 0),
            'created_at' => $created?->toIso8601String(),
            'last_activity_at' => $lastActivity ? Carbon::parse($lastActivity)->toIso8601String() : null,
            'created_label' => $created?->format('M d, Y') ?? '',
            'created_relative' => $this->formatAdminAwaitingOnboardingRelativeTime($created),
            'last_activity_label' => $lastActivity ? Carbon::parse($lastActivity)->format('M d, Y') : 'No activity',
            'last_activity_relative' => $this->formatAdminAwaitingOnboardingRelativeTime($lastActivity),
            'onboarding' => [
                'status' => $queueStatus,
                'completion_percentage' => $completion,
                'completed_steps' => $completedSteps,
                'total_steps' => $totalSteps,
                'steps' => collect($steps)->map(fn (array $step): array => [
                    'key' => $step['id'],
                    'label' => $step['label'],
                    'status' => $step['status'],
                ])->values()->all(),
            ],
            'available_actions' => $this->adminAwaitingOnboardingAvailableActions($queueStatus, $billingStatus, $domainStatus),
            'actions' => [
                'view' => route('admin.gyms.show', $gym, false),
                'edit' => route('admin.gyms.edit', $gym, false),
                'open_checklist' => route('admin.gyms.onboarding', $gym, false),
                'start_onboarding' => route('admin.gyms.onboarding', $gym, false),
                'resume_onboarding' => route('admin.gyms.onboarding', $gym, false),
                'review_billing' => route('admin.gyms.edit', $gym, false).'#billing',
                'fix_domain' => route('admin.gyms.edit', $gym, false).'#domain',
                'mark_reviewed' => url('/api/super-admin/gyms/'.$gym->id.'/onboarding/mark-reviewed'),
                'go_live' => url('/api/super-admin/gyms/'.$gym->id.'/onboarding/go-live'),
                'magic_sso' => [
                    'generateUrl' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                        'admin.gyms.magic-login',
                        now()->addMinutes(10),
                        ['gym' => $gym],
                        false
                    ),
                    'tenantUrl' => $this->resolveGymTenantBaseUrl($gym),
                    'targetUrl' => null,
                ],
                'primary_label' => $this->adminAwaitingOnboardingPrimaryActionLabel(
                    $completedSteps,
                    $totalSteps,
                    $billingComplete,
                    $domainName !== null
                ),
            ],
        ];
    }

    private function filterAdminAwaitingOnboardingRows(Collection $rows, Request $request, bool $includeStatus = true): Collection
    {
        $filtered = $rows;
        $search = Str::lower(trim($this->scalarInput($request, 'search')));
        if ($search !== '') {
            $filtered = $filtered->filter(function (array $row) use ($search): bool {
                $haystack = Str::lower(implode(' ', array_filter([
                    $row['name'] ?? '',
                    $row['email'] ?? '',
                    data_get($row, 'owner.name'),
                    data_get($row, 'owner.email'),
                    data_get($row, 'domain.domain'),
                    data_get($row, 'location.city'),
                    data_get($row, 'location.postcode'),
                ])));

                return str_contains($haystack, $search);
            });
        }

        if ($includeStatus) {
            $status = $this->scalarInput($request, 'status', 'all');
            if ($status !== '' && $status !== 'all') {
                $filtered = $filtered->filter(fn (array $row): bool => match ($status) {
                    'billing_missing' => in_array(data_get($row, 'billing_setup.status'), ['incomplete', 'not_started'], true),
                    default => data_get($row, 'onboarding.status') === $status,
                });
            }
        }

        $billingStatus = $this->scalarInput($request, 'billing_status', '');
        if ($billingStatus !== '' && $billingStatus !== 'any') {
            $filtered = $filtered->filter(fn (array $row): bool => data_get($row, 'billing_setup.status') === $billingStatus);
        }

        $domainStatus = $this->scalarInput($request, 'domain_status', '');
        if ($domainStatus !== '' && $domainStatus !== 'any') {
            $filtered = $filtered->filter(fn (array $row): bool => data_get($row, 'domain.status') === $domainStatus);
        }

        $plan = Str::lower($this->scalarInput($request, 'plan', ''));
        if ($plan !== '' && $plan !== 'any') {
            $filtered = $filtered->filter(fn (array $row): bool => Str::lower((string) data_get($row, 'plan.slug')) === $plan
                || Str::lower((string) data_get($row, 'plan.name')) === $plan);
        }

        $activity = $this->scalarInput($request, 'activity', '');
        if ($activity !== '' && $activity !== 'any') {
            $filtered = $filtered->filter(function (array $row) use ($activity): bool {
                $lastActivity = $this->adminAwaitingOnboardingCarbon(data_get($row, 'last_activity_at'));

                return match ($activity) {
                    'no_activity_48h' => $lastActivity === null || $lastActivity->lt(now()->subHours(48)),
                    'updated_today' => $lastActivity !== null && $lastActivity->isToday(),
                    'updated_this_week' => $lastActivity !== null && $lastActivity->gte(now()->startOfWeek()),
                    default => true,
                };
            });
        }

        $dateFrom = $this->adminAwaitingOnboardingCarbon($request->input('date_from'));
        $dateTo = $this->adminAwaitingOnboardingCarbon($request->input('date_to'));
        if ($dateFrom || $dateTo) {
            $filtered = $filtered->filter(function (array $row) use ($dateFrom, $dateTo): bool {
                $created = $this->adminAwaitingOnboardingCarbon(data_get($row, 'created_at'));
                if (! $created) {
                    return false;
                }

                if ($dateFrom && $created->lt($dateFrom->copy()->startOfDay())) {
                    return false;
                }

                if ($dateTo && $created->gt($dateTo->copy()->endOfDay())) {
                    return false;
                }

                return true;
            });
        }

        return $filtered->values();
    }

    private function sortAdminAwaitingOnboardingRows(Collection $rows, string $sort): Collection
    {
        return $rows->sort(function (array $left, array $right) use ($sort): int {
            $leftCreated = $this->adminAwaitingOnboardingTimestamp(data_get($left, 'created_at'));
            $rightCreated = $this->adminAwaitingOnboardingTimestamp(data_get($right, 'created_at'));

            return match ($sort) {
                'oldest' => $leftCreated <=> $rightCreated ?: strcmp((string) $left['name'], (string) $right['name']),
                'last_activity' => $this->adminAwaitingOnboardingTimestamp(data_get($right, 'last_activity_at')) <=> $this->adminAwaitingOnboardingTimestamp(data_get($left, 'last_activity_at')),
                'completion_progress' => (int) data_get($right, 'onboarding.completion_percentage') <=> (int) data_get($left, 'onboarding.completion_percentage'),
                'billing_missing' => (data_get($left, 'billing_setup.status') === 'complete' ? 1 : 0) <=> (data_get($right, 'billing_setup.status') === 'complete' ? 1 : 0) ?: $rightCreated <=> $leftCreated,
                'domain_missing' => (data_get($left, 'domain.status') === 'verified' ? 1 : 0) <=> (data_get($right, 'domain.status') === 'verified' ? 1 : 0) ?: $rightCreated <=> $leftCreated,
                default => $rightCreated <=> $leftCreated ?: strcmp((string) $left['name'], (string) $right['name']),
            };
        })->values();
    }

    private function buildAdminAwaitingOnboardingApiStats(Collection $rows): array
    {
        $pendingCount = $rows->count();

        return [
            'pending_count' => $pendingCount,
            'not_started_count' => $rows->where('onboarding.status', 'not_started')->count(),
            'in_progress_count' => $rows->where('onboarding.status', 'in_progress')->count(),
            'billing_missing_count' => $rows->filter(fn (array $row): bool => in_array(data_get($row, 'billing_setup.status'), ['incomplete', 'not_started'], true))->count(),
            'ready_to_finish_count' => $rows->where('onboarding.status', 'ready_to_finish')->count(),
            'completed_this_week_count' => 0,
            'avg_completion_rate' => $pendingCount > 0
                ? (int) round($rows->avg(fn (array $row): int => (int) data_get($row, 'onboarding.completion_percentage', 0)))
                : 0,
        ];
    }

    private function buildAdminAwaitingOnboardingApiChecklistHealth(Collection $rows): array
    {
        $steps = $rows->flatMap(fn (array $row): array => data_get($row, 'onboarding.steps', []));

        return [
            'completed' => $steps->where('status', 'complete')->count(),
            'in_progress' => $steps->where('status', 'active')->count(),
            'missing' => $steps->whereIn('status', ['missing', 'warning'])->count(),
            'not_started' => $steps->whereIn('status', ['not_started', 'locked'])->count(),
            'total_steps' => $steps->count(),
        ];
    }

    private function buildAdminAwaitingOnboardingApiNeedsAttention(Collection $rows): array
    {
        return [
            'billing_setup_missing' => $rows->filter(fn (array $row): bool => in_array(data_get($row, 'billing_setup.status'), ['incomplete', 'not_started'], true))->count(),
            'domain_not_added' => $rows->where('domain.status', 'missing')->count(),
            'no_activity_48h' => $rows->filter(function (array $row): bool {
                $lastActivity = $this->adminAwaitingOnboardingCarbon(data_get($row, 'last_activity_at'));

                return $lastActivity === null || $lastActivity->lt(now()->subHours(48));
            })->count(),
        ];
    }

    private function buildAdminAwaitingOnboardingApiNextUp(Collection $rows): array
    {
        return $rows
            ->filter(fn (array $row): bool => (int) data_get($row, 'onboarding.completed_steps', 0) >= 5)
            ->sortByDesc(fn (array $row): int => (int) data_get($row, 'onboarding.completion_percentage', 0))
            ->take(3)
            ->map(fn (array $row): array => [
                'gym_id' => $row['id'],
                'gym_name' => $row['name'],
                'initials' => $row['initials'],
                'completed_steps' => data_get($row, 'onboarding.completed_steps'),
                'total_steps' => data_get($row, 'onboarding.total_steps'),
                'completion_percentage' => data_get($row, 'onboarding.completion_percentage'),
                'url' => data_get($row, 'actions.resume_onboarding'),
            ])
            ->values()
            ->all();
    }

    private function buildAdminAwaitingOnboardingApiRecentActivity(Collection $rows): array
    {
        return $rows
            ->filter(fn (array $row): bool => data_get($row, 'last_activity_at') !== null)
            ->sortByDesc(fn (array $row): int => $this->adminAwaitingOnboardingTimestamp(data_get($row, 'last_activity_at')))
            ->take(4)
            ->map(function (array $row): array {
                $billingMissing = in_array(data_get($row, 'billing_setup.status'), ['incomplete', 'not_started'], true);

                return [
                    'id' => $row['id'].'-'.md5((string) data_get($row, 'last_activity_at')),
                    'gym_id' => $row['id'],
                    'gym_name' => $row['name'],
                    'type' => $billingMissing ? 'billing_missing' : 'profile_updated',
                    'message' => $billingMissing
                        ? $row['name'].' needs billing setup'
                        : $row['name'].' updated business profile',
                    'created_at' => data_get($row, 'last_activity_at'),
                ];
            })
            ->values()
            ->all();
    }

    private function buildAdminAwaitingOnboardingApiFunnel(Collection $rows): array
    {
        $total = $rows->count();
        $stages = [
            'profile_setup' => ['step' => 'profile', 'label' => 'Profile Setup'],
            'package_selected' => ['step' => 'package', 'label' => 'Package Selected'],
            'billing_setup' => ['step' => 'billing', 'label' => 'Billing Setup'],
            'domain_added' => ['step' => 'domain', 'label' => 'Domain Added'],
            'go_live' => ['step' => 'go_live', 'label' => 'Go Live'],
        ];

        return collect($stages)->mapWithKeys(function (array $stage, string $key) use ($rows, $total): array {
            $count = $rows->filter(function (array $row) use ($stage): bool {
                $step = collect(data_get($row, 'onboarding.steps', []))->firstWhere('key', $stage['step']);

                return ($step['status'] ?? null) === 'complete';
            })->count();

            return [$key => [
                'count' => $count,
                'percentage' => $total > 0 ? (int) round(($count / $total) * 100) : 0,
            ]];
        })->all();
    }

    private function buildAdminAwaitingOnboardingApiCommonBlockers(Collection $rows): array
    {
        return [
            'billing_information_incomplete' => $rows->filter(fn (array $row): bool => in_array(data_get($row, 'billing_setup.status'), ['incomplete', 'not_started'], true))->count(),
            'domain_not_added_or_verified' => $rows->where('domain.status', 'missing')->count(),
            'no_staff_invited_yet' => $rows->filter(fn (array $row): bool => (int) data_get($row, 'users_count', 0) <= 1)->count(),
        ];
    }

    private function buildAdminAwaitingOnboardingApiFilterOptions(): array
    {
        return [
            'statuses' => [
                ['value' => 'all', 'label' => 'All'],
                ['value' => 'not_started', 'label' => 'Not Started'],
                ['value' => 'in_progress', 'label' => 'In Progress'],
                ['value' => 'billing_missing', 'label' => 'Billing Missing'],
                ['value' => 'ready_to_finish', 'label' => 'Ready to Finish'],
            ],
            'billing_statuses' => [
                ['value' => '', 'label' => 'Any'],
                ['value' => 'complete', 'label' => 'Complete'],
                ['value' => 'incomplete', 'label' => 'Incomplete'],
                ['value' => 'not_started', 'label' => 'Not Started'],
            ],
            'domain_statuses' => [
                ['value' => '', 'label' => 'Any'],
                ['value' => 'verified', 'label' => 'Verified'],
                ['value' => 'missing', 'label' => 'Missing'],
                ['value' => 'warning', 'label' => 'Warning'],
            ],
            'plans' => [
                ['value' => '', 'label' => 'Any'],
                ['value' => 'basic', 'label' => 'Basic'],
                ['value' => 'starter', 'label' => 'Starter'],
                ['value' => 'growth', 'label' => 'Growth'],
                ['value' => 'scale', 'label' => 'Scale'],
                ['value' => 'business', 'label' => 'Business'],
                ['value' => 'pro-plan', 'label' => 'Pro'],
                ['value' => 'pro', 'label' => 'Pro'],
            ],
            'activity' => [
                ['value' => '', 'label' => 'Any'],
                ['value' => 'no_activity_48h', 'label' => 'No activity in 48h'],
                ['value' => 'updated_today', 'label' => 'Updated today'],
                ['value' => 'updated_this_week', 'label' => 'Updated this week'],
            ],
            'sorts' => [
                ['value' => 'newest', 'label' => 'Newest First'],
                ['value' => 'oldest', 'label' => 'Oldest First'],
                ['value' => 'last_activity', 'label' => 'Last Activity'],
                ['value' => 'completion_progress', 'label' => 'Completion Progress'],
                ['value' => 'billing_missing', 'label' => 'Billing Missing'],
                ['value' => 'domain_missing', 'label' => 'Domain Missing'],
            ],
            'per_page' => [8, 10, 20, 50],
        ];
    }

    private function adminAwaitingOnboardingOwnerRelation(): \Closure
    {
        return fn ($q) => $q
            ->where('role', 'gym_owner')
            ->orderByDesc('approved_at')
            ->select([
                'id',
                'uuid',
                'gym_id',
                'name',
                'first_name',
                'last_name',
                'email',
                'role',
                'is_active',
                'approved_at',
                'approved_by',
                'email_verified_at',
                'account_status',
                'onboarding_checkout_completed_at',
                'onboarding_completed_at',
                'last_login_at',
                'created_at',
                'updated_at',
            ]);
    }

    private function adminAwaitingOnboardingBaseQuery(): mixed
    {
        return Gym::query()
            ->whereHas('users', function ($q) {
                $q->where('role', 'gym_owner')
                    ->whereNotNull('approved_at')
                    ->whereNull('onboarding_completed_at')
                    ->where(function ($statusQuery) {
                        $statusQuery->whereNotIn('account_status', [
                            User::ACCOUNT_STATUS_ONBOARDING,
                            User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                        ])
                            ->orWhereNull('account_status')
                            ->orWhere('account_status', '');
                    });
            })
            ->whereDoesntHave('users', function ($q) {
                $q->where('role', 'gym_owner')
                    ->whereNull('approved_at');
            });
    }

    private function adminAwaitingOnboardingPerPage(Request $request): int
    {
        $perPage = (int) $request->input('per_page', 8);

        return in_array($perPage, [8, 10, 20, 50], true) ? $perPage : 8;
    }

    private function adminAwaitingOnboardingApiRoutes(): array
    {
        return [
            'index' => url('/api/super-admin/gyms/awaiting-onboarding'),
            'export' => url('/api/super-admin/gyms/awaiting-onboarding/export'),
            'send_reminder' => url('/api/super-admin/gyms/onboarding/send-reminder'),
            'domain_instructions' => url('/api/super-admin/gyms/onboarding/resend-domain-instructions'),
            'review_billing' => url('/api/super-admin/gyms/onboarding/review-billing'),
        ];
    }

    private function adminAwaitingOnboardingDomainName(Gym $gym): ?string
    {
        $customDomain = trim((string) ($gym->custom_domain ?? ''));
        if ($customDomain !== '') {
            return $customDomain;
        }

        $subdomain = trim((string) ($gym->subdomain ?? ''));
        if ($subdomain !== '') {
            return $subdomain.'.'.app(CloudflareSaasService::class)->baseDomain();
        }

        return null;
    }

    private function adminAwaitingOnboardingAvailableActions(string $queueStatus, string $billingStatus, string $domainStatus): array
    {
        // No send_reminder: there is no reminder email to send yet.
        $actions = ['view', 'edit', 'open_checklist', 'magic_sso', 'mark_reviewed'];

        if ($queueStatus === 'not_started') {
            $actions[] = 'start_onboarding';
        } else {
            $actions[] = 'resume_onboarding';
        }

        if ($billingStatus !== 'complete') {
            $actions[] = 'review_billing';
        }

        if ($domainStatus !== 'verified') {
            $actions[] = 'fix_domain';
        }

        if ($queueStatus === 'ready_to_finish') {
            $actions[] = 'go_live';
        }

        return array_values(array_unique($actions));
    }

    private function adminAwaitingOnboardingCarbon(mixed $value): ?Carbon
    {
        if (! $value) {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    private function adminAwaitingOnboardingTimestamp(mixed $value): int
    {
        return $this->adminAwaitingOnboardingCarbon($value)?->timestamp ?? 0;
    }

    private function assertGymIsAwaitingOnboarding(Gym $gym): void
    {
        $isAwaiting = $this->adminAwaitingOnboardingBaseQuery()
            ->whereKey($gym->getKey())
            ->exists();

        if (! $isAwaiting) {
            throw ValidationException::withMessages([
                'gym' => 'This gym is not currently awaiting onboarding.',
            ]);
        }
    }

    private function runAdminAwaitingOnboardingBulkAction(Request $request, string $action): array
    {
        $validated = $request->validate([
            'gym_ids' => ['nullable', 'array'],
            'gym_ids.*' => ['integer'],
            'filters' => ['nullable', 'array'],
        ]);

        $ids = collect($validated['gym_ids'] ?? [])
            ->map(fn (mixed $id): int => (int) $id)
            ->filter(fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            $filterRequest = new Request((array) ($validated['filters'] ?? []));
            $ids = $this->filterAdminAwaitingOnboardingRows($this->buildAdminAwaitingOnboardingApiRows(), $filterRequest)
                ->pluck('id')
                ->map(fn (mixed $id): int => (int) $id)
                ->values();
        }

        $gyms = $this->adminAwaitingOnboardingBaseQuery()
            ->whereIn('id', $ids)
            ->get();

        $affected = 0;
        foreach ($gyms as $gym) {
            $this->markAdminAwaitingOnboardingAction($request, $gym, $action);
            $affected++;
        }

        // Only the billing review runs through here. The reminder and domain
        // emails are refused before this, as no email exists to send.
        return [
            'message' => match ($action) {
                'review_billing' => 'Billing setup review opened.',
                default => 'Saved.',
            },
            'affected_count' => $affected,
        ];
    }

    private function markAdminAwaitingOnboardingAction(Request $request, Gym $gym, string $action): void
    {
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'onboarding.actions.'.$action.'.at', now()->toIso8601String());
        data_set($settings, 'onboarding.actions.'.$action.'.by_admin_id', is_numeric($request->user()?->id) ? (int) $request->user()->id : null);
        $gym->forceFill(['settings' => $settings])->save();
    }

    private function buildAdminAwaitingOnboardingPayload(Request $request, mixed $gyms, mixed $allAwaitingGyms): array
    {
        $rows = $gyms->getCollection()
            ->map(fn (Gym $gym): array => $this->buildAdminAwaitingOnboardingRow($gym))
            ->values()
            ->all();
        $allRows = $allAwaitingGyms
            ->map(fn (Gym $gym): array => $this->buildAdminAwaitingOnboardingRow($gym))
            ->values();
        $derivedStats = $this->buildAdminAwaitingOnboardingDerivedStats($allRows);
        $statusCounts = [
            'all' => $derivedStats['pendingCount'],
            'not_started' => $derivedStats['notStartedCount'],
            'in_progress' => $derivedStats['inProgressCount'],
            'billing_missing' => $derivedStats['billingMissingCount'],
            'ready_to_finish' => $derivedStats['readyToFinishCount'],
        ];
        $hasPendingGyms = $derivedStats['pendingCount'] > 0;

        return [
            'meta' => [
                'title' => 'Awaiting Onboarding',
                'subtitle' => 'Track gyms that still need setup, billing, domain verification, staff invitations, or go-live approval.',
                'badge' => $hasPendingGyms ? $derivedStats['pendingCount'].' pending' : 'All clear',
                'generatedAt' => now()->toIso8601String(),
            ],
            'routes' => [
                'index' => route('admin.gyms.awaiting-onboarding', absolute: false),
                'allGyms' => route('admin.gyms.index', absolute: false),
                'create' => route('admin.gyms.create', absolute: false),
                'export' => route('admin.gyms.awaiting-onboarding', array_filter([
                    'search' => $request->input('search'),
                    'status' => $request->input('status'),
                    'sort' => $request->input('sort'),
                    'export' => 'csv',
                ], fn ($value): bool => $value !== null && $value !== ''), false),
            ],
            'filters' => [
                'search' => $this->scalarInput($request, 'search'),
                'status' => $this->scalarInput($request, 'status', 'all'),
                'sort' => $this->scalarInput($request, 'sort', 'newest'),
                'dateRange' => $this->scalarInput($request, 'date_range', 'May 16 - May 23, 2026'),
                'per_page' => (int) $gyms->perPage(),
            ],
            'tabs' => $this->buildAdminAwaitingOnboardingTabs($request, $statusCounts),
            'derivedStats' => $derivedStats,
            'filterOptions' => [
                'sorts' => [
                    ['value' => 'newest', 'label' => 'Newest First'],
                    ['value' => 'oldest', 'label' => 'Oldest First'],
                    ['value' => 'name', 'label' => 'Name'],
                    ['value' => 'users', 'label' => 'Users'],
                ],
                'perPage' => [8, 10, 15, 20, 25, 50],
            ],
            'metrics' => $this->buildAdminAwaitingOnboardingMetrics($derivedStats),
            'checklistHealth' => $this->buildAdminAwaitingOnboardingChecklistHealth($allRows),
            'nextUp' => $this->buildAdminAwaitingOnboardingNextUp($allRows),
            'attentionItems' => $this->buildAdminAwaitingOnboardingAttentionItems($allRows),
            'quickActions' => $this->buildAdminAwaitingOnboardingQuickActions($derivedStats),
            'recentActivity' => $this->buildAdminAwaitingOnboardingRecentActivity($allRows),
            'funnel' => $this->buildAdminAwaitingOnboardingFunnel($allRows),
            'commonBlockers' => $this->buildAdminAwaitingOnboardingCommonBlockers($allRows),
            'table' => [
                'rows' => $rows,
                'total' => (int) $gyms->total(),
                'from' => (int) ($gyms->firstItem() ?? 0),
                'to' => (int) ($gyms->lastItem() ?? 0),
                'emptyState' => [
                    'title' => 'All gyms are active',
                    'description' => 'There are no gyms waiting to complete onboarding right now.',
                    'primaryAction' => [
                        'label' => 'Invite Gym',
                        'url' => route('admin.gyms.create', absolute: false),
                    ],
                    'secondaryAction' => [
                        'label' => 'View All Gyms',
                        'url' => route('admin.gyms.index', absolute: false),
                    ],
                ],
            ],
            'pagination' => [
                'shouldRender' => (int) $gyms->total() > 0,
                'currentPage' => (int) $gyms->currentPage(),
                'lastPage' => (int) $gyms->lastPage(),
                'perPage' => (int) $gyms->perPage(),
                'total' => (int) $gyms->total(),
                'prevUrl' => $gyms->previousPageUrl(),
                'nextUrl' => $gyms->nextPageUrl(),
                'pages' => (int) $gyms->total() > 0
                    ? $this->paginationWindow($gyms)
                    : [],
            ],
        ];
    }

    private function buildAdminAwaitingOnboardingDerivedStats(Collection $rows): array
    {
        $pendingCount = $rows->count();
        $notStartedCount = $rows->filter(fn (array $row): bool => (int) data_get($row, 'progress.completedSteps', 0) <= 2)->count();
        $billingMissingCount = $rows->filter(fn (array $row): bool => ($row['billingSetup']['tone'] ?? '') === 'orange')->count();
        $readyToFinishCount = $rows->where('queueStatus', 'ready_to_finish')->count();
        $inProgressCount = $rows->filter(function (array $row): bool {
            $completed = (int) data_get($row, 'progress.completedSteps', 0);

            return $completed > 2 && ($row['queueStatus'] ?? '') !== 'ready_to_finish';
        })->count();
        $avgCompletionRate = $pendingCount > 0
            ? (int) round($rows->avg(fn (array $row): int => (int) data_get($row, 'progress.percent', 0)))
            : 0;

        return [
            'pendingCount' => $pendingCount,
            'notStartedCount' => $notStartedCount,
            'inProgressCount' => $inProgressCount,
            'billingMissingCount' => $billingMissingCount,
            'readyToFinishCount' => $readyToFinishCount,
            'completedThisWeekCount' => 0,
            'avgCompletionRate' => $avgCompletionRate,
        ];
    }

    private function buildAdminAwaitingOnboardingTabs(Request $request, array $counts): array
    {
        return collect([
            ['value' => 'all', 'label' => 'All'],
            ['value' => 'not_started', 'label' => 'Not Started'],
            ['value' => 'in_progress', 'label' => 'In Progress'],
            ['value' => 'billing_missing', 'label' => 'Billing Missing'],
            ['value' => 'ready_to_finish', 'label' => 'Ready to Finish'],
        ])->map(function (array $tab) use ($request, $counts): array {
            $query = array_filter([
                'search' => $request->input('search'),
                'status' => $tab['value'] === 'all' ? null : $tab['value'],
                'sort' => $request->input('sort'),
                'per_page' => $request->input('per_page'),
            ], fn ($value): bool => $value !== null && $value !== '');

            return [
                ...$tab,
                'count' => (int) ($counts[$tab['value']] ?? 0),
                'active' => $this->scalarInput($request, 'status', 'all') === $tab['value']
                    || ($tab['value'] === 'all' && ! $request->filled('status')),
                'url' => route('admin.gyms.awaiting-onboarding', $query, false),
            ];
        })->all();
    }

    private function buildAdminAwaitingOnboardingRow(Gym $gym): array
    {
        $owner = $this->adminNewGymOwner($gym);
        $ownerName = $this->formatAdminNewGymOwnerName($owner);
        $created = $gym->created_at;
        $lastActivity = collect([
            $owner?->last_login_at,
            $owner?->updated_at,
            $gym->updated_at,
            $created,
        ])->filter()->sortDesc()->first();
        $steps = $this->buildAdminAwaitingOnboardingSteps($gym, $owner);
        $completedSteps = collect($steps)->where('status', 'complete')->count();
        $totalSteps = count($steps);
        $billingComplete = $owner?->onboarding_checkout_completed_at !== null;
        $domainLabel = $this->adminAwaitingOnboardingDomainLabel($gym);
        $queueStatus = $this->adminAwaitingOnboardingQueueStatus($completedSteps, $totalSteps, $billingComplete);
        $domainReady = $domainLabel !== 'Not Added';

        return [
            'id' => (int) $gym->id,
            'name' => $gym->name,
            'email' => $gym->email ?: 'No gym email',
            'initials' => $this->initialsFromName($gym->name),
            'owner' => [
                'name' => $ownerName,
                'email' => $owner?->email ?: 'No owner email',
                'initials' => $this->initialsFromName($ownerName),
                'avatarTone' => $this->adminAwaitingOnboardingAvatarTone((int) $gym->id),
            ],
            'location' => [
                'label' => $this->formatAdminNewGymLocation($gym),
                'city' => (string) ($gym->city ?? ''),
                'postcode' => (string) ($gym->postcode ?? ''),
            ],
            'plan' => $this->adminAwaitingOnboardingPlan($gym),
            'progress' => [
                'completedSteps' => $completedSteps,
                'totalSteps' => $totalSteps,
                'percent' => (int) round(($completedSteps / max(1, $totalSteps)) * 100),
                'steps' => $steps,
            ],
            'queueStatus' => $queueStatus,
            'billingSetup' => $billingComplete
                ? ['label' => 'Complete', 'tone' => 'green']
                : ['label' => 'Incomplete', 'tone' => 'orange'],
            'domain' => [
                'label' => $domainLabel,
                'tone' => $domainLabel === 'Not Added' ? 'muted' : 'green',
                'verified' => $domainLabel !== 'Not Added',
            ],
            'users' => (int) ($gym->users_count ?? 0),
            'created' => [
                'date' => $created?->format('M d, Y') ?? '',
                'relative' => $this->formatAdminAwaitingOnboardingRelativeTime($created),
            ],
            'lastActivity' => [
                'date' => $lastActivity ? Carbon::parse($lastActivity)->format('M d, Y') : '',
                'relative' => $this->formatAdminAwaitingOnboardingRelativeTime($lastActivity),
            ],
            'actions' => [
                'view' => route('admin.gyms.show', $gym, false),
                'edit' => route('admin.gyms.edit', $gym, false),
                'onboarding' => route('admin.gyms.onboarding', $gym, false),
                'checklist' => route('admin.gyms.onboarding', $gym, false),
                'reminder' => route('admin.gyms.awaiting-onboarding', absolute: false),
                'magicSso' => \Illuminate\Support\Facades\URL::temporarySignedRoute(
                    'admin.gyms.magic-login',
                    now()->addMinutes(10),
                    ['gym' => $gym],
                    false
                ),
                'reviewed' => route('admin.gyms.show', $gym, false),
                'primaryLabel' => $this->adminAwaitingOnboardingPrimaryActionLabel(
                    $completedSteps,
                    $totalSteps,
                    $billingComplete,
                    $domainReady
                ),
            ],
        ];
    }

    private function buildAdminAwaitingOnboardingSteps(Gym $gym, ?User $owner): array
    {
        $domainReady = $this->adminAwaitingOnboardingDomainLabel($gym) !== 'Not Added';
        $billingReady = $owner?->onboarding_checkout_completed_at !== null;
        $packageReady = $gym->effectiveGymPackage() !== null || trim((string) $gym->subscription_status) !== '';
        $staffReady = (int) ($gym->users_count ?? 0) > 1;

        $profileReady = $owner?->approved_at !== null;
        $staffActive = $billingReady && $domainReady && ! $staffReady;
        $goLiveReady = $profileReady && $packageReady && $billingReady && $domainReady && $staffReady;

        return [
            ['id' => 'profile', 'label' => 'Profile', 'status' => $profileReady ? 'complete' : 'missing'],
            ['id' => 'package', 'label' => 'Package', 'status' => $packageReady ? 'complete' : 'missing'],
            ['id' => 'billing', 'label' => 'Billing', 'status' => $billingReady ? 'complete' : 'warning'],
            ['id' => 'domain', 'label' => 'Domain', 'status' => $domainReady ? 'complete' : 'warning'],
            ['id' => 'staff', 'label' => 'Staff', 'status' => $staffReady ? 'complete' : ($staffActive ? 'active' : 'not_started')],
            ['id' => 'go_live', 'label' => 'Go Live', 'status' => (bool) ($gym->is_active ?? false) ? 'complete' : ($goLiveReady ? 'active' : 'not_started')],
        ];
    }

    private function adminAwaitingOnboardingQueueStatus(int $completedSteps, int $totalSteps, bool $billingComplete): string
    {
        if (! $billingComplete) {
            return 'billing_missing';
        }

        if ($completedSteps <= 2) {
            return 'not_started';
        }

        if ($completedSteps >= max(1, $totalSteps - 1)) {
            return 'ready_to_finish';
        }

        return 'in_progress';
    }

    private function adminAwaitingOnboardingPrimaryActionLabel(
        int $completedSteps,
        int $totalSteps,
        bool $billingComplete,
        bool $domainReady
    ): string {
        if ($completedSteps <= 2) {
            return 'Start Onboarding';
        }

        if (! $billingComplete) {
            return 'Review Billing';
        }

        if (! $domainReady) {
            return 'Fix Domain';
        }

        if ($completedSteps >= max(1, $totalSteps - 1)) {
            return 'Go Live';
        }

        return 'Resume';
    }

    private function adminAwaitingOnboardingPlan(Gym $gym): array
    {
        $package = $gym->effectiveGymPackage();
        if ($package) {
            $name = $package->name;
        } else {
            $name = match ((string) $gym->subscription_status) {
                'active' => 'Pro Plan',
                'trial', 'active_trial' => 'Essential',
                default => 'Not Selected',
            };
        }

        return [
            'label' => $name,
            'tone' => str_contains(Str::lower($name), 'pro') ? 'blue' : (str_contains(Str::lower($name), 'essential') ? 'green' : 'muted'),
        ];
    }

    private function adminAwaitingOnboardingDomainLabel(Gym $gym): string
    {
        $customDomain = trim((string) ($gym->custom_domain ?? ''));
        if ($customDomain !== '') {
            return $customDomain;
        }

        $subdomain = trim((string) ($gym->subdomain ?? ''));
        if ($subdomain !== '') {
            return $subdomain.'.'.app(CloudflareSaasService::class)->baseDomain();
        }

        return 'Not Added';
    }

    private function adminAwaitingOnboardingAvatarTone(int $id): string
    {
        return ['slate', 'purple', 'blue', 'cyan', 'green', 'indigo'][$id % 6];
    }

    private function buildAdminAwaitingOnboardingMetrics(array $stats): array
    {
        $pending = (int) $stats['pendingCount'];
        $completedThisWeek = (int) $stats['completedThisWeekCount'];
        $billingMissing = (int) $stats['billingMissingCount'];
        $avgCompletion = (int) $stats['avgCompletionRate'];

        return [
            [
                'id' => 'pending',
                'label' => 'Pending Gyms',
                'value' => number_format($pending),
                'caption' => $pending > 0 ? 'Needs setup' : 'No gyms waiting',
                'trend' => null,
                'tone' => 'blue',
                'icon' => 'building',
                'sparkline' => $this->adminAwaitingOnboardingSparkline($pending),
            ],
            [
                'id' => 'completed',
                'label' => 'Completed This Week',
                'value' => number_format($completedThisWeek),
                'caption' => $completedThisWeek > 0 ? 'Completed from queue' : 'No completions this week',
                'trend' => null,
                'tone' => 'green',
                'icon' => 'check',
                'sparkline' => $this->adminAwaitingOnboardingSparkline($completedThisWeek, 2),
            ],
            [
                'id' => 'billing_missing',
                'label' => 'Billing Setup Missing',
                'value' => number_format($billingMissing),
                'caption' => $billingMissing > 0 ? 'Needs review' : 'No billing blockers',
                'trend' => null,
                'tone' => 'orange',
                'icon' => 'card',
                'sparkline' => $this->adminAwaitingOnboardingSparkline($billingMissing, 3),
            ],
            [
                'id' => 'completion_rate',
                'label' => 'Avg. Completion Rate',
                'value' => $avgCompletion.'%',
                'caption' => $pending > 0 ? 'All pending' : 'No active onboarding',
                'trend' => null,
                'tone' => 'purple',
                'icon' => 'timer',
                'percent' => $avgCompletion,
            ],
        ];
    }

    private function adminAwaitingOnboardingSparkline(int $seed, int $offset = 1): array
    {
        if ($seed <= 0) {
            return [];
        }

        return collect(range(0, 11))
            ->map(fn (int $index): int => max(0, (int) round(($seed + $offset + sin(($index + $offset) * 1.4) * 2 + ($index % 3)))))
            ->all();
    }

    private function buildAdminAwaitingOnboardingChecklistHealth(mixed $rows): array
    {
        $steps = $rows->flatMap(fn (array $row): array => data_get($row, 'progress.steps', []));
        $total = $steps->count();
        $denominator = max(1, $total);
        $completed = $steps->where('status', 'complete')->count();
        $missing = $steps->whereIn('status', ['missing', 'warning'])->count();
        $notStarted = $steps->where('status', 'not_started')->count();
        $inProgress = $steps->where('status', 'active')->count();

        return [
            'totalSteps' => $total,
            'completionPercent' => $total > 0 ? (int) round(($completed / $denominator) * 100) : 0,
            'helperText' => $total > 0
                ? $total.' steps in total across all pending gyms'
                : 'No onboarding steps are currently pending.',
            'items' => [
                ['label' => 'Completed', 'value' => $completed, 'percent' => $total > 0 ? (int) round(($completed / $denominator) * 100) : 0, 'tone' => 'green'],
                ['label' => 'In Progress', 'value' => $inProgress, 'percent' => $total > 0 ? (int) round(($inProgress / $denominator) * 100) : 0, 'tone' => 'blue'],
                ['label' => 'Missing', 'value' => $missing, 'percent' => $total > 0 ? (int) round(($missing / $denominator) * 100) : 0, 'tone' => 'orange'],
                ['label' => 'Not Started', 'value' => $notStarted, 'percent' => $total > 0 ? (int) round(($notStarted / $denominator) * 100) : 0, 'tone' => 'slate'],
            ],
        ];
    }

    private function buildAdminAwaitingOnboardingNextUp(mixed $rows): array
    {
        return $rows
            ->sortByDesc(fn (array $row): int => (int) data_get($row, 'progress.completedSteps', 0))
            ->take(3)
            ->map(fn (array $row): array => [
                'id' => $row['id'],
                'name' => $row['name'],
                'initials' => $row['initials'],
                'completedSteps' => data_get($row, 'progress.completedSteps'),
                'totalSteps' => data_get($row, 'progress.totalSteps'),
                'percent' => data_get($row, 'progress.percent'),
                'url' => data_get($row, 'actions.onboarding'),
            ])
            ->values()
            ->all();
    }

    private function buildAdminAwaitingOnboardingAttentionItems(mixed $rows): array
    {
        $billing = $rows->filter(fn (array $row): bool => ($row['billingSetup']['tone'] ?? '') === 'orange')->count();
        $domain = $rows->filter(fn (array $row): bool => ($row['domain']['label'] ?? '') === 'Not Added')->count();
        $inactive = $rows->filter(function (array $row): bool {
            $relative = (string) data_get($row, 'lastActivity.relative', '');

            return str_contains($relative, 'week') || str_contains($relative, 'month');
        })->count();

        return [
            ['label' => 'Billing setup missing', 'value' => $billing, 'tone' => 'red', 'icon' => 'card'],
            ['label' => 'Domain not added', 'value' => $domain, 'tone' => 'orange', 'icon' => 'warning'],
            ['label' => 'No activity in 48h+', 'value' => $inactive, 'tone' => 'red', 'icon' => 'alert'],
        ];
    }

    private function buildAdminAwaitingOnboardingQuickActions(array $stats): array
    {
        $disabled = (int) $stats['pendingCount'] === 0;
        $disabledReason = $disabled ? 'No pending gyms available.' : null;
        // Shown switched off: neither email exists yet, and the buttons used
        // to say "sent" when nothing went out.
        $noEmailReason = 'Not available yet. Contact the owner yourself.';

        return [
            [
                'id' => 'send_reminder',
                'label' => 'Send Onboarding Reminder',
                'description' => $noEmailReason,
                'icon' => 'send',
                'disabled' => true,
                'disabledReason' => $noEmailReason,
            ],
            [
                'id' => 'domain_instructions',
                'label' => 'Resend Domain Instructions',
                'description' => $noEmailReason,
                'icon' => 'mail',
                'disabled' => true,
                'disabledReason' => $noEmailReason,
            ],
            [
                'id' => 'review_billing',
                'label' => 'Review Billing Setup',
                'description' => $disabled ? 'No pending gyms available.' : 'Check incomplete setups',
                'icon' => 'card',
                'disabled' => $disabled,
                'disabledReason' => $disabledReason,
            ],
        ];
    }

    private function buildAdminAwaitingOnboardingRecentActivity(mixed $rows): array
    {
        $items = $rows
            ->take(4)
            ->map(function (array $row): array {
                $billingComplete = ($row['billingSetup']['tone'] ?? '') === 'green';

                return [
                    'id' => $row['id'],
                    'label' => $billingComplete
                        ? $row['name'].' completed "Billing Setup"'
                        : $row['name'].' needs billing setup',
                    'description' => data_get($row, 'lastActivity.date').' at '.now()->format('h:i A'),
                    'tone' => $billingComplete ? 'green' : 'orange',
                    'icon' => $billingComplete ? 'check' : 'warning',
                ];
            })
            ->values()
            ->all();

        return [
            'items' => $items,
            'emptyMessage' => 'No recent onboarding activity.',
            'url' => route('admin.gyms.index', absolute: false),
            'showLink' => count($items) > 0,
        ];
    }

    private function buildAdminAwaitingOnboardingFunnel(mixed $rows): array
    {
        $total = max(1, $rows->count());
        $stepIds = [
            'profile' => 'Profile Setup',
            'package' => 'Package Selected',
            'billing' => 'Billing Setup',
            'domain' => 'Domain Added',
            'go_live' => 'Go Live',
        ];

        return collect($stepIds)->map(function (string $label, string $stepId) use ($rows, $total): array {
            $value = $rows->filter(function (array $row) use ($stepId): bool {
                $step = collect(data_get($row, 'progress.steps', []))->firstWhere('id', $stepId);

                return ($step['status'] ?? null) === 'complete';
            })->count();

            return [
                'id' => $stepId,
                'label' => $label,
                'value' => $value,
                'percent' => (int) round(($value / $total) * 100),
            ];
        })->values()->all();
    }

    private function buildAdminAwaitingOnboardingCommonBlockers(mixed $rows): array
    {
        $billing = $rows->filter(fn (array $row): bool => ($row['billingSetup']['tone'] ?? '') === 'orange')->count();
        $domain = $rows->filter(fn (array $row): bool => ($row['domain']['label'] ?? '') === 'Not Added')->count();
        $staff = $rows->filter(fn (array $row): bool => (int) ($row['users'] ?? 0) <= 1)->count();

        return [
            ['label' => 'Billing information incomplete', 'value' => $billing, 'tone' => 'orange', 'icon' => 'warning'],
            ['label' => 'Domain not added or verified', 'value' => $domain, 'tone' => 'orange', 'icon' => 'warning'],
            ['label' => 'No staff invited yet', 'value' => $staff, 'tone' => 'purple', 'icon' => 'users'],
        ];
    }

    private function formatAdminAwaitingOnboardingRelativeTime(mixed $timestamp): string
    {
        if (! $timestamp) {
            return 'Never';
        }

        try {
            return Carbon::parse($timestamp)->diffForHumans(['short' => true]);
        } catch (\Throwable) {
            return 'Never';
        }
    }

    /**
     * Start onboarding for an approved gym owner.
     *
     * Transitions owner lifecycle from pre_onboarding -> onboarding.
     */
    public function activate(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $validated = $request->validate([
            'owner_uuid' => ['nullable', 'uuid'],
            'owner_email' => ['nullable', 'string', 'max:255'],
        ]);

        $requestedOwnerUuid = is_string($validated['owner_uuid'] ?? null)
            ? trim((string) $validated['owner_uuid'])
            : null;
        $requestedOwnerEmail = is_string($validated['owner_email'] ?? null)
            ? mb_strtolower(trim((string) $validated['owner_email']))
            : null;

        $owner = $this->resolveOnboardingOwnerForActivation($gym, $requestedOwnerUuid, $requestedOwnerEmail);
        if (! $owner) {
            return redirect()->back()
                ->with('error', 'Assign a gym owner first before starting onboarding.');
        }

        if ($owner->onboarding_completed_at !== null || in_array((string) $owner->account_status, [
            User::ACCOUNT_STATUS_ONBOARDING,
            User::ACCOUNT_STATUS_ACTIVE_TRIAL,
        ], true)) {
            return redirect()->back()
                ->with('success', 'Onboarding is already active for this gym owner.');
        }

        $gym->loadMissing('serverNode');
        $isRemoteHosted = $gym->serverNode && ! $gym->serverNode->is_admin_node;

        if ($isRemoteHosted) {
            $remotePayload = [];
            if (is_string($owner->uuid) && trim($owner->uuid) !== '') {
                $remotePayload['owner_uuid'] = trim($owner->uuid);
            } else {
                $ownerEmail = mb_strtolower(trim((string) $owner->email));
                if ($ownerEmail !== '') {
                    $remotePayload['owner_email'] = $ownerEmail;
                }
            }

            $ownerActions = app(AdminGymOwnerClusterService::class);
            $actingAdminId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;
            $queuedResult = null;

            // The node refuses onboarding for an owner it has not approved,
            // so an unapproved owner is approved there first.
            if ($owner->approved_at === null) {
                $approvePayload = $remotePayload;
                if ($actingAdminId !== null) {
                    $approvePayload['approved_by'] = $actingAdminId;
                }

                $approval = $ownerActions->performAction($gym, 'approve', $approvePayload);
                if (! ($approval['success'] ?? false)) {
                    return redirect()->back()
                        ->with('error', (string) ($approval['message'] ?? 'Could not approve the gym owner on the hosting node.'));
                }

                if (($approval['queued'] ?? false) === true) {
                    $queuedResult = $approval;
                } else {
                    $owner->approved_at = now();
                    $owner->approved_by = $actingAdminId ?? $owner->approved_by;
                    // The node switches the owner on when it approves them.
                    // An approved copy left switched off here reads as an
                    // account an admin deactivated.
                    $owner->is_active = true;
                    $owner->save();
                }
            }

            $result = $ownerActions->performAction($gym, 'activate_onboarding', $remotePayload);
            if (! ($result['success'] ?? false)) {
                return redirect()->back()
                    ->with('error', (string) ($result['message'] ?? 'Could not activate onboarding on the hosting node.'));
            }

            // Queued means the node has not applied it. The admin copy is
            // left as it is, so the owner is not shown as onboarding while
            // the node still refuses their sign-in.
            $queuedResult ??= ($result['queued'] ?? false) === true ? $result : null;
            if ($queuedResult !== null) {
                $message = (string) ($queuedResult['message'] ?? 'Owner action queued and will retry automatically.');
                $jobId = is_numeric($queuedResult['queued_job_id'] ?? null) ? (int) $queuedResult['queued_job_id'] : null;
                if ($jobId !== null) {
                    $message .= ' Queue job #'.$jobId.'.';
                }

                return redirect()->back()
                    ->with('warning', $message);
            }

            $gym->activate();

            // Keep admin-node owner snapshot in sync so onboarding UI reflects activation
            // immediately even when the source-of-truth owner lives on a client node.
            if ($owner->approved_at === null) {
                $owner->approved_at = now();
                $owner->approved_by = $actingAdminId ?? $owner->approved_by;
            }

            $owner->account_status = User::ACCOUNT_STATUS_ONBOARDING;
            $owner->is_active = true;
            $owner->save();

            return redirect()->back()
                ->with('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');
        }

        $gym->activate();

        // Admin-triggered activation is an explicit approval gate for legacy/manual records.
        if ($owner->approved_at === null) {
            $owner->approved_at = now();
            $owner->approved_by = is_numeric($request->user()?->id) ? (int) $request->user()->id : $owner->approved_by;
        }

        $owner->account_status = User::ACCOUNT_STATUS_ONBOARDING;
        $owner->is_active = true;
        $owner->save();

        return redirect()->back()
            ->with('success', 'Onboarding activated. The gym owner will now see the onboarding wizard on login.');
    }

    /**
     * Show the onboarding page for a gym.
     */
    public function onboarding(Request $request, Gym $gym): View
    {
        $this->authorizeAdmin($request);

        $owner = $this->resolveOnboardingOwner($gym);

        // Check if welcome email has been sent (stored in gym settings)
        $welcomeEmailSent = $gym->getSetting('onboarding.welcome_email_sent', false);

        // Load email logs for this gym
        $emailLogs = EmailLog::query()
            ->where('gym_id', $gym->id)
            ->orderBy('created_at', 'desc')
            ->limit(20)
            ->get();

        $welcomePreviewHtml = '';
        if ($owner) {
            $welcomePreviewHtml = view('emails.gym-owner-welcome', [
                'gym' => $gym,
                'owner' => $owner,
                'logoUrl' => $this->resolveOnboardingEmailLogoUrl($gym),
            ])->render();
        }

        return view('admin.gyms.onboarding', compact('gym', 'owner', 'welcomeEmailSent', 'emailLogs', 'welcomePreviewHtml'));
    }

    /**
     * Send welcome email to the gym owner.
     */
    public function sendWelcomeEmail(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'send_mode' => ['nullable', Rule::in(['live', 'test'])],
            'test_email' => ['nullable', 'email', 'max:255'],
        ]);

        $owner = $this->resolveOnboardingOwner($gym);

        if (! $owner) {
            return redirect()->back()
                ->with('error', 'No owner found for this gym. Please assign an owner first.');
        }

        $sendMode = (string) ($validated['send_mode'] ?? 'live');
        $isTestEmail = $sendMode === 'test';
        $targetEmail = $isTestEmail
            ? mb_strtolower(trim((string) ($validated['test_email'] ?? '')))
            : mb_strtolower(trim((string) $owner->email));

        if ($targetEmail === '') {
            return redirect()->back()
                ->with('error', 'Enter a valid test email address first.');
        }

        // Paid signups no longer wait on an approval step, so the only gate left
        // is that the owner has actually reached onboarding.
        if (! $isTestEmail && ! in_array((string) $owner->account_status, [
            User::ACCOUNT_STATUS_ONBOARDING,
            User::ACCOUNT_STATUS_ACTIVE_TRIAL,
            User::ACCOUNT_STATUS_ACTIVE,
        ], true)) {
            return redirect()->back()
                ->with('error', 'This owner has not started onboarding yet.');
        }

        $logoUrl = $this->resolveOnboardingEmailLogoUrl($gym);
        $subject = ($isTestEmail ? '[Test] ' : '').'Welcome to '.config('app.name', 'Gyms Software').' - your activation is live';

        // Create email log entry
        $emailLog = EmailLog::logPending(
            EmailLog::TYPE_GYM_WELCOME,
            $targetEmail,
            $subject,
            $gym->id,
            $owner->id,
            $owner->full_name,
            [
                'send_mode' => $sendMode,
                'is_test' => $isTestEmail,
                'owner_email' => $owner->email,
                'sent_by_admin_id' => (int) $request->user()->id,
            ]
        );

        try {
            Mail::to($targetEmail)->send(new GymOwnerWelcomeMail(
                gym: $gym,
                owner: $owner,
                logoUrl: $logoUrl,
                isTestEmail: $isTestEmail,
            ));

            // Mark email as sent
            $emailLog->markAsSent('200');

            if (! $isTestEmail) {
                // Mark welcome email as sent in gym settings
                $gym->setSetting('onboarding.welcome_email_sent', true);
                $gym->setSetting('onboarding.welcome_email_sent_at', now()->toIso8601String());
                $gym->setSetting('onboarding.welcome_email_sent_by_admin_id', (int) $request->user()->id);
            }

            return redirect()->back()
                ->with('success', $isTestEmail
                    ? 'Test welcome email sent to '.$targetEmail.'.'
                    : 'Welcome email sent successfully to '.$targetEmail.'.');
        } catch (\Throwable $e) {
            // Log the failure
            $emailLog->markAsFailed($e->getMessage(), '500');

            return redirect()->back()
                ->with('error', 'Failed to send welcome email: '.$e->getMessage());
        }
    }

    /**
     * Send signup form link to the gym owner.
     */
    public function sendSignupForm(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $owner = $this->resolveOnboardingOwner($gym);

        if (! $owner) {
            return redirect()->back()
                ->with('error', 'No owner found for this gym. Please assign an owner first.');
        }

        // Generate the signup form URL
        $signupFormUrl = route('settings.gym');

        $automationKey = EmailLog::TYPE_SIGNUP_FORM;

        $setting = ReachAutomationSetting::query()
            ->withoutGlobalScope('gym')
            ->whereNull('gym_id')
            ->where('automation_key', $automationKey)
            ->first();

        if ($setting && ! $setting->enabled) {
            return redirect()->back()
                ->with('info', 'Signup form automation is currently disabled in Admin -> Reach -> Automations.');
        }

        $defaultSubject = 'Action required: complete your '.($gym->name ?: 'gym').' setup';
        $gymLogoUrl = $this->resolveOnboardingEmailLogoUrl($gym);

        $template = null;
        if ($setting?->reach_email_template_id) {
            $template = ReachEmailTemplate::query()
                ->withoutGlobalScope('gym')
                ->whereNull('gym_id')
                ->where('id', $setting->reach_email_template_id)
                ->first();
        }

        $trialEndDate = '';
        $trialEndLine = '';
        if ($gym->trial_ends_at) {
            try {
                $trialEndDate = $gym->trial_ends_at->format('F j, Y');
            } catch (\Throwable) {
                $trialEndDate = (string) $gym->trial_ends_at;
            }
        }

        if (trim($trialEndDate) !== '') {
            $trialEndLine = 'Trial ends: '.$trialEndDate;
        }

        $tokens = [
            'owner_first_name' => (string) ($owner->first_name ?? 'there'),
            'owner_full_name' => (string) ($owner->full_name ?? $owner->name ?? ''),
            'gym_name' => (string) ($gym->name ?? 'Gym'),
            'platform_name' => (string) config('app.name', 'Gyms Software'),
            'trial_end_date' => $trialEndDate,
            'trial_end_line' => $trialEndLine,
            'year' => (string) now()->year,
            'action_url' => rtrim((string) config('app.url'), '/').'/admin',
            'signup_form_url' => (string) $signupFormUrl,
            'gym_logo_url' => $gymLogoUrl,
        ];

        $subject = $defaultSubject;
        $htmlContent = null;

        if ($template) {
            $subject = ReachEmailPersonalization::renderSubject(
                subject: $template->subject,
                tokens: $tokens,
                fallback: $defaultSubject,
                default: $defaultSubject,
            );
            $htmlContent = ReachEmailPersonalization::renderHtml((string) ($template->html ?? ''), $tokens);

            if (trim($htmlContent) === '') {
                return redirect()->back()->with('error', 'Selected template has no HTML content.');
            }
        }

        // Create email log entry
        $emailLog = EmailLog::logPending(
            $automationKey,
            $owner->email,
            $subject,
            $gym->id,
            $owner->id,
            $owner->full_name,
            [
                'automation_key' => $automationKey,
                'template_uuid' => $template?->uuid,
                'signup_form_url' => $signupFormUrl,
            ]
        );

        try {
            if ($template) {
                // From the platform, like GymSignupFormNotification below,
                // not from the owner's own gym mailbox.
                Mail::to($owner->email)->send((new ReachCampaignMail($subject, $htmlContent))
                    ->with(\App\Services\GymMailSenderResolver::FORCE_PLATFORM_DATA_KEY, true));
            } else {
                // Send immediately so MessageSent can merge this with the pending log entry.
                $owner->notifyNow(new GymSignupFormNotification($gym, $signupFormUrl));
            }

            // Mark email as sent
            $emailLog->markAsSent('200');

            // Mark signup form as sent in gym settings
            $gym->setSetting('onboarding.signup_form_sent', true);
            $gym->setSetting('onboarding.signup_form_sent_at', now()->toIso8601String());

            return redirect()->back()
                ->with('success', 'Signup form link sent successfully to '.$owner->email);
        } catch (\Throwable $e) {
            // Log the failure
            $emailLog->markAsFailed($e->getMessage(), '500');

            return redirect()->back()
                ->with('error', 'Failed to send signup form email: '.$e->getMessage());
        }
    }

    private function resolveOnboardingOwner(Gym $gym): ?User
    {
        return User::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner')
            ->orderByRaw(
                'CASE
                    WHEN approved_at IS NOT NULL
                        AND onboarding_completed_at IS NULL
                        AND (account_status IS NULL OR account_status = \'\' OR account_status NOT IN (?, ?))
                        THEN 0
                    WHEN approved_at IS NOT NULL AND account_status = ? THEN 1
                    WHEN approved_at IS NOT NULL AND account_status = ? THEN 2
                    WHEN approved_at IS NOT NULL THEN 3
                    ELSE 4
                END',
                [
                    User::ACCOUNT_STATUS_ONBOARDING,
                    User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                    User::ACCOUNT_STATUS_ONBOARDING,
                    User::ACCOUNT_STATUS_ACTIVE_TRIAL,
                ]
            )
            ->orderByDesc('approved_at')
            ->orderByDesc('created_at')
            ->first();
    }

    private function resolveOnboardingOwnerForActivation(
        Gym $gym,
        ?string $ownerUuid = null,
        ?string $ownerEmail = null,
    ): ?User {
        $query = User::query()
            ->withoutGlobalScopes()
            ->whereNull('deleted_at')
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner');

        if (is_string($ownerUuid) && trim($ownerUuid) !== '') {
            return (clone $query)->where('uuid', trim($ownerUuid))->first();
        }

        if (is_string($ownerEmail) && trim($ownerEmail) !== '') {
            return (clone $query)->where('email', mb_strtolower(trim($ownerEmail)))->first();
        }

        return $this->resolveOnboardingOwner($gym);
    }

    /**
     * Show the form for creating a new gym.
     */
    public function create(Request $request): View
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $serverNodes = ServerNode::active()
            ->where('is_admin_node', false)
            ->get();
        $subdomainBaseDomain = app(CloudflareSaasService::class)->baseDomain();
        $packageAddonConfig = app(PackageAddonConfigService::class);

        $packages = GymPackage::query()
            ->active()
            ->orderBy('display_order')
            ->orderBy('name')
            ->get()
            ->map(fn (GymPackage $package): array => [
                'id' => (int) $package->id,
                'code' => (string) $package->code,
                'name' => (string) $package->name,
                'description' => (string) ($package->description ?? ''),
                'currency' => (string) ($package->currency ?? 'GBP'),
                'price' => (float) $package->price,
                'billingPeriod' => (string) ($package->billing_period ?? 'monthly'),
                'isPublic' => (bool) $package->is_public,
                'maxMembers' => $package->limit('max_members'),
                'maxTrainers' => $package->limit('max_trainers'),
                'includesClasses' => $package->hasFeature('classes_enabled'),
                'includesPos' => $packageAddonConfig->packageIncludesPos($package),
            ])
            ->values()
            ->all();

        $adminGymCreatePayload = [
            'routes' => [
                'index' => route('admin.gyms.index', absolute: false),
                'store' => route('admin.gyms.store', absolute: false),
                'packages' => route('admin.packages.index', absolute: false),
            ],
            'subdomainBaseDomain' => (string) $subdomainBaseDomain,
            'packages' => $packages,
            'defaultPackageCode' => 'trial',
            'hasDefaultPackage' => GymPackage::query()->where('code', 'trial')->exists(),
            'trialEndsAt' => now()->addMonthNoOverflow()->toDateString(),
            'isAdminNode' => config('cluster.node_role') === 'admin',
            'serverNodes' => $serverNodes->map(fn (ServerNode $node): array => [
                'id' => (int) $node->id,
                'name' => (string) $node->name,
                'region' => (string) ($node->region ?? ''),
                'currentTenantCount' => (int) $node->current_tenant_count,
                'maxTenants' => $node->max_tenants !== null ? (int) $node->max_tenants : null,
            ])->values()->all(),
            'countries' => [
                ['value' => 'GB', 'label' => 'United Kingdom'],
                ['value' => 'US', 'label' => 'United States'],
                ['value' => 'IE', 'label' => 'Ireland'],
            ],
        ];

        return view('admin.gyms.create', compact('adminGymCreatePayload'));
    }

    /**
     * Resolve the logo URL/token used in onboarding emails.
     *
     * Uses a data URI when the gym has a local private logo so email clients can
     * render it without requiring an authenticated request.
     */
    protected function resolveOnboardingEmailLogoUrl(Gym $gym): string
    {
        $defaultLogoUrl = rtrim((string) config('app.url'), '/').'/images/logo-black.png';

        $logoPath = is_string($gym->logo_path ?? null) ? ltrim((string) $gym->logo_path, '/') : '';
        if ($logoPath === '') {
            return $defaultLogoUrl;
        }

        try {
            $disk = Storage::disk('local');
            if (! $disk->exists($logoPath)) {
                return $defaultLogoUrl;
            }

            $binary = $disk->get($logoPath);
            if (! is_string($binary) || $binary === '') {
                return $defaultLogoUrl;
            }

            $ext = strtolower((string) pathinfo($logoPath, PATHINFO_EXTENSION));
            $mime = match ($ext) {
                'png' => 'image/png',
                'webp' => 'image/webp',
                'gif' => 'image/gif',
                default => 'image/jpeg',
            };

            return 'data:'.$mime.';base64,'.base64_encode($binary);
        } catch (\Throwable) {
            return $defaultLogoUrl;
        }
    }

    /**
     * Store a newly created gym.
     */
    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $validated = $request->validate([
            'name' => 'required|string|max:255',
            'subdomain' => [
                'nullable',
                'string',
                'max:63',
                'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/',
                Rule::unique('gyms', 'subdomain'),
            ],
            'custom_domain' => [
                'nullable',
                'string',
                'max:253',
                'regex:/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/',
                Rule::unique('gyms', 'custom_domain'),
            ],
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'county' => 'nullable|string|max:100',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:2',
            'owner_name' => 'required|string|max:255',
            'owner_email' => ['required', 'email', Rule::unique('users', 'email')->whereNull('deleted_at')],
            'owner_password' => 'required|string|min:8',
            'transactional_consent' => ['accepted'],
            'marketing_consent' => ['nullable', 'boolean'],
            'server_node_id' => 'nullable|integer|exists:server_nodes,id',
            'member_import_enabled' => 'nullable|boolean',
            'gym_package_id' => 'nullable|integer|exists:gym_packages,id',
        ]);

        $resolvedServerNodeId = isset($validated['server_node_id']) && is_numeric($validated['server_node_id'])
            ? (int) $validated['server_node_id']
            : null;

        if ($resolvedServerNodeId !== null) {
            $selectedNode = ServerNode::find($resolvedServerNodeId);
            if (! $selectedNode || (bool) $selectedNode->is_admin_node) {
                // Admin hosting is represented as server_node_id = null.
                $resolvedServerNodeId = null;
            }
        }

        if ($resolvedServerNodeId === null) {
            $defaultNode = ServerNode::findBestDefaultForTenant((string) ($validated['country'] ?? ''));
            $resolvedServerNodeId = $defaultNode?->id;
        }

        $requestedSubdomain = trim((string) ($validated['subdomain'] ?? ''));
        $resolvedSubdomain = $requestedSubdomain !== ''
            ? $this->ensureUniqueSubdomain($requestedSubdomain)
            : $this->generateDefaultSubdomain((string) $validated['name']);
        // "bio-" names are where fingerprint tunnels answer. Checked here so
        // a subdomain built from the gym's name is covered as well.
        if (PlatformSubdomains::isTunnelName($resolvedSubdomain)) {
            throw ValidationException::withMessages([
                'subdomain' => 'Subdomains that start with bio- are kept for biometric tunnels. Enter a different subdomain for this gym.',
            ]);
        }
        $requestedCustomDomain = trim((string) ($validated['custom_domain'] ?? ''));
        $resolvedCustomDomain = $requestedCustomDomain === ''
            ? null
            : $this->normalizeCustomDomain($requestedCustomDomain);

        $resolvedPackageId = null;
        if (isset($validated['gym_package_id']) && is_numeric($validated['gym_package_id'])) {
            $resolvedPackageId = GymPackage::query()
                ->active()
                ->whereKey((int) $validated['gym_package_id'])
                ->value('id');
        }

        if ($resolvedPackageId === null) {
            $trialPackageId = GymPackage::query()
                ->where('code', 'trial')
                ->value('id');
            $resolvedPackageId = is_numeric($trialPackageId) ? (int) $trialPackageId : null;
        }

        // Create the gym
        $gym = Gym::create([
            'name' => $validated['name'],
            'subdomain' => $resolvedSubdomain,
            'cloudflare_hostname_id' => null,
            'custom_domain' => $resolvedCustomDomain,
            'custom_domain_hostname_id' => null,
            'email' => $validated['email'] ?? null,
            'phone' => $validated['phone'] ?? null,
            'address_line_1' => $validated['address_line_1'] ?? null,
            'address_line_2' => $validated['address_line_2'] ?? null,
            'city' => $validated['city'] ?? null,
            'county' => $validated['county'] ?? null,
            'postcode' => $validated['postcode'] ?? null,
            'country' => $validated['country'] ?? 'GB',
            'gym_package_id' => $resolvedPackageId,
            'subscription_status' => 'trial',
            'trial_ends_at' => now()->addMonthNoOverflow(),
            'is_active' => true,
            'server_node_id' => $resolvedServerNodeId,
            'pending_server_node_id' => null,
            'settings' => [
                'features' => [
                    'member_import_enabled' => $request->boolean('member_import_enabled'),
                ],
                // No class or PT booking switches: nothing read them. Classes
                // come with the package or the Classes add-on.
            ],
        ]);

        // Create the owner user
        $owner = User::create([
            'gym_id' => $gym->id,
            'name' => $validated['owner_name'],
            'email' => $validated['owner_email'],
            'password' => bcrypt($validated['owner_password']),
            'role' => 'gym_owner',
            'is_active' => true,
            'email_verified_at' => now(),
            'notification_preferences' => EmailConsent::mergePreferences(
                existing: [],
                transactional: true,
                marketing: $request->boolean('marketing_consent'),
                source: 'admin_gym_create'
            ),
        ]);

        $mailcastSetup = app(ReachMailcastSetupService::class)
            ->provisionForGym($gym, (int) $owner->id);
        $mailcastWarnings = array_values(array_filter((array) ($mailcastSetup['warnings'] ?? [])));

        $tunnelWarning = $this->syncBiometricTunnelForCreatedGym($gym);

        // Provisioning handles remote replication and Cloudflare hostname sync.
        $targetNode = $gym->server_node_id ? ServerNode::find($gym->server_node_id) : null;
        $result = app(TenantProvisioningService::class)->provision($gym, $targetNode);
        if (! ($result['success'] ?? false)) {
            $warnings = array_values(array_filter([
                'Gym created but provisioning was only partially successful: '.($result['message'] ?? 'unknown'),
                $tunnelWarning,
                ...$mailcastWarnings,
            ]));

            if ($request->expectsJson()) {
                $request->session()->flash('warning', implode(' ', $warnings));

                return response()->json([
                    'success' => true,
                    'message' => 'Gym created.',
                    'warning' => implode(' ', $warnings),
                    'redirectUrl' => route('admin.gyms.show', $gym, absolute: false),
                ]);
            }

            return redirect()->route('admin.gyms.show', $gym)
                ->with('warning', implode(' ', $warnings));
        }

        $warnings = array_values(array_filter([
            $result['warning'] ?? null,
            $tunnelWarning,
            ...$mailcastWarnings,
        ]));

        if ($request->expectsJson()) {
            $request->session()->flash('success', 'Gym created successfully.');
            if ($warnings !== []) {
                $request->session()->flash('warning', implode(' ', $warnings));
            }

            return response()->json([
                'success' => true,
                'message' => 'Gym created successfully.',
                'warning' => $warnings !== [] ? implode(' ', $warnings) : null,
                'redirectUrl' => route('admin.gyms.index', absolute: false),
            ]);
        }

        $redirect = redirect()->route('admin.gyms.index')
            ->with('success', 'Gym created successfully.');

        if ($warnings !== []) {
            $redirect->with('warning', implode(' ', $warnings));
        }

        return $redirect;
    }

    /**
     * Display the specified gym.
     */
    public function show(Request $request, Gym $gym): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $gym->load(['users' => fn ($q) => $q->limit(10), 'memberships' => fn ($q) => $q->where('status', 'active')->limit(10), 'serverNode']);
        $gym->loadCount(['users', 'memberships' => fn ($q) => $q->where('status', 'active')]);

        $stats = [
            'total_members' => $gym->users_count,
            'active_memberships' => $gym->memberships_count,
            'total_staff' => $gym->users()->whereIn('role', ['gym_owner', 'gym_trainer'])->count(),
            'total_classes' => $gym->gymClasses()->count(),
        ];
        $owner = $gym->owners()->first();
        $ownerProfile = null;
        $ownerSource = null;
        $ownerFetchError = null;

        if ($owner) {
            $ownerSource = 'local';
            $ownerProfile = $this->serializeGymOwnerProfileForView($owner, $gym);
        } elseif (config('cluster.node_role') === 'admin' && $gym->serverNode && ! $gym->serverNode->is_admin_node) {
            $ownerSource = 'remote';
            $remoteOwner = app(AdminGymOwnerClusterService::class)->fetchOwnerProfile($gym);
            if ((bool) ($remoteOwner['success'] ?? false) && is_array($remoteOwner['owner'] ?? null)) {
                /** @var array<string,mixed> $profile */
                $profile = $remoteOwner['owner'];
                $ownerProfile = $profile;
            } else {
                $ownerFetchError = (string) ($remoteOwner['message'] ?? 'Unable to load owner profile from hosting node.');
            }
        }

        // For gyms hosted on remote client nodes, overlay stats from heartbeat data.
        // If heartbeat data is unavailable, fall back to a live API call.
        $remoteStats = null;
        if ($gym->serverNode && ! $gym->serverNode->is_admin_node && $gym->uuid) {
            $remoteStats = $gym->serverNode->getGymStatsByUuid($gym->uuid);

            if (! $remoteStats) {
                try {
                    $response = app(ServerConnector::class)
                        ->toNode($gym->serverNode)
                        ->timeout(10)
                        ->post('/api/internal/gym-stats', ['gym_uuids' => [$gym->uuid]]);

                    if ($response->successful() && $response->json('success')) {
                        $remoteStats = $response->json('gym_stats.'.$gym->uuid);
                    }
                } catch (\Throwable $e) {
                    // Silently ignore; stats will show local (possibly zero) counts.
                }
            }

            if ($remoteStats) {
                // Prefer total user count; fall back to member_count for older heartbeat data.
                $stats['total_members'] = $remoteStats['user_count'] ?? $remoteStats['total_users'] ?? $remoteStats['member_count'] ?? $stats['total_members'];
                $stats['active_memberships'] = $remoteStats['active_membership_count'] ?? $stats['active_memberships'];
                $stats['total_staff'] = $remoteStats['staff_count'] ?? $stats['total_staff'];
            }
        }

        $serverNodes = null;
        if (config('cluster.node_role') === 'admin') {
            // Move targets: every active client node, and the admin node itself
            // for a gym hosted on a client node. A gym the admin node serves
            // (server_node_id null) can only go to a client node.
            $serverNodes = ServerNode::active()
                ->where('is_admin_node', false)
                ->get();
            if (! TenantMigrationService::gymHostedOnAdminNode($gym)) {
                $serverNodes = ServerNode::active()
                    ->where('is_admin_node', true)
                    ->get()
                    ->concat($serverNodes);
            }
        }
        $subdomainBaseDomain = app(CloudflareSaasService::class)->baseDomain();
        $customDomainSetup = $this->buildCustomDomainSetup($gym);
        $goCardlessWhitelistReminder = $this->buildGoCardlessWhitelistReminder($gym);

        // Load migration history for display.
        $migrations = TenantMigration::where('gym_id', $gym->id)
            ->with(['fromNode', 'toNode'])
            ->orderByDesc('created_at')
            ->limit(10)
            ->get();

        $adminGymViewPayload = $this->buildAdminGymViewPayload(
            $gym,
            $stats,
            $serverNodes,
            $remoteStats,
            $migrations,
            $ownerProfile,
            $ownerSource,
            $ownerFetchError,
            $subdomainBaseDomain,
            $customDomainSetup,
            $goCardlessWhitelistReminder,
        );

        if ($request->expectsJson()) {
            return response()->json($adminGymViewPayload);
        }

        return view('admin.gyms.show', compact('adminGymViewPayload'));
    }

    /**
     * Show the form for editing the specified gym.
     */
    public function edit(Request $request, Gym $gym): View|JsonResponse
    {
        $this->authorizeAdmin($request);

        $allGyms = Gym::query()->orderBy('name')->get();
        $packages = GymPackage::query()->orderBy('display_order')->orderBy('name')->get();
        $subdomainBaseDomain = app(CloudflareSaasService::class)->baseDomain();
        $customDomainSetup = $this->buildCustomDomainSetup($gym);
        $baseDomain = trim(mb_strtolower((string) $subdomainBaseDomain), '.');
        $linkedGymIds = $gym->gymNetwork
            ? $gym->gymNetwork->gyms()->pluck('id')->all()
            : [$gym->id];

        $networkPackageId = $gym->gymNetwork?->gym_package_id;
        $sourceNodeUrlHost = null;
        $gymPublicHostname = null;
        $sourceNodeHostnameConflict = false;
        $hostingNodeUrl = null;
        $hostingNodeLabel = 'Admin (local)';

        $gymSubdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')));
        if ($gymSubdomain !== '' && $baseDomain !== '') {
            $gymPublicHostname = $gymSubdomain.'.'.$baseDomain;
        }

        $sourceNode = $gym->serverNode;
        if ($sourceNode && ! $sourceNode->is_admin_node) {
            $hostingNodeLabel = (string) $sourceNode->name;
            $hostingNodeUrl = rtrim((string) $sourceNode->url, '/');
            $candidate = trim(mb_strtolower((string) ($sourceNode->url ?? '')));
            if ($candidate !== '') {
                $host = parse_url($candidate, PHP_URL_HOST);
                if (! is_string($host) || trim($host) === '') {
                    $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
                    $candidate = trim($candidate, '/');
                    if (str_contains($candidate, '/')) {
                        $candidate = explode('/', $candidate, 2)[0];
                    }
                    if (str_contains($candidate, ':')) {
                        $candidate = explode(':', $candidate, 2)[0];
                    }
                    $host = $candidate;
                }

                $sourceNodeUrlHost = trim(mb_strtolower((string) $host), '.');
            }
        }

        if ($gymPublicHostname !== null && $sourceNodeUrlHost !== null) {
            $sourceNodeHostnameConflict = $gymPublicHostname === $sourceNodeUrlHost;
        }

        $biometricTunnel = is_array(data_get($gym->settings, 'biometric.tunnel'))
            ? data_get($gym->settings, 'biometric.tunnel')
            : [];
        $biometricTunnelExists = filled(data_get($biometricTunnel, 'tunnel_id'))
            && filled(data_get($biometricTunnel, 'hostname'));
        $adminGymEditPayload = $this->buildAdminGymEditPayload(
            $request,
            $gym,
            $allGyms,
            $packages,
            $linkedGymIds,
            $networkPackageId,
            $subdomainBaseDomain,
            $customDomainSetup,
            $gymPublicHostname,
            $sourceNodeUrlHost,
            $sourceNodeHostnameConflict,
            $hostingNodeUrl,
            $hostingNodeLabel,
            $biometricTunnel,
            $biometricTunnelExists
        );

        if ($request->expectsJson()) {
            return response()->json($adminGymEditPayload);
        }

        return view('admin.gyms.edit', compact('adminGymEditPayload'));
    }

    public function skipBilling(
        Request $request,
        Gym $gym,
        SkipBillingService $skipBilling
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        if (! $skipBilling->skip($gym, $request->user())) {
            $subscriptionId = trim((string) $gym->stripe_subscription_id);

            // The id may belong to a subscription that already ended or never
            // started, so the message does not claim the gym is paying.
            return redirect()
                ->route('admin.gyms.edit', $gym)
                ->with('error', "This gym is linked to Stripe subscription {$subscriptionId}, so skipping billing would not stop Stripe charging it. "
                    .'Cancel the subscription in Stripe, then skip billing. Stripe then removes the gym\'s package, so assign the package again after the skip. '
                    ."If Stripe shows the subscription already ended, clear the link with php artisan billing:reset-stale-stripe-links --gym={$gym->id} instead of cancelling.");
        }

        $syncWarning = $this->syncGymToHostingNodeIfNeeded($gym->fresh());
        $ownerWarning = $this->markRemoteOwnersLiveForSkippedBilling($gym);

        $redirect = redirect()
            ->route('admin.gyms.edit', $gym)
            ->with('success', 'Billing skipped. The gym is live and the owner can sign in.');

        $warnings = array_values(array_filter([$syncWarning, $ownerWarning]));
        if ($warnings !== []) {
            $redirect->with('warning', implode(' ', $warnings));
        }

        return $redirect;
    }

    /**
     * The owner of a gym on a client node signs in on that node, and the gym
     * sync does not carry owner records. Without this the owner there was
     * still waiting for checkout and was sent to pay for a package.
     */
    private function markRemoteOwnersLiveForSkippedBilling(Gym $gym): ?string
    {
        $owners = app(AdminGymOwnerClusterService::class);
        if (! $owners->isRemoteHostedGym($gym)) {
            return null;
        }

        $nodeName = (string) ($gym->serverNode?->name ?? 'the hosting server');
        $result = $owners->performAction($gym, 'skip_billing');

        if (! ($result['success'] ?? false)) {
            $reason = trim((string) ($result['message'] ?? ''));

            return "The owner's account on {$nodeName} was not updated, so they may still be asked to pay when they sign in there."
                .($reason !== '' ? " {$nodeName} said: {$reason}" : '');
        }

        // Any failed answer is queued, not only an unreachable node: a node
        // that turned the change down says so here rather than "unreachable".
        if (($result['queued'] ?? false) === true) {
            $job = is_numeric($result['queued_job_id'] ?? null)
                ? ClusterSyncJob::query()->find((int) $result['queued_job_id'])
                : null;
            $status = (int) ($job?->last_http_status ?? 0);
            $reason = trim(mb_substr((string) ($job?->last_error ?? ''), 0, 200));

            if ($status >= 400 && $status < 500) {
                return "{$nodeName} did not accept the change to the owner's account ({$status}"
                    .($reason !== '' ? ": {$reason}" : '')
                    .'), so they may still be asked to pay when they sign in there. It is tried again automatically.';
            }

            return "{$nodeName} did not take the change to the owner's account yet, so they may still be asked to pay when they sign in there. It is tried again automatically.";
        }

        return null;
    }

    /**
     * Stopping a skip is a billing decision only: the gym stays live and its
     * owners keep access, so nobody is locked out by the change.
     */
    public function stopSkipBilling(
        Request $request,
        Gym $gym,
        SkipBillingService $skipBilling
    ): RedirectResponse {
        $this->authorizeAdmin($request);

        if (! $skipBilling->stop($gym, $request->user())) {
            return redirect()
                ->route('admin.gyms.edit', $gym)
                ->with('info', 'Billing is not being skipped for this gym.');
        }

        $syncWarning = $this->syncGymToHostingNodeIfNeeded($gym->fresh());

        $redirect = redirect()
            ->route('admin.gyms.edit', $gym)
            ->with('success', $gym->hasPlatformStripeSubscription()
                ? 'Billing skip stopped. Stripe already bills this gym, so its subscription is unchanged.'
                : 'Billing skip stopped. The gym stays live and its subscription is now inactive.');

        if ($syncWarning !== null) {
            $redirect->with('warning', $syncWarning);
        }

        return $redirect;
    }

    /**
     * Provision (or refresh) a biometric Cloudflared tunnel for an existing gym.
     */
    public function createBiometricTunnel(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $result = app(CloudflareTunnelService::class)->provisionGymBiometricTunnel($gym);
        if (! ($result['success'] ?? false)) {
            return redirect()->route('admin.gyms.edit', $gym)
                ->with('error', 'Biometric tunnel provisioning failed: '.(string) ($result['message'] ?? 'unknown error'));
        }

        $warning = $this->syncGymToHostingNodeIfNeeded($gym->fresh());

        $redirect = redirect()->route('admin.gyms.edit', $gym->fresh())
            ->with('success', 'Biometric Cloudflared tunnel configured successfully.');

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    /**
     * Issue a new per-gym engine API key. The platform sends it as the bearer token to the
     * gym's fingerprint engine, so the kiosk service must be updated with the same value.
     */
    public function regenerateBiometricEngineKey(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        // Replacing a key breaks the kiosk until it is updated, so the admin has to
        // type DESTROY in the dialog and the word must arrive with the post. Surrounding
        // whitespace is forgiven (the dialog does the same); case is not.
        if ($this->biometricEngineApiKey($gym) !== '' && trim((string) $request->input('confirmation', '')) !== 'DESTROY') {
            return redirect()->route('admin.gyms.edit', $gym)
                ->with('error', 'Type DESTROY to replace the existing engine API key. Nothing was changed.');
        }

        $settings = is_array($gym->settings) ? $gym->settings : [];
        $newKey = Str::random(48);

        data_set($settings, 'biometric.api_key', $newKey);
        if (is_array(data_get($settings, 'biometric.tunnel'))) {
            data_set($settings, 'biometric.tunnel.fingerprint_engine_api_key', $newKey);
        }

        $gym->forceFill(['settings' => $settings])->save();

        $warning = $this->syncGymToHostingNodeIfNeeded($gym->fresh());

        $redirect = redirect()->route('admin.gyms.edit', $gym->fresh())
            ->with('success', 'New engine API key generated. Update the kiosk service on the gym PC with it.');

        if ($warning !== null) {
            $redirect->with('warning', $warning);
        }

        return $redirect;
    }

    /**
     * The key the platform uses to call this gym's fingerprint engine. Older tunnels
     * only stored it on the tunnel record, so fall back to that copy.
     */
    private function biometricEngineApiKey(Gym $gym): string
    {
        $apiKey = trim((string) data_get($gym->settings, 'biometric.api_key', ''));
        if ($apiKey !== '') {
            return $apiKey;
        }

        return trim((string) data_get($gym->settings, 'biometric.tunnel.fingerprint_engine_api_key', ''));
    }

    /**
     * Delete a biometric Cloudflared tunnel for an existing gym and clear biometric settings.
     */
    public function deleteBiometricTunnel(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $result = app(CloudflareTunnelService::class)->deleteGymBiometricTunnel($gym);
        if (! ($result['success'] ?? false)) {
            return redirect()->route('admin.gyms.edit', $gym)
                ->with('error', 'Biometric tunnel deletion failed: '.(string) ($result['message'] ?? 'unknown error'));
        }

        $freshGym = $gym->fresh();
        $syncWarning = $this->syncGymToHostingNodeIfNeeded($freshGym, true);
        $serviceWarning = trim((string) ($result['warning'] ?? ''));

        $warnings = [];
        if ($serviceWarning !== '') {
            $warnings[] = 'Tunnel cleanup warning: '.$serviceWarning;
        }
        if ($syncWarning !== null) {
            $warnings[] = $syncWarning;
        }

        $redirect = redirect()->route('admin.gyms.edit', $freshGym)
            ->with('success', 'Biometric tunnel deleted and biometric settings were cleared for this gym.');

        if ($warnings !== []) {
            $redirect->with('warning', implode(' ', $warnings));
        }

        return $redirect;
    }

    public function provisionMailcowReplyInbox(
        Request $request,
        Gym $gym,
        MailcowProvisioningService $mailcowProvisioning,
    ): RedirectResponse {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $domain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        if ($domain === null) {
            return redirect()->route('admin.gyms.edit', $gym)
                ->with('error', 'Set a BYOD custom domain before provisioning the Mailcow reply inbox.');
        }

        $validated = $request->validate([
            'mailcow_reply_address' => ['nullable', 'string', 'max:254'],
        ]);
        $replyLocalPart = $this->mailcowReplyLocalPartFromInput(
            $validated['mailcow_reply_address'] ?? null,
            $domain
        );

        $result = $mailcowProvisioning->provisionTenantDomain($gym, $replyLocalPart);
        $freshGym = $gym->fresh();
        $syncWarning = $freshGym instanceof Gym ? $this->syncGymToHostingNodeIfNeeded($freshGym) : null;

        $status = (string) ($result['status'] ?? '');
        $message = trim((string) ($result['message'] ?? ''));
        if ($status !== 'provisioned') {
            return redirect()->route('admin.gyms.edit', $freshGym ?? $gym)
                ->with('error', $message !== ''
                    ? 'Mailcow reply inbox provisioning did not complete: '.$message
                    : 'Mailcow reply inbox provisioning did not complete.');
        }

        $redirect = redirect()->route('admin.gyms.edit', $freshGym ?? $gym)
            ->with('success', 'Mailcow reply inbox provisioned for '.$gym->custom_domain.'.');

        if ($syncWarning !== null) {
            $redirect->with('warning', $syncWarning);
        }

        return $redirect;
    }

    private function mailcowReplyLocalPartFromInput(mixed $value, string $domain): ?string
    {
        $replyAddress = mb_strtolower(trim((string) $value));
        if ($replyAddress === '') {
            return null;
        }

        $localPart = $replyAddress;
        if (str_contains($replyAddress, '@')) {
            [$localPart, $replyDomain] = explode('@', $replyAddress, 2);
            $replyDomain = $this->normalizeCustomDomain($replyDomain);

            if ($replyDomain !== $domain) {
                throw ValidationException::withMessages([
                    'mailcow_reply_address' => 'The Mailcow reply address must use '.$domain.'.',
                ]);
            }
        }

        $localPart = mb_strtolower(trim($localPart));
        if (! preg_match('/^[a-z0-9]{1,60}$/', $localPart)) {
            throw ValidationException::withMessages([
                'mailcow_reply_address' => 'Use only letters and numbers before @'.$domain.'.',
            ]);
        }

        return $localPart;
    }

    /**
     * Update the specified gym.
     */
    public function update(Request $request, Gym $gym): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'subdomain' => [
                'nullable',
                'string',
                'max:63',
                'regex:/^[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/',
                Rule::unique('gyms', 'subdomain')->ignore($gym->id),
                // "bio-" names are where fingerprint tunnels answer. The name
                // the gym already has is still accepted, so an older gym with
                // such a name can be edited.
                function (string $attribute, mixed $value, \Closure $fail) use ($gym): void {
                    if (! is_string($value)) {
                        return; // the 'string' rule has already refused it
                    }

                    $requested = mb_strtolower(trim($value));
                    if ($requested !== mb_strtolower(trim((string) $gym->subdomain)) && PlatformSubdomains::isTunnelName($requested)) {
                        $fail('Subdomains that start with bio- are kept for biometric tunnels. Enter a different subdomain for this gym.');
                    }
                },
            ],
            'custom_domain' => [
                'nullable',
                'string',
                'max:253',
                'regex:/^(?=.{1,253}$)(?:[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?\.)+[A-Za-z0-9](?:[A-Za-z0-9-]{0,61}[A-Za-z0-9])?$/',
                Rule::unique('gyms', 'custom_domain')->ignore($gym->id),
            ],
            'name' => 'required|string|max:255',
            'email' => 'nullable|email|max:255',
            'support_email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'website' => 'nullable|url|max:255',
            'description' => 'nullable|string',
            'address_line_1' => 'nullable|string|max:255',
            'address_line_2' => 'nullable|string|max:255',
            'city' => 'nullable|string|max:100',
            'county' => 'nullable|string|max:100',
            'postcode' => 'nullable|string|max:20',
            'country' => 'nullable|string|max:2',
            // Only real time zones and real currency codes, the same lists the
            // owner's own settings accept. Any string used to be stored, so a
            // typo such as "Mars/Olympus" or "ZZZ" reached the gym's pages and
            // price formatting. The value the gym already has is still
            // accepted, so an older odd value does not block other edits.
            'timezone' => array_values(array_filter([
                'required',
                'string',
                'max:64',
                $request->input('timezone') === $gym->timezone ? null : 'timezone:all_with_bc',
            ])),
            'currency' => [
                'required',
                'string',
                'size:3',
                Rule::in(array_values(array_unique(array_filter([
                    ...GymGeneralOptions::currencyCodes(),
                    (string) $gym->currency,
                ])))),
            ],
            'subscription_status' => ['required', 'string', Rule::in($this->editableSubscriptionStatuses($gym))],
            'trial_ends_at' => 'nullable|date',
            'is_active' => 'nullable|boolean',
            'tenant_database' => 'nullable|string|max:64',

            // Package assignment
            'gym_package_id' => 'nullable|integer|exists:gym_packages,id',
            'gym_network_package_id' => 'nullable|integer|exists:gym_packages,id',

            // Linked gyms / network config
            'linked_gym_ids' => 'array',
            'linked_gym_ids.*' => 'integer|exists:gyms,id',
            'share_dataset' => 'nullable|boolean',
            'member_import_enabled' => 'nullable|boolean',
        ]);

        // Setting "Cancelled" here only changes the stored status. A Stripe
        // subscription would keep charging the gym while its staff are locked
        // out, and the next paid invoice would set it back to active. A gym
        // that is already cancelled can still be saved.
        if (
            $validated['subscription_status'] === 'cancelled'
            && (string) $gym->subscription_status !== 'cancelled'
            && $gym->hasPlatformStripeSubscription()
        ) {
            throw ValidationException::withMessages([
                'subscription_status' => 'This gym has a Stripe subscription, and setting it to Cancelled here does not stop Stripe charging it. Cancel the subscription in Stripe instead.',
            ]);
        }

        $previousSubdomain = (string) ($gym->subdomain ?? '');
        $previousHostnameId = (string) ($gym->cloudflare_hostname_id ?? '');
        $previousCustomDomain = (string) ($gym->custom_domain ?? '');
        $previousCustomDomainHostnameId = (string) ($gym->custom_domain_hostname_id ?? '');

        $requestedSubdomain = trim((string) ($validated['subdomain'] ?? ''));
        $resolvedSubdomain = $requestedSubdomain === ''
            ? null
            : $this->ensureUniqueSubdomain($requestedSubdomain, $gym->id);
        $requestedCustomDomain = trim((string) ($validated['custom_domain'] ?? ''));
        $resolvedCustomDomain = $requestedCustomDomain === ''
            ? null
            : $this->normalizeCustomDomain($requestedCustomDomain);

        $gymUpdate = $validated;
        // Checkbox inputs are omitted when unchecked; we want explicit persistence.
        $gymUpdate['is_active'] = $request->boolean('is_active');
        $gymUpdate['subdomain'] = $resolvedSubdomain;
        $gymUpdate['custom_domain'] = $resolvedCustomDomain;
        unset(
            $gymUpdate['linked_gym_ids'],
            $gymUpdate['share_dataset'],
            $gymUpdate['gym_network_package_id'],
            $gymUpdate['member_import_enabled'],
            $gymUpdate['support_email'],
        );

        $linkedGymIds = array_values(array_unique(array_map('intval', $validated['linked_gym_ids'] ?? [$gym->id])));
        if (! in_array($gym->id, $linkedGymIds, true)) {
            $linkedGymIds[] = $gym->id;
        }

        sort($linkedGymIds);
        $shareDataset = (bool) ($validated['share_dataset'] ?? false);

        // Run the package and shared-dataset checks before anything is written.
        // They used to run after the gym row was saved, so an admin told "this
        // failed" had in fact changed the name, status, package and address, and
        // the follow-on hosting-node sync never ran. The checks therefore judge
        // the values this save is about to store, not the stored ones.
        $effectiveGymPackageId = array_key_exists('gym_package_id', $validated)
            ? $validated['gym_package_id']
            : $gym->gym_package_id;

        // Enforce max gyms limit (evaluated against the intended network package first, then gym package).
        $networkPackageProvided = array_key_exists('gym_network_package_id', $validated);
        $requestedNetworkPackageId = $networkPackageProvided ? $validated['gym_network_package_id'] : null;
        $candidatePackage = null;
        if ($networkPackageProvided && $requestedNetworkPackageId) {
            $candidatePackage = GymPackage::query()->find($requestedNetworkPackageId);
        } elseif ($networkPackageProvided) {
            $candidatePackage = $effectiveGymPackageId
                ? GymPackage::query()->find((int) $effectiveGymPackageId)
                : null;
        } elseif ($gym->gymNetwork && $gym->gymNetwork->gymPackage) {
            $candidatePackage = $gym->gymNetwork->gymPackage;
        } elseif ($effectiveGymPackageId) {
            $candidatePackage = GymPackage::query()->find((int) $effectiveGymPackageId);
        }

        if ($candidatePackage) {
            $maxGyms = $candidatePackage->limit('max_gyms');
            if ($maxGyms !== null && count($linkedGymIds) > $maxGyms) {
                if ($request->expectsJson()) {
                    throw ValidationException::withMessages([
                        'linked_gym_ids' => "This package allows up to {$maxGyms} gyms, but you selected ".count($linkedGymIds).'.',
                    ]);
                }

                return back()
                    ->withErrors([
                        'linked_gym_ids' => "This package allows up to {$maxGyms} gyms, but you selected ".count($linkedGymIds).'.',
                    ])
                    ->withInput();
            }
        }

        // Sharing a dataset needs a schema name on this gym. Judge the one this
        // save stores, so setting it and switching sharing on together works.
        $effectiveTenantDatabase = array_key_exists('tenant_database', $validated)
            ? $validated['tenant_database']
            : $gym->tenant_database;
        if (count($linkedGymIds) > 1 && $shareDataset && empty($effectiveTenantDatabase)) {
            if ($request->expectsJson()) {
                throw ValidationException::withMessages([
                    'tenant_database' => 'To enable shared dataset, this gym must have a tenant_database set (MySQL schema name).',
                ]);
            }

            return back()
                ->withErrors([
                    'tenant_database' => 'To enable shared dataset, this gym must have a tenant_database set (MySQL schema name).',
                ])
                ->withInput();
        }

        // The fields this edit empties, read before the save. The hosting node
        // only empties its copy of a contact or trial field when told so.
        $clearedGymFields = $this->gymFieldsEmptiedBy($gym, $gymUpdate);

        // The other gyms this save can change: those in this gym's network
        // now and those selected. Read before the save, to tell afterwards
        // which of them have to be pushed to their own nodes.
        $otherNetworkGymIds = $gym->gym_network_id
            ? Gym::query()->where('gym_network_id', $gym->gym_network_id)->pluck('id')->map(static fn ($id): int => (int) $id)->all()
            : [];
        $otherNetworkGymIds = array_values(array_diff(array_unique(array_merge($otherNetworkGymIds, $linkedGymIds)), [$gym->id]));
        $networkStateBefore = $this->networkStateOfGyms($otherNetworkGymIds);

        $gym->update($gymUpdate);

        // The gym's plans follow a new currency as the gym is saved, except
        // those the gym is still collecting on. Say which ones stayed, or the
        // admin believes every plan now charges in the new currency. Read now:
        // the settings save below resets what counts as changed.
        $currencyChanged = $gym->wasChanged('currency');

        // Feature flags (stored in gyms.settings)
        $settings = is_array($gym->settings) ? $gym->settings : [];
        data_set($settings, 'support.email', $validated['support_email'] ?? null);
        data_set($settings, 'features.member_import_enabled', $request->boolean('member_import_enabled'));

        // A Stripe subscription or a gym move leaves a copy of the package in
        // settings, and Gym::resolveEffectiveGymPackageId reads that copy
        // before the column. Without this the package chosen (or removed)
        // here changed the column and the gym stayed on the old package. The
        // network's package is read from the network itself on this node, so
        // no copy of it is kept.
        if (array_key_exists('gym_package_id', $validated) || $networkPackageProvided) {
            $assignedPackageId = is_numeric($gym->gym_package_id) ? (int) $gym->gym_package_id : null;
            data_set($settings, 'package_assignment.gym_package_id', $assignedPackageId);
            data_set($settings, 'package_assignment.gym_network_package_id', null);
            data_set($settings, 'package_assignment.effective_package_id', $assignedPackageId);
        }

        $gym->settings = $settings;
        $gym->save();

        // If only this gym is selected, ensure it's not in a network.
        if (count($linkedGymIds) <= 1) {
            if ($gym->gymNetwork) {
                $network = $gym->gymNetwork;
                $otherGymsInNetwork = Gym::query()
                    ->where('gym_network_id', $network->id)
                    ->whereKeyNot($gym->id)
                    ->count();

                if ($otherGymsInNetwork >= 2) {
                    // The gyms left behind are still a network: take only
                    // this gym out, so they stay linked and keep the
                    // network's package.
                    Gym::query()->whereKey($gym->id)->update(['gym_network_id' => null]);
                } else {
                    // One gym is not a network: detach it too and delete the network.
                    Gym::query()->where('gym_network_id', $network->id)->update(['gym_network_id' => null]);
                    $network->delete();
                }
            }

            $gym = $gym->fresh();
            $staleHostnameCleanupWarning = $this->cleanupStaleCloudflareMappingsForEditedGym(
                $gym,
                $previousSubdomain,
                $previousHostnameId,
                $previousCustomDomain,
                $previousCustomDomainHostnameId
            );
            $cloudflareWarning = $this->syncCloudflareForEditedGym(
                $gym,
                $previousSubdomain,
                $previousHostnameId,
                $previousCustomDomain,
                $previousCustomDomainHostnameId
            );
            $biometricTunnelWarning = $this->syncBiometricTunnelForEditedGym($gym, $previousSubdomain);
            $syncWarning = $this->syncGymToHostingNodeIfNeeded($gym, false, $clearedGymFields);
            $otherGymSyncWarnings = $this->syncOtherGymsChangedByNetworkEdit($networkStateBefore);
            $planCurrencyWarning = $currencyChanged ? $this->planCurrencyWarningForEditedGym($gym, $syncWarning) : null;
            $warnings = array_values(array_filter([$staleHostnameCleanupWarning, $cloudflareWarning, $biometricTunnelWarning, $syncWarning, ...$otherGymSyncWarnings, $planCurrencyWarning]));

            // The edit page saves over JSON and shows these warnings itself.
            // Building the redirect first would flash them to the session, and
            // they would pop up again on whatever page the admin opens next.
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Gym updated successfully.',
                    'redirectUrl' => route('admin.gyms.show', $gym, false),
                    'warnings' => $warnings,
                    'customDomainSetup' => $this->mapCustomDomainSetupForClient(
                        $this->buildCustomDomainSetup($gym->fresh() ?? $gym)
                    ),
                ]);
            }

            $redirect = redirect()->route('admin.gyms.show', $gym)
                ->with('success', 'Gym updated successfully.');
            if ($warnings !== []) {
                $redirect->with('warning', implode(' ', $warnings));
            }

            return $redirect;
        }

        // Create or update a network for the selected gyms.
        $network = $gym->gymNetwork;
        $networkPackageIdForPersist = $networkPackageProvided
            ? $requestedNetworkPackageId
            : ($network?->gym_package_id ?? null);
        if (! $network) {
            $network = GymNetwork::create([
                'name' => null,
                'share_dataset' => $shareDataset,
                'gym_package_id' => $networkPackageIdForPersist,
            ]);
        } else {
            $network->update([
                'share_dataset' => $shareDataset,
                'gym_package_id' => $networkPackageIdForPersist,
            ]);
        }

        if ($shareDataset) {
            // Canonical tenant DB for the dataset is the one set on the gym being edited.
            // When share_dataset is enabled we *enforce* alignment by updating all linked gyms.
            // A missing schema name was refused above, before anything was written.
            $tenantDatabase = $gym->fresh()->tenant_database;

            Gym::query()
                ->whereIn('id', $linkedGymIds)
                ->update(['tenant_database' => $tenantDatabase]);

            $network->update([
                'tenant_database' => $tenantDatabase,
            ]);
        }

        // Attach selected gyms to the network.
        Gym::query()->whereIn('id', $linkedGymIds)->update(['gym_network_id' => $network->id]);

        // Detach any gyms that were previously in this network but are no longer selected.
        Gym::query()
            ->where('gym_network_id', $network->id)
            ->whereNotIn('id', $linkedGymIds)
            ->update(['gym_network_id' => null]);

        $gym = $gym->fresh();
        $staleHostnameCleanupWarning = $this->cleanupStaleCloudflareMappingsForEditedGym(
            $gym,
            $previousSubdomain,
            $previousHostnameId,
            $previousCustomDomain,
            $previousCustomDomainHostnameId
        );
        $cloudflareWarning = $this->syncCloudflareForEditedGym(
            $gym,
            $previousSubdomain,
            $previousHostnameId,
            $previousCustomDomain,
            $previousCustomDomainHostnameId
        );
        $biometricTunnelWarning = $this->syncBiometricTunnelForEditedGym($gym, $previousSubdomain);
        $syncWarning = $this->syncGymToHostingNodeIfNeeded($gym, false, $clearedGymFields);
        $otherGymSyncWarnings = $this->syncOtherGymsChangedByNetworkEdit($networkStateBefore);
        $planCurrencyWarning = $currencyChanged ? $this->planCurrencyWarningForEditedGym($gym, $syncWarning) : null;
        $warnings = array_values(array_filter([$staleHostnameCleanupWarning, $cloudflareWarning, $biometricTunnelWarning, $syncWarning, ...$otherGymSyncWarnings, $planCurrencyWarning]));

        // As above: a JSON save shows its warnings on the page, so nothing is
        // flashed to the session for a later page.
        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Gym updated successfully.',
                'redirectUrl' => route('admin.gyms.show', $gym, false),
                'warnings' => $warnings,
                'customDomainSetup' => $this->mapCustomDomainSetupForClient(
                    $this->buildCustomDomainSetup($gym->fresh() ?? $gym)
                ),
            ]);
        }

        $redirect = redirect()->route('admin.gyms.show', $gym)
            ->with('success', 'Gym updated successfully.');
        if ($warnings !== []) {
            $redirect->with('warning', implode(' ', $warnings));
        }

        return $redirect;
    }

    /**
     * Switch a gym on or off from its view page.
     *
     * Only the active flag is written. The Edit gym save cannot take a
     * request that carries the flag alone: it needs the whole form, and
     * treats the subdomain, custom domain and linked gyms it is not sent as
     * cleared.
     */
    public function setActive(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);

        $validated = $request->validate([
            'is_active' => ['required', 'boolean'],
        ]);

        $activate = (bool) $validated['is_active'];
        if ($activate) {
            $gym->activate();
        } else {
            $gym->deactivate();
        }

        $syncWarning = $this->syncGymToHostingNodeIfNeeded($gym->fresh() ?? $gym);

        $redirect = redirect()->route('admin.gyms.show', $gym)
            ->with('success', $activate ? 'Gym activated.' : 'Gym deactivated.');
        if ($syncWarning !== null) {
            $redirect->with('warning', $syncWarning);
        }

        return $redirect;
    }

    /**
     * Manage gym-owner account actions from the main admin control plane.
     */
    public function ownerAccountAction(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $validated = $request->validate([
            'action' => ['required', Rule::in(['approve', 'admin_update', 'delete', 'activate_onboarding'])],
            'owner_uuid' => 'nullable|uuid',
            'owner_email' => 'nullable|email|max:255',
            'name' => 'nullable|string|max:255',
            'first_name' => 'nullable|string|max:255',
            'last_name' => 'nullable|string|max:255',
            'email' => 'nullable|email|max:255',
            'phone' => 'nullable|string|max:50',
            'is_active' => 'nullable|boolean',
            'email_verified' => 'nullable|boolean',
            'password' => 'nullable|string|min:8|confirmed',
            'password_confirmation' => 'nullable|string|min:8',
            'revoke_sessions' => 'nullable|boolean',
        ]);

        $action = (string) $validated['action'];
        $payload = collect($validated)
            ->except(['action', 'password_confirmation'])
            ->filter(static fn ($value, $key): bool => $value !== null || in_array((string) $key, ['is_active', 'email_verified', 'revoke_sessions'], true))
            ->toArray();

        $gym->loadMissing('serverNode');
        $isRemoteHosted = $gym->serverNode && ! $gym->serverNode->is_admin_node;

        if ($isRemoteHosted) {
            $result = app(AdminGymOwnerClusterService::class)->performAction($gym, $action, $payload);
        } else {
            $result = $this->applyLocalGymOwnerAccountAction(
                $gym,
                $action,
                $payload,
                is_numeric($request->user()?->id) ? (int) $request->user()->id : null,
            );
        }

        if (! ($result['success'] ?? false)) {
            return redirect()->route('admin.gyms.show', $gym)
                ->with('error', (string) ($result['message'] ?? 'Owner account action failed.'));
        }

        if (($result['queued'] ?? false) === true) {
            $message = (string) ($result['message'] ?? 'Owner action queued and will retry automatically.');
            $jobId = is_numeric($result['queued_job_id'] ?? null) ? (int) $result['queued_job_id'] : null;
            if ($jobId !== null) {
                $message .= ' Queue job #'.$jobId.'.';
            }

            return redirect()->route('admin.gyms.show', $gym)
                ->with('warning', $message);
        }

        // Keep the admin directory's gym activation flag in sync when the
        // owner active toggle is applied on a remote-hosted tenant.
        if ($isRemoteHosted && $action === 'admin_update' && array_key_exists('is_active', $payload)) {
            if ((bool) $payload['is_active']) {
                $gym->activate();
            } else {
                $gym->deactivate();
            }
        }

        $successMessage = match ($action) {
            'approve' => 'Gym owner approved successfully.',
            'admin_update' => 'Gym owner account updated successfully.',
            'delete' => 'Gym owner account deleted successfully.',
            'activate_onboarding' => 'Gym owner onboarding activated successfully.',
            default => 'Gym owner account action completed successfully.',
        };

        $redirect = redirect()->route('admin.gyms.show', $gym)
            ->with('success', $successMessage);

        if (($result['revoked_sessions'] ?? 0) > 0) {
            $redirect->with('warning', "{$result['revoked_sessions']} active session(s) were revoked for this owner.");
        }

        return $redirect;
    }

    /**
     * @param  array<string,mixed>  $payload
     * @return array{success: bool, message?: string, owner?: User, deleted?: bool, revoked_sessions?: int}
     */
    private function applyLocalGymOwnerAccountAction(
        Gym $gym,
        string $action,
        array $payload,
        ?int $actingAdminUserId = null,
    ): array {
        $owner = $this->resolveGymOwnerForAdminAction(
            $gym,
            isset($payload['owner_uuid']) ? (string) $payload['owner_uuid'] : null,
            isset($payload['owner_email']) ? (string) $payload['owner_email'] : null,
        );

        if (! $owner) {
            return [
                'success' => false,
                'message' => 'Gym owner not found for this gym.',
            ];
        }

        $revokeSessions = false;

        if ($action === 'approve') {
            if ($owner->approved_at === null) {
                $owner->approved_at = now();
            }
            $owner->approved_by = $actingAdminUserId ?? $owner->approved_by;
            $owner->is_active = true;
            $owner->save();

            return [
                'success' => true,
                'owner' => $owner->fresh(),
            ];
        }

        if ($action === 'activate_onboarding') {
            if ($owner->approved_at === null) {
                return [
                    'success' => false,
                    'message' => 'Gym owner must be approved before onboarding activation.',
                ];
            }

            $owner->account_status = User::ACCOUNT_STATUS_ONBOARDING;
            $owner->is_active = true;
            $owner->save();

            return [
                'success' => true,
                'owner' => $owner->fresh(),
            ];
        }

        if ($action === 'delete') {
            $ownerUuid = is_string($owner->uuid) ? $owner->uuid : null;
            $ownerEmail = is_string($owner->email) ? $owner->email : null;
            $owner->delete();

            $revoked = app(ClusterSessionLogoutService::class)->revokeLocalSessionsByIdentity($ownerUuid, $ownerEmail);

            return [
                'success' => true,
                'deleted' => true,
                'revoked_sessions' => $revoked,
            ];
        }

        // admin_update mirrors key fields from the main admin user edit flow.
        $updateData = [];
        if (array_key_exists('name', $payload)) {
            $updateData['name'] = $payload['name'];
        }
        if (array_key_exists('first_name', $payload)) {
            $updateData['first_name'] = $payload['first_name'];
        }
        if (array_key_exists('last_name', $payload)) {
            $updateData['last_name'] = $payload['last_name'];
        }
        if (array_key_exists('phone', $payload)) {
            $updateData['phone'] = $payload['phone'];
        }

        if (array_key_exists('email', $payload)) {
            $newEmail = mb_strtolower(trim((string) $payload['email']));
            $currentEmail = mb_strtolower(trim((string) ($owner->email ?? '')));

            if ($newEmail === '') {
                return [
                    'success' => false,
                    'message' => 'Email cannot be empty.',
                ];
            }

            if ($newEmail !== $currentEmail) {
                return [
                    'success' => false,
                    'message' => 'Gym owner email cannot be changed from this screen.',
                ];
            }
        }

        $syncGymIsActive = null;
        if (array_key_exists('is_active', $payload)) {
            $newIsActive = (bool) $payload['is_active'];
            $updateData['is_active'] = $newIsActive;
            $syncGymIsActive = $newIsActive;
            if ($newIsActive && $owner->approved_at === null) {
                $updateData['approved_at'] = now();
                if ($actingAdminUserId !== null) {
                    $updateData['approved_by'] = $actingAdminUserId;
                }
            }
            if (! $newIsActive) {
                $revokeSessions = true;
            }
        }

        if (! empty($payload['email_verified'])) {
            $updateData['email_verified_at'] = now();
        }

        if ($updateData !== []) {
            $owner->update($updateData);
        }

        if ($syncGymIsActive !== null) {
            if ($syncGymIsActive) {
                $gym->activate();
            } else {
                $gym->deactivate();
            }
        }

        if (! empty($payload['password'])) {
            $owner->forceFill([
                'password' => bcrypt((string) $payload['password']),
                'must_change_password' => false,
            ])->save();
            $revokeSessions = true;
        }

        if (! empty($payload['revoke_sessions'])) {
            $revokeSessions = true;
        }

        $revoked = 0;
        if ($revokeSessions) {
            $revoked = app(ClusterSessionLogoutService::class)->revokeLocalSessionsByIdentity(
                is_string($owner->uuid) ? $owner->uuid : null,
                is_string($owner->email) ? $owner->email : null,
            );
        }

        return [
            'success' => true,
            'owner' => $owner->fresh(),
            'revoked_sessions' => $revoked,
        ];
    }

    private function resolveGymOwnerForAdminAction(Gym $gym, ?string $ownerUuid = null, ?string $ownerEmail = null): ?User
    {
        $query = User::query()
            ->withoutGlobalScopes()
            ->where('gym_id', $gym->id)
            ->where('role', 'gym_owner');

        if (is_string($ownerUuid) && trim($ownerUuid) !== '') {
            return $query->where('uuid', trim($ownerUuid))->first();
        }

        if (is_string($ownerEmail) && trim($ownerEmail) !== '') {
            return $query->where('email', mb_strtolower(trim($ownerEmail)))->first();
        }

        return $query->orderBy('created_at')->first();
    }

    /**
     * @return array<string,mixed>
     */
    private function serializeGymOwnerProfileForView(User $owner, Gym $gym): array
    {
        return [
            'id' => (int) $owner->id,
            'uuid' => (string) $owner->uuid,
            'gym_id' => (int) $gym->id,
            'gym_uuid' => (string) $gym->uuid,
            'name' => (string) ($owner->name ?? ''),
            'first_name' => (string) ($owner->first_name ?? ''),
            'last_name' => (string) ($owner->last_name ?? ''),
            'email' => (string) ($owner->email ?? ''),
            'phone' => (string) ($owner->phone ?? ''),
            'role' => (string) ($owner->role ?? 'gym_owner'),
            'is_active' => (bool) $owner->is_active,
            'approved_at' => $owner->approved_at?->toIso8601String(),
            'email_verified_at' => $owner->email_verified_at?->toIso8601String(),
            'account_status' => (string) ($owner->account_status ?? ''),
        ];
    }

    /**
     * Remove the specified gym.
     */
    public function destroy(Request $request, Gym $gym): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);

        $gym->loadMissing(['gymNetwork', 'serverNode']);

        // Safety guard: do not allow deleting a gym that is part of a shared dataset.
        if ($gym->gymNetwork && $gym->gymNetwork->share_dataset) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Refusing to delete: this gym is in a linked-gym network with share_dataset=true. Split/disable shared dataset first.',
                ], 409);
            }

            return redirect()->route('admin.gyms.show', $gym)
                ->with('error', 'Refusing to delete: this gym is in a linked-gym network with share_dataset=true. Split/disable shared dataset first.');
        }

        $canceller = app(GymPlatformSubscriptionCanceller::class);

        $tenancyMode = (string) config('tenancy.mode', 'single_db');
        if ($tenancyMode !== 'single_db') {
            // A deleted gym must not keep paying for the platform.
            $billing = $canceller->cancelForDeletedGym($gym);
            if (! ($billing['success'] ?? false)) {
                return $this->gymDeleteAborted($request, $gym, (string) ($billing['message'] ?? '').' Nothing was deleted.', 502);
            }

            // Multi-db tenants require dropping their schema; keep the existing behavior for now.
            $gym->delete();

            return $this->gymDeleted($request, 'Gym deleted successfully.', $billing['notice'] ?? null);
        }

        $isRemoteHosted = $gym->serverNode && ! $gym->serverNode->is_admin_node;

        // Members still paying by Direct Debit or card would keep being charged
        // after the gym is gone. Checked before anything is changed; for a gym on
        // a client node, that node checks during its purge below.
        if (! $isRemoteHosted) {
            $paying = app(GymDataPurgeService::class)->liveMemberSubscriptionCount((int) $gym->id);
            if ($paying > 0) {
                return $this->gymDeleteAborted($request, $gym, GymDataPurgeService::membersStillPayingMessage($paying), 409);
            }
        }

        // Everything about the platform subscription that can be checked in
        // advance is checked before any data goes: Stripe set up here, and the
        // subscription readable. Otherwise a gym could lose its data on its
        // node while its subscription kept charging here.
        $billingCheck = $canceller->check($gym);
        if (! ($billingCheck['success'] ?? false)) {
            return $this->gymDeleteAborted($request, $gym, (string) ($billingCheck['message'] ?? '').' Nothing was deleted.', 502);
        }

        // What has already happened, for the message when a later step fails.
        $done = [];

        // If the gym is hosted on a remote client node, purge its data there first.
        // Deletion is aborted when remote purge fails to avoid orphaned tenant data.
        if ($isRemoteHosted) {
            try {
                $response = app(ServerConnector::class)
                    ->toNode($gym->serverNode)
                    ->timeout(60)
                    ->post('/api/internal/tenants/purge-single-db', [
                        'gym_uuid' => $gym->uuid,
                        // The gym is being deleted, not moved: remove its files as well.
                        'purpose' => 'delete',
                    ]);

                if (! $response->successful() || ! $response->json('success')) {
                    $reason = $response->json('message');
                    if (! is_string($reason) || trim($reason) === '') {
                        $reason = 'unknown error';
                    }

                    return $this->gymDeleteAborted($request, $gym, 'Remote purge on '.$gym->serverNode->name
                        .' failed ('.(int) $response->status().'): '.rtrim($reason, '.')
                        .'. Delete aborted.', 502);
                }
            } catch (\Throwable $e) {
                return $this->gymDeleteAborted($request, $gym, 'Could not reach '.$gym->serverNode->name
                    .' for remote purge: '.$e->getMessage()
                    .'. Delete aborted.', 502);
            }

            $done[] = "The gym's data on ".$gym->serverNode->name.' was removed.';
        }

        // Stop the gym's platform subscription before its row goes: once the row
        // is gone, Stripe would keep renewing it on the owner's card and nothing
        // here would show it. On failure the gym row (with its subscription id)
        // stays so the charge stays visible, and deleting again retries; a node
        // that already purged answers "already purged".
        $billing = $canceller->cancel($gym, $billingCheck);
        if (! ($billing['success'] ?? false)) {
            return $this->gymDeleteAborted($request, $gym, $this->partialDeleteMessage((string) ($billing['message'] ?? ''), $done), 502);
        }

        if (($billing['cancelled'] ?? false) === true) {
            $done[] = 'Its Stripe subscription '.($billing['subscription_id'] ?? '').' was cancelled.';
        }

        // Remove the gym's Cloudflare routing first to avoid DNS orphans: the
        // hostnames for its subdomain and its own domain, and the subdomain's
        // DNS record. The purge below deletes the row with a query, so the
        // model's deleted event, which would do this, never runs.
        $routing = app(TenantProvisioningService::class)->deleteGymCloudflareRouting($gym);
        if (! ($routing['success'] ?? false)) {
            $reason = (string) ($routing['message'] ?? 'Cloudflare hostname cleanup failed: unknown error');

            return $this->gymDeleteAborted($request, $gym, $this->partialDeleteMessage($reason, $done), 502);
        }

        // The fingerprint tunnel and its bio- DNS record go as well. Their ids
        // are only stored on the gym row, so after the purge nothing could
        // find them, and the tunnel would stay in Cloudflare still pointing at
        // the gym PC. On failure the row keeps the ids for the next try.
        $hadBiometricTunnel = trim((string) data_get($gym->settings, 'biometric.tunnel.tunnel_id', '')) !== '';
        try {
            $tunnel = app(CloudflareTunnelService::class)->deleteGymBiometricTunnel($gym);
        } catch (\Throwable $e) {
            $tunnel = ['success' => false, 'message' => $e->getMessage()];
        }
        if (! ($tunnel['success'] ?? false)) {
            $reason = 'Biometric tunnel deletion failed: '.(string) ($tunnel['message'] ?? 'unknown error');

            return $this->gymDeleteAborted($request, $gym, $this->partialDeleteMessage($reason, $done), 502);
        }

        if ($hadBiometricTunnel) {
            $done[] = 'Its biometric tunnel was removed.';
        }

        $tunnelWarning = trim((string) ($tunnel['warning'] ?? ''));
        $notices = array_filter([
            $billingCheck['notice'] ?? null,
            $tunnelWarning !== '' ? 'Tunnel cleanup warning: '.$tunnelWarning : null,
        ]);

        $purge = app(GymDataPurgeService::class)->purgeSingleDbGym($gym);
        if (! ($purge['success'] ?? false)) {
            $reason = (string) ($purge['message'] ?? 'unknown error');

            return $this->gymDeleteAborted($request, $gym, $done === []
                ? 'Gym delete failed: '.$reason
                : $this->partialDeleteMessage('Gym delete failed: '.$reason, $done), 500);
        }

        return $this->gymDeleted($request, 'Gym deleted and tenant data purged successfully.', $notices === [] ? null : implode(' ', $notices));
    }

    /**
     * A step failed after others had already happened. The admin must not read
     * "Delete aborted" as "nothing changed" when, say, the subscription was
     * already cancelled.
     *
     * @param  array<int, string>  $done
     */
    private function partialDeleteMessage(string $failure, array $done): string
    {
        $failure = rtrim(trim($failure), '.').'.';

        if ($done === []) {
            return $failure.' Nothing was deleted.';
        }

        return $failure.' '.implode(' ', $done).' The gym itself was not deleted. Delete it again to finish.';
    }

    private function gymDeleted(Request $request, string $message, ?string $notice): RedirectResponse|JsonResponse
    {
        if ($notice !== null && trim($notice) !== '') {
            $message .= ' '.trim($notice);
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => $message,
                'redirectUrl' => route('admin.gyms.index', absolute: false),
            ]);
        }

        return redirect()->route('admin.gyms.index')->with('success', $message);
    }

    private function gymDeleteAborted(Request $request, Gym $gym, string $message, int $status): RedirectResponse|JsonResponse
    {
        $message = trim($message);

        if ($request->expectsJson()) {
            return response()->json(['message' => $message], $status);
        }

        return redirect()->route('admin.gyms.show', $gym)->with('error', $message);
    }

    /**
     * Export members for a specific gym as CSV (software admin only).
     */
    public function exportMembers(Request $request, Gym $gym)
    {
        $this->authorizeAdmin($request);

        $headers = [
            'Content-Type' => 'text/csv',
            'Content-Disposition' => 'attachment; filename="gym-'.$gym->id.'-members-export-'.now()->format('Y-m-d').'.csv"',
        ];

        $callback = app(MemberCsvService::class)->exportMembersCallback((int) $gym->id);

        return response()->stream($callback, 200, $headers);
    }

    /**
     * Assign a gym to a server node and provision the tenant database.
     * Admin node only.
     */
    public function assignServer(Request $request, Gym $gym): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $gym->loadMissing('serverNode');
        if ($gym->serverNode && ! $gym->serverNode->is_admin_node) {
            return redirect()->back()->with(
                'error',
                'This gym already has an assigned server. Use "Migrate Tenant Data" to move it.'
            );
        }

        $validated = $request->validate([
            'server_node_id' => 'nullable|integer|exists:server_nodes,id',
        ]);

        $targetNodeId = ($validated['server_node_id'] ?? null) ?: null;
        $targetNode = $targetNodeId ? ServerNode::find($targetNodeId) : null;
        if ($targetNode && $targetNode->is_admin_node) {
            // Normalize legacy/admin-row selections to explicit admin-local hosting.
            $targetNode = null;
        }

        $result = app(TenantProvisioningService::class)->provision($gym, $targetNode);
        if (! $result['success']) {
            return redirect()->back()->with('error', (string) ($result['message'] ?? 'Server assignment failed.'));
        }

        $gym->refresh();
        $targetName = $gym->serverNode?->name ?? 'Admin (local)';

        $redirect = redirect()->route('admin.gyms.show', $gym)
            ->with('success', "'{$gym->name}' assigned to {$targetName}.");

        return isset($result['warning']) ? $redirect->with('warning', $result['warning']) : $redirect;
    }

    /**
     * Move a tenant (gym) to a different server node.
     * Admin node only; triggers TenantMigrationService.
     */
    public function moveTenant(Request $request, Gym $gym): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $wantsJson = $request->expectsJson() || $request->ajax();
        $respond = function (
            bool $success,
            string $message,
            int $statusCode = 200,
            array $extra = []
        ) use ($gym, $wantsJson): RedirectResponse|JsonResponse {
            if ($wantsJson) {
                return response()->json(array_merge([
                    'success' => $success,
                    'message' => $message,
                ], $extra), $statusCode);
            }

            $flashKey = $success ? 'success' : 'error';
            if (! empty($extra['partial_success'])) {
                $flashKey = 'warning';
            }

            $redirectTarget = ($success || ! empty($extra['partial_success']))
                ? route('admin.gyms.show', $gym)
                : url()->previous();

            return redirect($redirectTarget)->with($flashKey, $message);
        };

        $validated = $request->validate([
            self::MOVE_TENANT_TARGET_FIELD => 'required|integer|exists:server_nodes,id',
            'purge_source' => 'nullable|boolean',
        ]);

        $targetNode = ServerNode::findOrFail($validated[self::MOVE_TENANT_TARGET_FIELD]);
        $purgeSourceAfterMigration = array_key_exists('purge_source', $validated)
            ? (bool) $validated['purge_source']
            : null;

        if ((bool) $targetNode->is_admin_node && TenantMigrationService::gymHostedOnAdminNode($gym)) {
            return $respond(false, 'Gym is already on the admin node.', 422);
        }

        if (! $targetNode->can_accept_tenants) {
            return $respond(false, 'Target server cannot accept tenants right now.', 422);
        }

        if (! (bool) $targetNode->is_admin_node && $targetNode->id === $gym->server_node_id) {
            return $respond(false, 'Gym is already on this server.', 422);
        }

        if ($wantsJson) {
            // Release the session lock before long-running migration work so
            // the progress polling endpoint can run concurrently.
            try {
                $request->session()->save();
            } catch (\Throwable) {
                // Best effort only.
            }
        }

        try {
            $result = app(TenantMigrationService::class)->migrate(
                $gym,
                $targetNode,
                $purgeSourceAfterMigration
            );

            if (! ($result['success'] ?? false)) {
                $message = (string) ($result['message'] ?? 'Migration failed.');
                if (! empty($result['migration_id'])) {
                    $message .= ' (migration_id='.$result['migration_id'].')';
                }

                return $respond(
                    false,
                    $message,
                    ! empty($result['partial_success']) ? 200 : 500,
                    [
                        'partial_success' => (bool) ($result['partial_success'] ?? false),
                        'requires_cleanup_resume' => (bool) ($result['requires_cleanup_resume'] ?? false),
                        'migration_id' => $result['migration_id'] ?? null,
                    ]
                );
            }

            return $respond(
                true,
                (string) ($result['message'] ?? "Tenant '{$gym->name}' migrated successfully."),
                200,
                [
                    'migration_id' => $result['migration_id'] ?? null,
                ]
            );
        } catch (\Throwable $e) {
            return $respond(false, 'Migration failed: '.$e->getMessage(), 500);
        }
    }

    /**
     * Return latest migration progress payload for admin progress polling.
     */
    public function tenantMigrationStatus(Request $request, Gym $gym): JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $migrationId = (int) $request->query('migration_id', 0);
        $activeOnly = $request->boolean('active_only');

        $query = TenantMigration::query()
            ->where('gym_id', $gym->id)
            ->with(['fromNode:id,name,is_admin_node', 'toNode:id,name,is_admin_node'])
            ->orderByDesc('id');

        if ($migrationId > 0) {
            $query->whereKey($migrationId);
        } elseif ($activeOnly) {
            $query->whereNotIn('status', ['completed', 'failed', 'cleanup_failed']);
        }

        $migration = $query->first();
        if (! $migration) {
            return response()->json([
                'success' => true,
                'has_migration' => false,
            ]);
        }

        $log = $this->normalizeMigrationLogEntries($migration);
        $payload = $this->buildMigrationProgressPayload($migration, $log);

        return response()->json([
            'success' => true,
            'has_migration' => true,
            'migration' => $payload,
        ]);
    }

    /**
     * Resume a failed/incomplete tenant migration attempt.
     * Admin node only.
     */
    public function resumeTenantMigration(Request $request, Gym $gym, TenantMigration $migration): RedirectResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        if ((int) $migration->gym_id !== (int) $gym->id) {
            return redirect()->route('admin.gyms.show', $gym)
                ->with('error', 'Migration record does not belong to this gym.');
        }

        try {
            $result = app(TenantMigrationService::class)->resume($gym, $migration);

            $message = (string) ($result['message'] ?? 'Migration resume attempted.');
            if (! empty($result['migration_id'])) {
                $message .= ' (migration_id='.$result['migration_id'].')';
            }

            if (! ($result['success'] ?? false)) {
                if (! empty($result['partial_success'])) {
                    return redirect()->route('admin.gyms.show', $gym)->with('warning', $message);
                }

                return redirect()->route('admin.gyms.show', $gym)->with('error', $message);
            }

            return redirect()->route('admin.gyms.show', $gym)->with('success', $message);
        } catch (\Throwable $e) {
            return redirect()->route('admin.gyms.show', $gym)
                ->with('error', 'Migration resume failed: '.$e->getMessage());
        }
    }

    /**
     * @return array<int,array<string,mixed>>
     */
    protected function normalizeMigrationLogEntries(TenantMigration $migration): array
    {
        $raw = $migration->migration_log;
        if (! is_array($raw)) {
            $metadata = is_array($migration->metadata) ? $migration->metadata : [];
            $raw = is_array($metadata['migration_log'] ?? null) ? $metadata['migration_log'] : [];
        }

        $stepToPhase = [
            'initiated' => 'preflight',
            'preflight' => 'preflight',
            'source_data_summary' => 'export',
            'export_start' => 'export',
            'export_complete' => 'export',
            'tenant_db_renamed' => 'import',
            'import_start' => 'import',
            'import_verification' => 'import',
            'import_complete' => 'import',
            'photo_transfer_start' => 'media',
            'photo_transfer_warning' => 'media',
            'photo_transfer_complete' => 'media',
            'dns_updated' => 'routing',
            'dns_sync_start' => 'routing',
            'dns_sync_complete' => 'routing',
            'dns_update_warning' => 'routing',
            'custom_domain_twin_warning' => 'routing',
            'partner_settings_sync_start' => 'routing',
            'partner_settings_sync_complete' => 'routing',
            'partner_settings_sync_warning' => 'routing',
            'cleanup_start' => 'cleanup',
            'cleanup_complete' => 'cleanup',
            'cleanup_failed' => 'cleanup',
            'cleanup_resume_required' => 'cleanup',
            'cleanup_skipped' => 'cleanup',
            'resume_cleanup_start' => 'cleanup',
            'resume_completed' => 'complete',
            'completed' => 'complete',
            'failed' => 'complete',
        ];

        $normalized = [];
        foreach ($raw as $entry) {
            if (! is_array($entry)) {
                continue;
            }

            $step = trim((string) ($entry['step'] ?? ''));
            if ($step === '') {
                continue;
            }

            $normalized[] = [
                'timestamp' => (string) ($entry['timestamp'] ?? ''),
                'step' => $step,
                'phase' => $stepToPhase[$step] ?? null,
                'message' => (string) ($entry['message'] ?? ''),
                'context' => is_array($entry['context'] ?? null) ? $entry['context'] : null,
            ];
        }

        return $normalized;
    }

    /**
     * @param  array<int,array<string,mixed>>  $log
     * @return array<string,mixed>
     */
    protected function buildMigrationProgressPayload(TenantMigration $migration, array $log): array
    {
        $status = (string) $migration->status;
        $progressPercent = $this->resolveMigrationProgressPercent($status, $log);
        [$currentPhaseKey, $currentPhaseLabel] = $this->resolveCurrentMigrationPhase($status, $log);
        $phases = $this->resolveMigrationPhaseStates($status, $progressPercent, $currentPhaseKey);

        $latestEntry = null;
        if ($log !== []) {
            $latestEntry = $log[array_key_last($log)] ?? null;
        }

        $fromNodeLabel = $migration->from_node_id
            ? (($migration->fromNode && ! $migration->fromNode->is_admin_node) ? $migration->fromNode->name : 'Unknown')
            : 'Admin (local)';
        $toNodeLabel = $migration->toNode
            ? ($migration->toNode->is_admin_node ? 'Admin (local)' : $migration->toNode->name)
            : 'Unknown';

        return [
            'id' => (int) $migration->id,
            'status' => $status,
            'status_label' => ucwords(str_replace('_', ' ', $status)),
            'progress_percent' => $progressPercent,
            'current_phase_key' => $currentPhaseKey,
            'current_phase_label' => $currentPhaseLabel,
            'from_node_label' => $fromNodeLabel,
            'to_node_label' => $toNodeLabel,
            'latest_message' => is_array($latestEntry) ? (string) ($latestEntry['message'] ?? '') : null,
            'started_at' => $migration->started_at?->toIso8601String(),
            'finished_at' => $migration->finished_at?->toIso8601String(),
            'error_message' => $migration->error_message,
            'phases' => $phases,
            'log' => array_slice($log, -120),
        ];
    }

    /**
     * @param  array<int,array<string,mixed>>  $log
     */
    protected function resolveMigrationProgressPercent(string $status, array $log): int
    {
        $statusProgress = [
            'pending' => 5,
            'exporting' => 22,
            'importing' => 52,
            'transferring_photos' => 68,
            'updating_dns' => 82,
            'cleaning_source' => 92,
            'cleanup_failed' => 95,
            'completed' => 100,
            'failed' => 100,
        ];
        $progress = $statusProgress[$status] ?? 0;

        $stepProgress = [
            'initiated' => 4,
            'preflight' => 10,
            'source_data_summary' => 14,
            'export_start' => 20,
            'export_complete' => 36,
            'tenant_db_renamed' => 40,
            'import_start' => 48,
            'import_verification' => 58,
            'import_complete' => 62,
            'photo_transfer_start' => 66,
            'photo_transfer_complete' => 74,
            'photo_transfer_warning' => 74,
            'dns_updated' => 80,
            'dns_sync_start' => 82,
            'dns_sync_complete' => 86,
            'dns_update_warning' => 86,
            'custom_domain_twin_warning' => 86,
            'partner_settings_sync_start' => 87,
            'partner_settings_sync_complete' => 89,
            'partner_settings_sync_warning' => 89,
            'cleanup_start' => 92,
            'cleanup_complete' => 98,
            'cleanup_skipped' => 98,
            'cleanup_failed' => 95,
            'completed' => 100,
            'failed' => 100,
        ];

        foreach ($log as $entry) {
            if (! is_array($entry)) {
                continue;
            }
            $step = (string) ($entry['step'] ?? '');
            if ($step === '' || ! array_key_exists($step, $stepProgress)) {
                continue;
            }
            $progress = max($progress, (int) $stepProgress[$step]);
        }

        return max(0, min(100, (int) $progress));
    }

    /**
     * @param  array<int,array<string,mixed>>  $log
     * @return array{0:string,1:string}
     */
    protected function resolveCurrentMigrationPhase(string $status, array $log): array
    {
        $statusToPhase = [
            'pending' => 'preflight',
            'exporting' => 'export',
            'importing' => 'import',
            'transferring_photos' => 'media',
            'updating_dns' => 'routing',
            'cleaning_source' => 'cleanup',
            'cleanup_failed' => 'cleanup',
            'completed' => 'complete',
            'failed' => 'complete',
        ];

        $phaseLabels = [
            'preflight' => 'Pre-flight checks',
            'export' => 'Export source data',
            'import' => 'Import tenant data',
            'media' => 'Transfer photos/media',
            'routing' => 'Update routing and node config',
            'cleanup' => 'Purge source copy',
            'complete' => 'Complete',
        ];

        $phase = $statusToPhase[$status] ?? 'preflight';

        if ($status === 'failed' && $log !== []) {
            $latest = $log[array_key_last($log)] ?? null;
            if (is_array($latest) && is_string($latest['phase'] ?? null) && $latest['phase'] !== '') {
                $phase = (string) $latest['phase'];
            }
        }

        return [$phase, $phaseLabels[$phase] ?? 'Migration'];
    }

    /**
     * @return array<int,array{key:string,label:string,state:string}>
     */
    protected function resolveMigrationPhaseStates(string $status, int $progressPercent, string $currentPhaseKey): array
    {
        $phases = [
            ['key' => 'preflight', 'label' => 'Pre-flight checks', 'threshold' => 10],
            ['key' => 'export', 'label' => 'Export source data', 'threshold' => 36],
            ['key' => 'import', 'label' => 'Import tenant data', 'threshold' => 62],
            ['key' => 'media', 'label' => 'Transfer photos/media', 'threshold' => 74],
            ['key' => 'routing', 'label' => 'Update routing and node config', 'threshold' => 89],
            ['key' => 'cleanup', 'label' => 'Purge source copy', 'threshold' => 98],
            ['key' => 'complete', 'label' => 'Complete', 'threshold' => 100],
        ];

        $isTerminalFailure = in_array($status, ['failed', 'cleanup_failed'], true);

        return array_map(function (array $phase) use ($progressPercent, $currentPhaseKey, $isTerminalFailure): array {
            $state = $progressPercent >= (int) $phase['threshold'] ? 'done' : 'pending';

            if ($phase['key'] === $currentPhaseKey) {
                $state = $isTerminalFailure ? 'error' : ($state === 'done' ? 'done' : 'current');
            }

            return [
                'key' => (string) $phase['key'],
                'label' => (string) $phase['label'],
                'state' => $state,
            ];
        }, $phases);
    }

    /**
     * A gym on another server keeps its connections there, so this node has
     * none to show and says it has no data rather than "not connected".
     *
     * @return array{label: string, provider: string, status: string, tone: string}
     */
    private function adminGymPaymentGatewayRow(Gym $gym): array
    {
        $connected = collect(['stripe' => 'Stripe', 'gocardless' => 'GoCardless'])
            ->filter(fn (string $label, string $provider): bool => GymPaymentConnection::existsForGym((int) $gym->id, $provider, 'connected'))
            ->values();

        return [
            'label' => 'Payment Gateway',
            'provider' => $connected->isNotEmpty() ? $connected->implode(' and ') : 'Not configured',
            'status' => $connected->isNotEmpty() ? 'Connected' : 'No data available',
            'tone' => $connected->isNotEmpty() ? 'good' : 'neutral',
        ];
    }

    /**
     * Generate a short-lived admin magic login handoff for a gym owner.
     */
    public function magicLogin(Request $request, Gym $gym): RedirectResponse|JsonResponse
    {
        $this->authorizeAdmin($request);
        $this->requireAdminNode();

        $redirectBaseUrl = $this->resolveGymTenantBaseUrl($gym);
        if ($redirectBaseUrl === null) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'This gym has no reachable tenant hostname yet. Configure subdomain/server routing first.',
                ], 422);
            }

            return redirect()->route('admin.gyms.index')
                ->with('error', 'This gym has no reachable tenant hostname yet. Configure subdomain/server routing first.');
        }

        $ownerProfile = $this->resolveMagicLoginOwnerProfile($gym);
        if (! ($ownerProfile['success'] ?? false)) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => (string) ($ownerProfile['message'] ?? 'Gym owner account could not be resolved for magic login.'),
                ], 422);
            }

            return redirect()->route('admin.gyms.index')
                ->with('error', (string) ($ownerProfile['message'] ?? 'Gym owner account could not be resolved for magic login.'));
        }

        /** @var array<string,mixed> $owner */
        $owner = $ownerProfile['owner'];

        $ownerUuid = trim((string) ($owner['uuid'] ?? ''));
        $ownerEmail = trim((string) ($owner['email'] ?? ''));
        $ownerRole = trim((string) ($owner['role'] ?? 'gym_owner'));
        $ownerName = trim((string) ($owner['name'] ?? ''));
        $ownerFirstName = trim((string) ($owner['first_name'] ?? ''));
        $ownerLastName = trim((string) ($owner['last_name'] ?? ''));
        $ownerActive = (bool) ($owner['is_active'] ?? false);
        $ownerApprovedAt = $owner['approved_at'] ?? null;

        if ($ownerUuid === '' || $ownerEmail === '') {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Gym owner profile is incomplete (missing UUID/email).',
                ], 422);
            }

            return redirect()->route('admin.gyms.index')
                ->with('error', 'Gym owner profile is incomplete (missing UUID/email).');
        }

        if (! $ownerActive) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Magic login is blocked because the gym owner account is inactive.',
                ], 423);
            }

            return redirect()->route('admin.gyms.index')
                ->with('error', 'Magic login is blocked because the gym owner account is inactive.');
        }

        if ($ownerApprovedAt === null) {
            if ($request->expectsJson()) {
                return response()->json([
                    'message' => 'Magic login is blocked until the gym owner is approved.',
                ], 423);
            }

            return redirect()->route('admin.gyms.index')
                ->with('error', 'Magic login is blocked until the gym owner is approved.');
        }

        $expiresAt = now()->addMinutes(2);
        $tokenId = (string) Str::uuid();
        $actingAdminId = is_numeric($request->user()?->id) ? (int) $request->user()->id : null;

        // Once inside, everything the admin does is saved under the owner's
        // name, so this row is the only record of which admin went into the
        // gym and when. No row, no sign-in.
        try {
            AuditLog::logCustomEvent(
                'admin_magic_login',
                $gym,
                (int) $gym->id,
                [
                    'admin_id' => $actingAdminId,
                    'admin_email' => $request->user()?->email,
                    'gym_uuid' => (string) $gym->uuid,
                    'owner_uuid' => $ownerUuid,
                    'owner_email' => $ownerEmail,
                    'token_id' => $tokenId,
                    'expires_at' => $expiresAt->toIso8601String(),
                ],
                'Platform admin signed in to the gym as its owner.',
            );
        } catch (\Throwable $e) {
            Log::warning('Admin magic login refused: the audit record could not be saved', [
                'gym_id' => $gym->id,
                'admin_id' => $actingAdminId,
                'error' => $e->getMessage(),
            ]);

            $message = 'We could not record this sign-in, so it was not started. Try again in a moment.';

            if ($request->expectsJson()) {
                return response()->json(['message' => $message], 503);
            }

            return redirect()->route('admin.gyms.index')->with('error', $message);
        }

        $token = encrypt([
            'proxy_auth' => true,
            'admin_magic_login' => true,
            'issued_by_admin_id' => $actingAdminId,
            'issued_for_gym_uuid' => (string) $gym->uuid,
            'token_id' => $tokenId,
            'user_uuid' => $ownerUuid,
            'user_email' => $ownerEmail,
            'user_name' => $ownerName !== '' ? $ownerName : $ownerEmail,
            'user_first_name' => $ownerFirstName,
            'user_last_name' => $ownerLastName,
            'user_role' => $ownerRole !== '' ? $ownerRole : 'gym_owner',
            'user_gym_uuid' => (string) $gym->uuid,
            'user_is_active' => true,
            'issued_at' => now()->timestamp,
            'expires_at' => $expiresAt->timestamp,
            'nonce' => Str::random(32),
        ]);

        $callbackUrl = rtrim($redirectBaseUrl, '/').'/auth/cluster/callback?'.http_build_query([
            'token' => $token,
        ]);

        if ($request->expectsJson()) {
            return response()->json([
                'loginUrl' => $callbackUrl,
                'tenantUrl' => rtrim($redirectBaseUrl, '/'),
                'targetUrl' => rtrim($redirectBaseUrl, '/').'/auth/cluster/callback',
                'expiresAt' => $expiresAt->toIso8601String(),
                'expiresIn' => '2 minutes',
                'audit' => [
                    'logged' => true,
                    'actingAdminId' => $actingAdminId,
                ],
            ]);
        }

        return redirect()->away($callbackUrl);
    }

    /**
     * @return array{success: bool, owner?: array<string,mixed>, message?: string}
     */
    private function resolveMagicLoginOwnerProfile(Gym $gym): array
    {
        $owner = $this->resolveGymOwnerForAdminAction($gym);
        if ($owner) {
            return [
                'success' => true,
                'owner' => $this->serializeGymOwnerProfileForView($owner, $gym),
            ];
        }

        $gym->loadMissing('serverNode');
        $isRemoteHosted = $gym->serverNode && ! $gym->serverNode->is_admin_node;
        if (! $isRemoteHosted) {
            return [
                'success' => false,
                'message' => 'No gym owner account exists for this gym yet.',
            ];
        }

        $remoteOwner = app(AdminGymOwnerClusterService::class)->fetchOwnerProfile($gym);
        if (! ($remoteOwner['success'] ?? false) || ! is_array($remoteOwner['owner'] ?? null)) {
            return [
                'success' => false,
                'message' => (string) ($remoteOwner['message'] ?? 'Unable to fetch owner profile from hosting node.'),
            ];
        }

        return [
            'success' => true,
            'owner' => $remoteOwner['owner'],
        ];
    }

    private function resolveGymTenantBaseUrl(Gym $gym): ?string
    {
        $baseDomain = trim(mb_strtolower((string) app(CloudflareSaasService::class)->baseDomain()), '.');
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');

        // Magic-login callback URLs should prefer the platform hostname because
        // it is always routed to the tenant app, while custom domains can be
        // mid-migration or pointed at non-app content.
        if ($subdomain !== '' && $baseDomain !== '') {
            return 'https://'.$subdomain.'.'.$baseDomain;
        }

        $customDomain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        if ($customDomain !== null) {
            return 'https://'.$customDomain;
        }

        $gym->loadMissing('serverNode');
        $nodeUrl = trim((string) ($gym->serverNode?->url ?? ''));
        if ($nodeUrl !== '') {
            return rtrim($nodeUrl, '/');
        }

        if ((bool) config('cluster.admin_hosts_tenants', true)) {
            $appUrl = trim((string) config('app.url', ''));
            if ($appUrl !== '') {
                return rtrim($appUrl, '/');
            }
        }

        return null;
    }

    /**
     * @return array{
     *   dismiss_key: string,
     *   callback_url: string|null,
     *   hosting_node_label: string,
     *   error: string|null,
     *   apps_url_live: string,
     *   apps_url_sandbox: string
     * }
     */
    private function buildGoCardlessWhitelistReminder(Gym $gym): array
    {
        $callbackPath = route('settings.integrations.gocardless.connect.callback', [], false);
        $hostingNodeLabel = 'Admin (local)';
        $error = null;
        $nodeUrl = null;

        $gym->loadMissing('serverNode');

        if ($gym->serverNode && ! $gym->serverNode->is_admin_node) {
            $hostingNodeLabel = trim((string) ($gym->serverNode->name ?? '')) ?: 'Hosting node';
            $nodeUrl = trim((string) ($gym->serverNode->url ?? ''));
            if ($nodeUrl === '') {
                $error = 'Hosting node URL is missing in server registry.';
            }
        } else {
            $adminNodeUuid = trim((string) config('cluster.admin_node_uuid', ''));
            if ($adminNodeUuid === '') {
                $error = 'Admin node UUID is missing from cluster runtime settings.';
            } else {
                $adminNode = ServerNode::query()
                    ->where('uuid', $adminNodeUuid)
                    ->where('is_admin_node', true)
                    ->first(['name', 'url']);

                if (! $adminNode) {
                    $error = 'Admin node registry entry is missing.';
                } else {
                    $hostingNodeLabel = trim((string) ($adminNode->name ?? '')) ?: $hostingNodeLabel;
                    $nodeUrl = trim((string) ($adminNode->url ?? ''));
                    if ($nodeUrl === '') {
                        $error = 'Admin node URL is missing in server registry.';
                    }
                }
            }
        }

        $callbackUrl = null;
        if ($error === null) {
            $origin = $this->originFromUrl((string) $nodeUrl);
            if ($origin === null) {
                $error = 'Hosting node URL is invalid in server registry.';
            } else {
                $callbackUrl = rtrim($origin, '/').$callbackPath;
            }
        }

        $dismissSeed = $callbackUrl ?? ('error:'.($error ?? 'unknown'));
        $dismissKey = 'admin:gym:gocardless-whitelist-reminder:'.(string) $gym->uuid.':'.sha1($dismissSeed);

        return [
            'dismiss_key' => $dismissKey,
            'callback_url' => $callbackUrl,
            'hosting_node_label' => $hostingNodeLabel,
            'error' => $error,
            'apps_url_live' => 'https://manage.gocardless.com/developer/apps',
            'apps_url_sandbox' => 'https://manage-sandbox.gocardless.com/developer/apps',
        ];
    }

    private function originFromUrl(string $url): ?string
    {
        $url = trim($url);
        if ($url === '') {
            return null;
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower(trim((string) ($parts['scheme'] ?? '')));
        $host = strtolower(trim((string) ($parts['host'] ?? '')));
        if ($scheme === '' || $host === '') {
            return null;
        }

        $origin = $scheme.'://'.$host;
        if (isset($parts['port']) && is_numeric($parts['port'])) {
            $origin .= ':'.(int) $parts['port'];
        }

        return $origin;
    }

    /**
     * @return array{
     *   enabled: bool,
     *   domain: string|null,
     *   hostname_id: string|null,
     *   hostname_status: string|null,
     *   ssl_status: string|null,
     *   dns_records: array<int, array{type: string, name: string, value: string}>,
     *   verification_errors: array<int, string>,
     *   lookup_error: string|null,
     *   cname_target: string|null,
     *   mailcow: array<string,mixed>
     * }
     */
    private function buildCustomDomainSetup(Gym $gym): array
    {
        $domain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        $hostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));

        $setup = [
            'enabled' => $domain !== null,
            'domain' => $domain,
            'hostname_id' => $hostnameId !== '' ? $hostnameId : null,
            'hostname_status' => null,
            'ssl_status' => null,
            'dns_records' => [],
            'verification_errors' => [],
            'lookup_error' => null,
            'cname_target' => null,
            'mailcow' => [],
        ];

        if ($domain === null) {
            return $setup;
        }

        $setup['mailcow'] = $this->buildMailcowDomainSetup($gym, $domain);

        $baseDomain = trim(mb_strtolower((string) app(CloudflareSaasService::class)->baseDomain()), '.');
        $subdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        if ($subdomain !== '' && $baseDomain !== '') {
            $setup['cname_target'] = $subdomain.'.'.$baseDomain;
            $setup['dns_records'][] = [
                'type' => 'CNAME',
                'name' => $domain,
                'value' => $setup['cname_target'],
            ];

            $twin = app(CustomDomainHostnames::class)->twinOf($domain);
            if ($twin !== null) {
                $setup['dns_records'][] = [
                    'type' => 'CNAME',
                    'name' => $twin,
                    'value' => $setup['cname_target'],
                ];
            }
        }

        if ($hostnameId === '') {
            return $setup;
        }

        $cloudflare = app(CloudflareSaasService::class);
        if (! $cloudflare->isEnabled()) {
            $setup['lookup_error'] = 'Cloudflare SaaS is disabled.';

            return $setup;
        }

        $lookup = $cloudflare->getCustomHostname($hostnameId);
        if (! ($lookup['success'] ?? false) || ! is_array($lookup['hostname'] ?? null)) {
            $setup['lookup_error'] = (string) ($lookup['message'] ?? 'Unable to load custom hostname status from Cloudflare.');

            return $setup;
        }

        /** @var array<string,mixed> $hostname */
        $hostname = $lookup['hostname'];
        $setup['hostname_status'] = trim((string) ($hostname['status'] ?? '')) ?: null;
        $setup['ssl_status'] = trim((string) data_get($hostname, 'ssl.status', '')) ?: null;

        $verificationErrors = data_get($hostname, 'verification_errors');
        if (is_array($verificationErrors)) {
            $setup['verification_errors'] = collect($verificationErrors)
                ->map(fn (mixed $error): string => trim((string) $error))
                ->filter(fn (string $error): bool => $error !== '')
                ->values()
                ->all();
        }

        $ownershipVerification = data_get($hostname, 'ownership_verification');
        if (is_array($ownershipVerification)) {
            $records = $this->extractDnsRecordsFromOwnershipVerification($ownershipVerification);
            if ($records !== []) {
                $setup['dns_records'] = array_merge($setup['dns_records'], $records);
            }
        }

        return $setup;
    }

    /**
     * @param  array<string,mixed>  $setup
     * @return array<string,mixed>
     */
    private function mapCustomDomainSetupForClient(array $setup): array
    {
        return [
            'enabled' => (bool) ($setup['enabled'] ?? false),
            'domain' => $setup['domain'] ?? null,
            'hostnameStatus' => $setup['hostname_status'] ?? null,
            'sslStatus' => $setup['ssl_status'] ?? null,
            'dnsRecords' => $setup['dns_records'] ?? [],
            'verificationErrors' => $setup['verification_errors'] ?? [],
            'lookupError' => $setup['lookup_error'] ?? null,
            'cnameTarget' => $setup['cname_target'] ?? null,
            'mailcow' => $setup['mailcow'] ?? [],
        ];
    }

    /**
     * @return array<string,mixed>
     */
    private function buildMailcowDomainSetup(Gym $gym, string $domain): array
    {
        $provisioning = is_array(data_get($gym->settings, 'mailcow.provisioning'))
            ? data_get($gym->settings, 'mailcow.provisioning')
            : [];

        $status = trim((string) data_get($provisioning, 'status', 'not_provisioned'));
        $mode = app(ReachConversationAliasService::class)->normalizeInboundMode(
            (string) data_get($provisioning, 'mode', ReachConversationAliasService::MODE_OFF)
        );
        $replyMailbox = trim((string) data_get($provisioning, 'reply_mailbox', 'reply@'.$domain));
        $catchAllAddress = trim((string) data_get($provisioning, 'catch_all_alias.address', '@'.$domain));
        $catchAllGoto = trim((string) data_get($provisioning, 'catch_all_alias.goto', $replyMailbox));
        $mxRecord = data_get($provisioning, 'mx');
        if (! is_array($mxRecord)) {
            $mxHost = app(\App\Services\MailcowInboundSettingsService::class)->resolveMxHost();
            $mxRecord = $mxHost !== ''
                ? [
                    'type' => 'MX',
                    'name' => $domain,
                    'value' => $mxHost,
                    'priority' => 10,
                ]
                : null;
        }

        $dkim = data_get($provisioning, 'dkim');

        $storedDnsRecords = data_get($provisioning, 'dns_records');
        $dnsRecords = is_array($storedDnsRecords) && $storedDnsRecords !== []
            ? array_values(array_filter($storedDnsRecords, 'is_array'))
            : app(\App\Services\MailcowInboundSettingsService::class)->buildExpectedDnsRecordsForDomain(
                $domain,
                is_array($mxRecord) ? (string) ($mxRecord['value'] ?? '') : null,
                is_array($dkim) ? $dkim : null
            );

        return [
            'status' => $status !== '' ? $status : 'not_provisioned',
            'mode' => $mode,
            'reply_mailbox' => $replyMailbox,
            'catch_all_alias' => [
                'address' => $catchAllAddress,
                'goto' => $catchAllGoto,
            ],
            'mx' => $mxRecord,
            'dkim' => is_array($dkim) ? $dkim : null,
            'dns_records' => $dnsRecords,
            'updated_at' => data_get($provisioning, 'updated_at'),
            'message' => data_get($provisioning, 'message'),
        ];
    }

    /**
     * @param  array<string,mixed>  $ownershipVerification
     * @return array<int, array{type: string, name: string, value: string}>
     */
    private function extractDnsRecordsFromOwnershipVerification(array $ownershipVerification): array
    {
        $records = [];

        $candidateEntries = [];
        $hasDirectRecordShape = array_key_exists('name', $ownershipVerification)
            || array_key_exists('value', $ownershipVerification)
            || array_key_exists('type', $ownershipVerification);
        if ($hasDirectRecordShape) {
            $candidateEntries[] = $ownershipVerification;
        } else {
            foreach ($ownershipVerification as $entry) {
                if (is_array($entry)) {
                    $candidateEntries[] = $entry;
                }
            }
        }

        foreach ($candidateEntries as $entry) {
            $name = trim((string) ($entry['name'] ?? ''));
            $value = trim((string) ($entry['value'] ?? ''));
            if ($name === '' || $value === '') {
                continue;
            }

            $type = strtoupper(trim((string) ($entry['type'] ?? 'TXT')));
            if ($type === '') {
                $type = 'TXT';
            }

            $records[] = [
                'type' => $type,
                'name' => $name,
                'value' => $value,
            ];
        }

        return $records;
    }

    private function normalizeCustomDomain(string $domain): ?string
    {
        $candidate = trim($domain);
        if ($candidate === '') {
            return null;
        }

        if (str_contains($candidate, '://')) {
            $parts = parse_url($candidate);
            if (! is_array($parts)) {
                return null;
            }

            $candidate = (string) ($parts['host'] ?? '');
            if ($candidate === '') {
                return null;
            }
        } else {
            $candidate = preg_replace('#^https?://#i', '', $candidate) ?? $candidate;
            $candidate = explode('/', $candidate, 2)[0];
            $candidate = explode('?', $candidate, 2)[0];
            $candidate = explode('#', $candidate, 2)[0];
        }

        $candidate = mb_strtolower(trim($candidate, '.'));
        if ($candidate === '' || strlen($candidate) > 253) {
            return null;
        }

        if (filter_var($candidate, FILTER_VALIDATE_IP)) {
            return null;
        }

        $labels = explode('.', $candidate);
        if (count($labels) < 2) {
            return null;
        }

        foreach ($labels as $label) {
            if ($label === '' || strlen($label) > 63) {
                return null;
            }

            if (! preg_match('/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/', $label)) {
                return null;
            }
        }

        return $candidate;
    }

    private function generateDefaultSubdomain(string $gymName): string
    {
        $normalized = $this->normalizeSubdomainLabel($gymName);
        if ($normalized === '') {
            $normalized = 'gym';
        }

        return $this->ensureUniqueSubdomain($normalized);
    }

    private function ensureUniqueSubdomain(string $candidate, ?int $ignoreGymId = null): string
    {
        $base = $this->normalizeSubdomainLabel($candidate);
        if ($base === '') {
            $base = 'gym';
        }

        $base = substr($base, 0, 63);
        $resolved = $base;
        $suffix = 2;

        while ($this->subdomainExists($resolved, $ignoreGymId)) {
            $suffixLabel = '-'.$suffix;
            $resolved = substr($base, 0, 63 - strlen($suffixLabel)).$suffixLabel;
            $suffix++;
        }

        return $resolved;
    }

    private function normalizeSubdomainLabel(string $raw): string
    {
        $normalized = Str::of($raw)
            ->lower()
            ->replaceMatches('/[^a-z0-9-]+/', '-')
            ->replaceMatches('/-+/', '-')
            ->trim('-')
            ->value();

        return substr($normalized, 0, 63);
    }

    private function subdomainExists(string $subdomain, ?int $ignoreGymId = null): bool
    {
        $query = Gym::withTrashed()->where('subdomain', $subdomain);

        if ($ignoreGymId !== null) {
            $query->where('id', '!=', $ignoreGymId);
        }

        return $query->exists();
    }

    private function syncCloudflareForEditedGym(
        Gym $gym,
        string $previousSubdomain,
        string $previousHostnameId,
        string $previousCustomDomain,
        string $previousCustomDomainHostnameId
    ): ?string {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $subdomainCurrentlyConfigured = trim((string) ($gym->subdomain ?? '')) !== '';
        $subdomainWasConfigured = trim($previousSubdomain) !== '' || trim($previousHostnameId) !== '';
        $customDomainCurrentlyConfigured = trim((string) ($gym->custom_domain ?? '')) !== '';
        $customDomainWasConfigured = trim($previousCustomDomain) !== '' || trim($previousCustomDomainHostnameId) !== '';

        if (
            ! $subdomainCurrentlyConfigured
            && ! $subdomainWasConfigured
            && ! $customDomainCurrentlyConfigured
            && ! $customDomainWasConfigured
        ) {
            return null;
        }

        $gym->loadMissing('serverNode');
        if ($gym->serverNode && ! $gym->serverNode->is_admin_node) {
            // Remote-hosted gym edits run Cloudflare sync via syncGymToHostingNodeIfNeeded().
            return null;
        }

        $result = app(TenantProvisioningService::class)->provision($gym, null);
        if (! ($result['success'] ?? false)) {
            $reason = (string) ($result['message'] ?? 'unknown error');

            return "Gym settings were saved, but Cloudflare hostname sync failed: {$reason}";
        }

        return isset($result['warning']) ? 'Gym settings were saved. '.$result['warning'] : null;
    }

    private function cleanupStaleCloudflareMappingsForEditedGym(
        Gym $gym,
        string $previousSubdomain,
        string $previousHostnameId,
        string $previousCustomDomain,
        string $previousCustomDomainHostnameId
    ): ?string {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $cloudflare = app(CloudflareSaasService::class);
        if (! $cloudflare->isEnabled()) {
            return null;
        }

        $normalizedPreviousSubdomain = trim(mb_strtolower($previousSubdomain), '.');
        $normalizedCurrentSubdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        $currentPlatformHostnameId = trim((string) ($gym->cloudflare_hostname_id ?? ''));

        if (
            $normalizedPreviousSubdomain !== ''
            && $currentPlatformHostnameId === ''
            && $normalizedPreviousSubdomain !== $normalizedCurrentSubdomain
        ) {
            $cleanup = $cloudflare->deleteCustomHostnameBySubdomain($normalizedPreviousSubdomain);
            if (! ($cleanup['success'] ?? false)) {
                $reason = (string) ($cleanup['message'] ?? 'unknown error');

                return "Gym settings were saved, but stale platform hostname cleanup failed: {$reason}";
            }
        }

        $normalizedPreviousCustomDomain = $this->normalizeCustomDomain($previousCustomDomain);
        $normalizedCurrentCustomDomain = $this->normalizeCustomDomain((string) ($gym->custom_domain ?? ''));
        $currentCustomDomainHostnameId = trim((string) ($gym->custom_domain_hostname_id ?? ''));

        // The old domain's other address, with or without www, goes as well.
        // Changing example.com to www.example.com keeps both: they only swap.
        $hostnames = app(CustomDomainHostnames::class);
        $previousTwin = $normalizedPreviousCustomDomain !== null
            ? $hostnames->twinOf($normalizedPreviousCustomDomain)
            : null;
        $domainReplaced = $normalizedPreviousCustomDomain !== null
            && $normalizedPreviousCustomDomain !== $normalizedCurrentCustomDomain
            && ($previousTwin === null || $previousTwin !== $normalizedCurrentCustomDomain);

        if ($domainReplaced) {
            $cleanup = $hostnames->removeTwin($gym, $normalizedPreviousCustomDomain);
            if (! ($cleanup['success'] ?? false)) {
                $reason = (string) ($cleanup['message'] ?? 'unknown error');

                return "Gym settings were saved, but stale BYOD hostname cleanup failed for {$previousTwin}: {$reason}";
            }
        }

        if ($domainReplaced && $currentCustomDomainHostnameId === '') {
            $cleanup = $cloudflare->deleteCustomHostnameByHostname($normalizedPreviousCustomDomain);
            if (! ($cleanup['success'] ?? false)) {
                $reason = (string) ($cleanup['message'] ?? 'unknown error');

                return "Gym settings were saved, but stale BYOD hostname cleanup failed: {$reason}";
            }
        }

        return null;
    }

    private function syncBiometricTunnelForCreatedGym(Gym $gym): ?string
    {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $result = app(CloudflareTunnelService::class)->provisionGymBiometricTunnel($gym);
        if (! ($result['success'] ?? false)) {
            $reason = (string) ($result['message'] ?? 'unknown error');

            return "Gym was created, but biometric tunnel provisioning failed: {$reason}";
        }

        return null;
    }

    private function syncBiometricTunnelForEditedGym(Gym $gym, string $previousSubdomain): ?string
    {
        if (config('cluster.node_role') !== 'admin') {
            return null;
        }

        $currentSubdomain = trim(mb_strtolower((string) ($gym->subdomain ?? '')), '.');
        $normalizedPrevious = trim(mb_strtolower($previousSubdomain), '.');

        if ($currentSubdomain === '' || $currentSubdomain === $normalizedPrevious) {
            return null;
        }

        $result = app(CloudflareTunnelService::class)->provisionGymBiometricTunnel($gym);
        if (! ($result['success'] ?? false)) {
            $reason = (string) ($result['message'] ?? 'unknown error');

            return "Gym settings were saved, but biometric tunnel provisioning failed: {$reason}";
        }

        return null;
    }
}
