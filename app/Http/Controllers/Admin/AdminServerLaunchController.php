<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Jobs\CleanupServerNodeLaunchJob;
use App\Jobs\LaunchServerNodeJob;
use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Services\CloudflareSaasService;
use App\Services\NodeLaunchesPayload;
use App\Services\NodeLaunchShowPayload;
use App\Services\ServerNodeLaunchConfigService;
use App\Services\ServerNodeLaunchService;
use App\Services\VultrApiClient;
use App\Services\VultrRegionCatalogService;
use App\Support\CsvCell;
use App\Support\PlatformSubdomains;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Routing\Controllers\HasMiddleware;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use Symfony\Component\HttpFoundation\StreamedResponse;

class AdminServerLaunchController extends Controller implements HasMiddleware
{
    public static function middleware(): array
    {
        return ['can:access-admin-panel'];
    }

    /**
     * Node Launches list (React). The blade embeds the first payload;
     * the page refetches from data() as filters change.
     */
    public function index(Request $request, NodeLaunchesPayload $payload): View
    {
        return view('admin.servers.launches.index', [
            'nodeLaunchesPayload' => $payload->build($request->query()),
        ]);
    }

    public function data(Request $request, NodeLaunchesPayload $payload): JsonResponse
    {
        return response()->json($payload->build($request->query()));
    }

    /**
     * CSV of the launches matching the current filters (all pages).
     */
    public function export(Request $request, NodeLaunchesPayload $payload): StreamedResponse
    {
        $export = $payload->exportRows($request->query());
        $filename = 'node-launches-'.now()->format('Y-m-d-His').'.csv';

        return response()->streamDownload(function () use ($export): void {
            $out = fopen('php://output', 'w');
            if ($out === false) {
                return;
            }

            fputcsv($out, [
                'Launch ID', 'UUID', 'Status', 'Progress %', 'Current step', 'Node name', 'Subdomain', 'Region',
                'Vultr region', 'Vultr plan', 'Server node', 'Server host', 'Vultr instance', 'Vultr IP', 'Source', 'Gym',
                'Requested by', 'Created at', 'Started at', 'Ended at', 'Duration (s)', 'Message', 'Error',
            ]);

            foreach ($export['rows'] as $row) {
                // Gym names and subdomains are chosen at signup.
                fputcsv($out, CsvCell::row([
                    $row['id'],
                    $row['uuid'],
                    $row['statusLabel'],
                    $row['progressPercent'],
                    $row['currentStepLabel'] ?? '',
                    $row['node']['name'] ?? '',
                    $row['node']['subdomain'] ?? '',
                    $row['node']['region'] ?? '',
                    $row['node']['vultrRegion'] ?? '',
                    $row['node']['vultrPlan'] ?? '',
                    $row['server']['name'] ?? '',
                    $row['server']['host'] ?? '',
                    $row['vultr']['instanceId'] ?? '',
                    $row['vultr']['ip'] ?? '',
                    $row['source'],
                    $row['gym']['name'] ?? '',
                    $row['requestedBy']['email'] ?? '',
                    $row['createdAt'] ?? '',
                    $row['startedAt'] ?? '',
                    $row['endedAt'] ?? '',
                    $row['durationSeconds'] ?? '',
                    $row['message'] ?? '',
                    $row['errorMessage'] ?? '',
                ]));
            }

            if ($export['truncated']) {
                fputcsv($out, ['Export capped at '.NodeLaunchesPayload::EXPORT_LIMIT.' rows. Narrow the filters to export the rest.']);
            }

            fclose($out);
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Cache-Control' => 'no-store',
        ]);
    }

    public function create(
        Request $request,
        ServerNodeLaunchConfigService $configService,
        CloudflareSaasService $cloudflare,
        VultrApiClient $vultr
    ): View|JsonResponse {
        $accounts = $configService->maskedVultrAccounts();
        $rawAccounts = $configService->vultrAccounts();
        $repoDefaults = $configService->githubDefaultRepo();
        $launchDefaults = $configService->nodePanelDefaults();

        $regions = [];
        $plans = [];
        $operatingSystems = [];
        $catalogLoadError = null;

        $firstAccount = $rawAccounts[0] ?? null;
        if ($firstAccount && trim((string) ($firstAccount['token'] ?? '')) !== '') {
            try {
                $regions = $vultr->listRegions((string) $firstAccount['token']);
                $plans = $vultr->listPlans((string) $firstAccount['token']);
                $operatingSystems = $vultr->listOperatingSystems((string) $firstAccount['token']);
            } catch (\Throwable $e) {
                $catalogLoadError = 'Unable to load Vultr catalog data right now. You can still submit manual values.';
            }
        }

        $firstConfiguredAccount = $rawAccounts[0] ?? [];
        $defaultVultrAccountId = trim((string) ($firstConfiguredAccount['id'] ?? ''));
        $defaultVultrRegion = trim((string) ($firstConfiguredAccount['default_region'] ?? ''));
        $defaultVultrPlan = trim((string) ($firstConfiguredAccount['default_plan'] ?? 'vc2-1c-1gb'));
        if ($defaultVultrPlan === '') {
            $defaultVultrPlan = 'vc2-1c-1gb';
        }

        $defaultVultrOsId = trim((string) ($firstConfiguredAccount['default_os_id'] ?? '2284'));
        if ($defaultVultrOsId === '') {
            $defaultVultrOsId = '2284';
        }

        $vultrAccountDefaults = [];
        foreach ($accounts as $account) {
            $accountId = trim((string) ($account['id'] ?? ''));
            if ($accountId === '') {
                continue;
            }

            $vultrAccountDefaults[$accountId] = [
                'region' => trim((string) ($account['default_region'] ?? '')),
                'plan' => trim((string) ($account['default_plan'] ?? '')),
                'os_id' => trim((string) ($account['default_os_id'] ?? '')),
            ];
        }

        $adminServerLaunchPayload = [
            'meta' => [
                'title' => 'Launch New Node',
                'subtitle' => 'Provision a new Vultr node, wire it to NodePanel, deploy from GitHub, and register it in the cluster.',
            ],
            'routes' => [
                'store' => route('admin.servers.launch.store', absolute: false),
                'index' => route('admin.servers.index', absolute: false),
                'launches' => route('admin.servers.launches.index', absolute: false),
                'register' => route('admin.servers.create', absolute: false),
                'support' => route('admin.support-tickets.index', absolute: false),
            ],
            'cloudflareBaseDomain' => $cloudflare->baseDomain(),
            'regionOptions' => $this->clusterRegionOptions(),
            'vultrRegionMap' => $this->vultrToClusterRegionMap(),
            'vultrAccounts' => array_values(array_map(static fn (array $account): array => [
                'id' => (string) ($account['id'] ?? ''),
                'label' => (string) ($account['label'] ?? ''),
            ], $accounts)),
            'vultrAccountDefaults' => $vultrAccountDefaults,
            'catalog' => [
                'loadError' => $catalogLoadError,
                'regions' => array_values(array_map(static fn (array $region): array => [
                    'id' => (string) ($region['id'] ?? $region['city'] ?? ''),
                    'city' => (string) ($region['city'] ?? ''),
                ], $regions)),
                'plans' => array_values(array_map(static fn (array $plan): array => [
                    'id' => (string) ($plan['id'] ?? $plan['vcpu_count'] ?? ''),
                    'monthly_cost' => $plan['monthly_cost'] ?? null,
                ], $plans)),
                'operatingSystems' => array_values(array_map(static fn (array $os): array => [
                    'id' => (string) ($os['id'] ?? ''),
                    'name' => (string) ($os['name'] ?? ''),
                ], $operatingSystems)),
            ],
            'repoDefaults' => $repoDefaults,
            'launchDefaults' => $launchDefaults,
            'form' => [
                'vultr_account_id' => $defaultVultrAccountId,
                'vultr_region' => $defaultVultrRegion,
                'vultr_plan' => $defaultVultrPlan,
                'vultr_os_id' => $defaultVultrOsId,
            ],
        ];

        if ($request->expectsJson()) {
            return response()->json($adminServerLaunchPayload);
        }

        return view('admin.servers.launch', compact('adminServerLaunchPayload'));
    }

    /**
     * Cluster regions the tenant-placement code understands, plus any already on nodes.
     *
     * @return array<int, array{value: string, label: string}>
     */
    private function clusterRegionOptions(): array
    {
        $values = [];
        foreach (VultrRegionCatalogService::shipped() as $row) {
            $region = strtolower(trim((string) ($row['cluster_region'] ?? '')));
            if ($region !== '' && ! in_array($region, $values, true)) {
                $values[] = $region;
            }
        }
        sort($values);

        $existing = ServerNode::query()
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->distinct()
            ->pluck('region')
            ->map(fn ($region): string => strtolower(trim((string) $region)))
            ->filter()
            ->all();
        foreach ($existing as $region) {
            if (! in_array($region, $values, true)) {
                $values[] = $region;
            }
        }

        return array_map(fn (string $region): array => ['value' => $region, 'label' => $region], $values);
    }

    /**
     * Vultr location id → cluster region label, so the form can suggest a region.
     *
     * @return array<string, string>
     */
    private function vultrToClusterRegionMap(): array
    {
        $map = [];
        foreach (VultrRegionCatalogService::shipped() as $row) {
            $id = strtolower(trim((string) ($row['id'] ?? '')));
            $region = strtolower(trim((string) ($row['cluster_region'] ?? '')));
            if ($id !== '' && $region !== '') {
                $map[$id] = $region;
            }
        }

        return $map;
    }

    public function store(Request $request): RedirectResponse|JsonResponse
    {
        $validated = $request->validate([
            'name' => ['required', 'string', 'max:24', 'regex:/^[A-Za-z0-9 ]+$/'],
            'region' => 'nullable|string|max:120',
            'node_subdomain' => [
                'required',
                'string',
                'max:80',
                'regex:/^[a-z0-9](?:[a-z0-9-]*[a-z0-9])?$/',
            ],
            'vultr_account_id' => 'required|string|max:120',
            'vultr_region' => 'required|string|max:80',
            'vultr_plan' => 'required|string|max:120',
            'vultr_os_id' => 'required|string|max:120',
            'is_default_assignment' => 'nullable|boolean',
            'max_tenants' => 'nullable|integer|min:1|max:100000',
            'repo_owner' => 'nullable|string|max:255',
            'repo_name' => 'nullable|string|max:255',
            'repo_branch' => 'nullable|string|max:255',
            'hardware_required' => 'nullable|boolean',
            'hardware_requirements' => 'nullable|string|max:1000',
        ], [
            'name.regex' => 'Node name may only contain letters, numbers, and spaces.',
            'name.max' => 'Node name must not exceed 24 characters.',
        ]);

        $payload = [
            'name' => trim((string) $validated['name']),
            'region' => isset($validated['region']) ? trim((string) $validated['region']) : null,
            'node_subdomain' => strtolower(trim((string) $validated['node_subdomain'])),
            'vultr_account_id' => trim((string) $validated['vultr_account_id']),
            'vultr_region' => trim((string) $validated['vultr_region']),
            'vultr_plan' => trim((string) $validated['vultr_plan']),
            'vultr_os_id' => trim((string) $validated['vultr_os_id']),
            'is_default_assignment' => $request->boolean('is_default_assignment'),
            'max_tenants' => $validated['max_tenants'] ?? null,
            'repo_owner' => trim((string) ($validated['repo_owner'] ?? '')),
            'repo_name' => trim((string) ($validated['repo_name'] ?? '')),
            'repo_branch' => trim((string) ($validated['repo_branch'] ?? '')),
            'hardware_required' => $request->boolean('hardware_required'),
            'hardware_requirements' => trim((string) ($validated['hardware_requirements'] ?? '')),
        ];

        $cloudflare = app(CloudflareSaasService::class);
        $hostname = $cloudflare->hostnameForSubdomain((string) $payload['node_subdomain']);
        $nodeUrl = 'https://' . $hostname;
        $normalizedName = mb_strtolower(trim((string) $payload['name']));
        $normalizedUrl = rtrim(mb_strtolower(trim((string) $nodeUrl)), '/');

        $existingNodeWithName = ServerNode::query()
            ->whereRaw('LOWER(TRIM(name)) = ?', [$normalizedName])
            ->first(['id', 'name']);
        if ($existingNodeWithName !== null) {
            throw ValidationException::withMessages([
                'name' => 'A node with this name already exists. Choose a unique node name.',
            ]);
        }

        $existingNodeWithUrl = ServerNode::query()
            ->where(function ($query) use ($normalizedUrl): void {
                $query
                    ->whereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl])
                    ->orWhereRaw('LOWER(TRIM(url)) = ?', [$normalizedUrl . '/']);
            })
            ->first(['id', 'url']);
        if ($existingNodeWithUrl !== null) {
            throw ValidationException::withMessages([
                'node_subdomain' => 'This node subdomain already exists in the cluster.',
            ]);
        }

        // The launch replaces the DNS record on this name and on its origin-
        // host, which would take a gym or a platform service offline.
        $subdomainConflict = PlatformSubdomains::nodeLaunchConflict((string) $payload['node_subdomain']);
        if ($subdomainConflict !== null) {
            throw ValidationException::withMessages([
                'node_subdomain' => $subdomainConflict,
            ]);
        }

        $activeStatuses = [
            ServerNodeLaunch::STATUS_PENDING,
            ServerNodeLaunch::STATUS_RUNNING,
        ];

        $duplicateLaunchBySubdomain = ServerNodeLaunch::query()
            ->whereIn('status', $activeStatuses)
            ->where('request_payload->node_subdomain', (string) $payload['node_subdomain'])
            ->first(['id', 'status']);
        if ($duplicateLaunchBySubdomain !== null) {
            throw ValidationException::withMessages([
                'node_subdomain' => 'A launch for this subdomain is already queued or running.',
            ]);
        }

        $duplicateLaunchByName = ServerNodeLaunch::query()
            ->whereIn('status', $activeStatuses)
            ->where('request_payload->name', (string) $payload['name'])
            ->first(['id', 'status']);
        if ($duplicateLaunchByName !== null) {
            throw ValidationException::withMessages([
                'name' => 'A launch with this node name is already queued or running.',
            ]);
        }

        $launch = ServerNodeLaunch::query()->create([
            'uuid' => (string) Str::uuid(),
            'requested_by_user_id' => (int) $request->user()->id,
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'progress_percent' => 0,
            'request_payload' => $payload,
            'message' => 'Launch queued.',
        ]);

        LaunchServerNodeJob::dispatch((int) $launch->id)->onQueue('launches');

        if ($request->expectsJson()) {
            return response()->json([
                'message' => 'Node launch queued.',
                'redirectUrl' => route('admin.servers.launches.show', $launch, absolute: false),
            ], 201);
        }

        return redirect()
            ->route('admin.servers.launches.show', $launch)
            ->with('success', 'Node launch queued. Progress updates will appear on this page.');
    }

    /**
     * Node Launch progress page (React). The blade embeds the first payload;
     * the page then polls status() while the launch is in flight.
     */
    public function show(Request $request, ServerNodeLaunch $launch, NodeLaunchShowPayload $payload): View|JsonResponse
    {
        $nodeLaunchPayload = $payload->build($launch);

        if ($request->expectsJson()) {
            return response()->json($nodeLaunchPayload);
        }

        return view('admin.servers.launch-show', [
            'launch' => $launch,
            'nodeLaunchPayload' => $nodeLaunchPayload,
        ]);
    }

    public function status(ServerNodeLaunch $launch, ServerNodeLaunchService $launchService): JsonResponse
    {
        $launch->load('serverNode');

        return response()->json($launchService->sanitizedStatusPayload($launch));
    }

    public function retry(
        Request $request,
        ServerNodeLaunch $launch,
        NodeLaunchesPayload $payload,
        ServerNodeLaunchService $launchService
    ): RedirectResponse|JsonResponse {
        if ($launch->status !== ServerNodeLaunch::STATUS_FAILED) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Only failed launches can be retried.'], 422);
            }

            return back()->with('error', 'Only failed launches can be retried.');
        }

        $launch->update([
            'status' => ServerNodeLaunch::STATUS_PENDING,
            'current_step' => null,
            'progress_percent' => 0,
            'message' => 'Retry queued.',
            'error_message' => null,
            'error_context' => null,
            'started_at' => null,
            'finished_at' => null,
            'failed_at' => null,
        ]);

        LaunchServerNodeJob::dispatch((int) $launch->id)->onQueue('launches');

        if ($request->expectsJson()) {
            $launch->refresh()->load(['serverNode', 'gym', 'requestedBy']);

            return response()->json([
                'message' => 'Launch retry queued.',
                'launch' => $payload->presentLaunch($launch),
                'status' => $launchService->sanitizedStatusPayload($launch),
            ]);
        }

        return redirect()
            ->route('admin.servers.launches.show', $launch)
            ->with('success', 'Launch retry queued.');
    }

    public function cleanup(
        Request $request,
        ServerNodeLaunch $launch,
        NodeLaunchesPayload $payload,
        ServerNodeLaunchService $launchService
    ): RedirectResponse|JsonResponse {
        // A finished launch's node is deleted from its own page, which checks for gyms first.
        $refusal = $launch->status === ServerNodeLaunch::STATUS_SUCCEEDED && $launch->server_node_id !== null
            ? 'This launch finished, so its node is part of the cluster. To remove the node, use "Delete node" on its page under Server Nodes.'
            : CleanupServerNodeLaunchJob::refusalReason($launch);
        if ($refusal !== null) {
            if ($request->expectsJson()) {
                return response()->json(['message' => $refusal], 422);
            }

            return redirect()
                ->route('admin.servers.launches.show', $launch)
                ->with('error', $refusal);
        }

        try {
            CleanupServerNodeLaunchJob::dispatchSync((int) $launch->id);
        } catch (\Throwable $e) {
            if ($request->expectsJson()) {
                return response()->json(['message' => 'Cleanup failed: '.$e->getMessage()], 422);
            }

            return redirect()
                ->route('admin.servers.launches.show', $launch)
                ->with('error', 'Cleanup failed: ' . $e->getMessage());
        }

        if ($request->expectsJson()) {
            $launch->refresh()->load(['serverNode', 'gym', 'requestedBy']);

            return response()->json([
                'message' => 'Cleanup completed. Stale resources and node record were removed where possible.',
                'launch' => $payload->presentLaunch($launch),
                'status' => $launchService->sanitizedStatusPayload($launch),
            ]);
        }

        return redirect()
            ->route('admin.servers.launches.show', $launch->refresh())
            ->with('success', 'Cleanup completed. Stale resources and node record were removed where possible.');
    }
}
