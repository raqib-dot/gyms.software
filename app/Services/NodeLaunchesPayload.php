<?php

namespace App\Services;

use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the React Node Launches page (/admin/servers/launches) needs.
 *
 * The blade embeds the initial payload; the page then refetches from
 * /admin/servers/launches/data with the same query params on every filter,
 * sort, page change and auto-refresh tick.
 */
class NodeLaunchesPayload
{
    public const DEFAULT_PER_PAGE = 10;

    public const PER_PAGE_OPTIONS = [10, 25, 50, 100];

    /** Rows an export may contain; anything past this is dropped and flagged. */
    public const EXPORT_LIMIT = 5000;

    public const STATUS_OPTIONS = [
        ServerNodeLaunch::STATUS_PENDING => 'Queued',
        ServerNodeLaunch::STATUS_RUNNING => 'Running',
        ServerNodeLaunch::STATUS_SUCCEEDED => 'Completed',
        ServerNodeLaunch::STATUS_FAILED => 'Failed',
    ];

    public const RANGE_OPTIONS = [
        'all' => 'All time',
        '7d' => 'Last 7 days',
        '30d' => 'Last 30 days',
        '90d' => 'Last 90 days',
        'custom' => 'Custom range',
    ];

    public const SOURCE_OPTIONS = [
        'manual' => 'Manual launch',
        'auto' => 'Gym auto-launch',
    ];

    public const SORT_OPTIONS = ['started_at', 'id', 'progress', 'duration', 'status'];

    /** Mirrors the step map on the launch detail page. */
    public const STEP_LABELS = [
        'validate_settings' => 'Validate settings',
        'create_server_node_record' => 'Create cluster node record',
        'create_vultr_instance' => 'Create Vultr instance',
        'wait_for_vultr_instance' => 'Wait for Vultr networking',
        'create_nodepanel_server' => 'Register NodePanel server',
        'install_nodepanel_agent' => 'Install NodePanel agent',
        'create_nodepanel_database' => 'Create database and DB user',
        'create_nodepanel_site' => 'Create NodePanel site',
        'configure_nodepanel_git' => 'Configure app Git binding',
        'configure_github_deploy_key' => 'Configure GitHub deploy key',
        'configure_deploy_commands' => 'Configure deploy commands',
        'configure_github_webhook' => 'Configure GitHub auto-deploy webhook',
        'render_node_env' => 'Render and upload node .env',
        'ensure_php_cli_runtime' => 'Ensure PHP runtime',
        'trigger_initial_deploy' => 'Trigger initial deploy',
        'wait_for_initial_deploy_artifacts' => 'Wait for deploy artifacts',
        'sync_node_cluster_registry' => 'Seed node cluster registry',
        'create_cloudflare_hostname' => 'Create Cloudflare hostname',
        'wait_for_cloudflare_hostname' => 'Wait for Cloudflare SSL active',
        'configure_nodepanel_ingress_post_deploy' => 'Configure ingress hostnames and SSL',
        'verify_cluster_connectivity' => 'Verify node connectivity',
    ];

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function build(array $query = []): array
    {
        $hasTable = Schema::hasTable('server_node_launches');
        $filters = $this->filters($query);

        $stats = [
            'total' => 0,
            'running' => 0,
            'completed' => 0,
            'failed' => 0,
            'queued' => 0,
        ];
        $rows = [];
        $pagination = [
            'page' => 1,
            'perPage' => $filters['perPage'],
            'total' => 0,
            'lastPage' => 1,
            'from' => 0,
            'to' => 0,
        ];
        $serverOptions = [];

        if ($hasTable) {
            $stats = $this->stats();

            $paginator = $this->sorted($this->filteredQuery($filters), $filters)
                ->with(['serverNode:id,uuid,name,url,region,internal_ip', 'gym:id,name,slug', 'requestedBy:id,name,email'])
                ->paginate($filters['perPage'], ['*'], 'page', $filters['page']);

            $rows = collect($paginator->items())
                ->map(fn (ServerNodeLaunch $launch): array => $this->presentLaunch($launch))
                ->values()
                ->all();

            $pagination = [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => max(1, $paginator->lastPage()),
                'from' => (int) ($paginator->firstItem() ?? 0),
                'to' => (int) ($paginator->lastItem() ?? 0),
            ];

            $serverOptions = $this->serverOptions();
        }

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'tableMissing' => ! $hasTable,
            'stats' => $stats,
            'launches' => $rows,
            'pagination' => $pagination,
            'filters' => $filters,
            'options' => [
                'statuses' => $this->optionList(self::STATUS_OPTIONS),
                'servers' => $serverOptions,
                'ranges' => $this->optionList(self::RANGE_OPTIONS),
                'sources' => $this->optionList(self::SOURCE_OPTIONS),
                'perPage' => self::PER_PAGE_OPTIONS,
                'stepLabels' => self::STEP_LABELS,
            ],
            'urls' => [
                'data' => route('admin.servers.launches.data'),
                'export' => route('admin.servers.launches.export'),
                'launchCreate' => route('admin.servers.launch.create'),
                'serversIndex' => route('admin.servers.index'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * Rows for the CSV export: the current filters, all pages, capped.
     *
     * @param array<string, mixed> $query
     * @return array{rows: array<int, array<string, mixed>>, truncated: bool}
     */
    public function exportRows(array $query = []): array
    {
        if (! Schema::hasTable('server_node_launches')) {
            return ['rows' => [], 'truncated' => false];
        }

        $filters = $this->filters($query);

        $launches = $this->sorted($this->filteredQuery($filters), $filters)
            ->with(['serverNode:id,uuid,name,url,region,internal_ip', 'gym:id,name,slug', 'requestedBy:id,name,email'])
            ->limit(self::EXPORT_LIMIT + 1)
            ->get();

        $truncated = $launches->count() > self::EXPORT_LIMIT;

        return [
            'rows' => $launches
                ->take(self::EXPORT_LIMIT)
                ->map(fn (ServerNodeLaunch $launch): array => $this->presentLaunch($launch))
                ->values()
                ->all(),
            'truncated' => $truncated,
        ];
    }

    /**
     * Normalised, validated filter set. Unknown values fall back to defaults
     * so a hand-edited query string can never break the page.
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function filters(array $query): array
    {
        // Every filter is one plain value. ?server[]=x arrives as an array and
        // used to hit a string cast and answer with a 500.
        $query = array_filter($query, static fn (mixed $value): bool => $value === null || is_scalar($value));

        $range = $this->validOption($query['range'] ?? null, array_keys(self::RANGE_OPTIONS)) ?? 'all';
        $from = $this->validDate($query['from'] ?? null);
        $to = $this->validDate($query['to'] ?? null);

        if ($range !== 'custom') {
            $from = null;
            $to = null;
        }

        $perPage = (int) ($query['per_page'] ?? self::DEFAULT_PER_PAGE);
        if (! in_array($perPage, self::PER_PAGE_OPTIONS, true)) {
            $perPage = self::DEFAULT_PER_PAGE;
        }

        $server = trim((string) ($query['server'] ?? ''));
        if ($server !== 'none' && ! ctype_digit($server)) {
            $server = '';
        }

        $sort = $this->validOption($query['sort'] ?? null, self::SORT_OPTIONS) ?? 'started_at';
        $dir = strtolower((string) ($query['dir'] ?? 'desc')) === 'asc' ? 'asc' : 'desc';

        return [
            'q' => mb_substr(trim((string) ($query['q'] ?? '')), 0, 120),
            'status' => $this->validOption($query['status'] ?? null, array_keys(self::STATUS_OPTIONS)),
            'server' => $server,
            'source' => $this->validOption($query['source'] ?? null, array_keys(self::SOURCE_OPTIONS)),
            'range' => $range,
            'from' => $from,
            'to' => $to,
            'sort' => $sort,
            'dir' => $dir,
            'page' => max(1, (int) ($query['page'] ?? 1)),
            'perPage' => $perPage,
        ];
    }

    /**
     * @return array{total: int, running: int, completed: int, failed: int, queued: int}
     */
    private function stats(): array
    {
        $counts = ServerNodeLaunch::query()
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->mapWithKeys(fn ($count, $status): array => [(string) $status => (int) $count])
            ->all();

        $queued = $counts[ServerNodeLaunch::STATUS_PENDING] ?? 0;
        $running = $counts[ServerNodeLaunch::STATUS_RUNNING] ?? 0;
        $completed = $counts[ServerNodeLaunch::STATUS_SUCCEEDED] ?? 0;
        $failed = $counts[ServerNodeLaunch::STATUS_FAILED] ?? 0;

        return [
            'total' => array_sum($counts),
            // In-flight launches: queued ones are waiting for a worker and
            // running ones are mid-provisioning; both count as "running" work.
            'running' => $queued + $running,
            'completed' => $completed,
            'failed' => $failed,
            'queued' => $queued,
        ];
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function filteredQuery(array $filters): Builder
    {
        $query = ServerNodeLaunch::query();

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        if ($filters['server'] === 'none') {
            $query->whereNull('server_node_id');
        } elseif ($filters['server'] !== '') {
            $query->where('server_node_id', (int) $filters['server']);
        }

        if ($filters['source'] === 'auto') {
            $query->whereNotNull('gym_id');
        } elseif ($filters['source'] === 'manual') {
            $query->whereNull('gym_id');
        }

        [$from, $to] = $this->rangeBounds($filters);
        if ($from !== null) {
            $query->where('created_at', '>=', $from);
        }
        if ($to !== null) {
            $query->where('created_at', '<=', $to);
        }

        $term = $filters['q'];
        if ($term !== '') {
            $query->where(function (Builder $inner) use ($term): void {
                $numeric = ltrim($term, '#');
                if (ctype_digit($numeric)) {
                    $inner->orWhere('id', (int) $numeric);
                }

                $like = '%'.str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $term).'%';
                $inner->orWhere('uuid', 'like', $like)
                    ->orWhere('request_payload->name', 'like', $like)
                    ->orWhere('request_payload->node_subdomain', 'like', $like)
                    ->orWhere('request_payload->region', 'like', $like)
                    ->orWhere('vultr_instance_ip', 'like', $like)
                    ->orWhere('vultr_instance_id', 'like', $like)
                    ->orWhere('current_step', 'like', $like)
                    ->orWhereHas('serverNode', function (Builder $node) use ($like): void {
                        $node->where('name', 'like', $like)->orWhere('url', 'like', $like);
                    })
                    ->orWhereHas('gym', function (Builder $gym) use ($like): void {
                        $gym->where('name', 'like', $like);
                    });
            });
        }

        return $query;
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{0: ?CarbonImmutable, 1: ?CarbonImmutable}
     */
    private function rangeBounds(array $filters): array
    {
        $now = CarbonImmutable::now();

        return match ($filters['range']) {
            '7d' => [$now->subDays(7), null],
            '30d' => [$now->subDays(30), null],
            '90d' => [$now->subDays(90), null],
            'custom' => [
                $filters['from'] !== null ? CarbonImmutable::parse($filters['from'])->startOfDay() : null,
                $filters['to'] !== null ? CarbonImmutable::parse($filters['to'])->endOfDay() : null,
            ],
            default => [null, null],
        };
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function sorted(Builder $query, array $filters): Builder
    {
        $dir = $filters['dir'];

        return match ($filters['sort']) {
            'id' => $query->orderBy('id', $dir),
            'progress' => $query->orderBy('progress_percent', $dir)->orderBy('id', 'desc'),
            'status' => $query->orderBy('status', $dir)->orderBy('id', 'desc'),
            'duration' => $query
                ->orderByRaw(
                    'CASE WHEN started_at IS NULL THEN 1 ELSE 0 END ASC, '
                    .'TIMESTAMPDIFF(SECOND, started_at, COALESCE(finished_at, failed_at, NOW())) '.($dir === 'asc' ? 'ASC' : 'DESC')
                )
                ->orderBy('id', 'desc'),
            // Queued launches have no started_at yet; keep them with the newest.
            default => $query
                ->orderByRaw('COALESCE(started_at, created_at) '.($dir === 'asc' ? 'ASC' : 'DESC'))
                ->orderBy('id', $dir),
        };
    }

    /**
     * @return array<int, array{value: string, label: string, count: int}>
     */
    private function serverOptions(): array
    {
        $counts = ServerNodeLaunch::query()
            ->selectRaw('server_node_id, COUNT(*) as aggregate_count')
            ->groupBy('server_node_id')
            ->pluck('aggregate_count', 'server_node_id');

        $nodeIds = $counts->keys()->filter(fn ($id): bool => $id !== null)->map(fn ($id): int => (int) $id)->all();
        $nodes = $nodeIds === []
            ? collect()
            : ServerNode::query()->whereIn('id', $nodeIds)->orderBy('name')->get(['id', 'name']);

        $options = $nodes
            ->map(fn (ServerNode $node): array => [
                'value' => (string) $node->id,
                'label' => (string) $node->name,
                'count' => (int) ($counts[$node->id] ?? 0),
            ])
            ->values()
            ->all();

        $unassigned = (int) ($counts[null] ?? $counts[''] ?? 0);
        if ($unassigned > 0) {
            $options[] = ['value' => 'none', 'label' => 'No node yet', 'count' => $unassigned];
        }

        return $options;
    }

    /**
     * @return array<string, mixed>
     */
    public function presentLaunch(ServerNodeLaunch $launch): array
    {
        $request = is_array($launch->request_payload) ? $launch->request_payload : [];
        $node = $launch->serverNode;

        $name = $this->trimOrNull($request['name'] ?? null) ?? $node?->name ?? ('Launch #'.$launch->id);
        $subdomain = $this->trimOrNull($request['node_subdomain'] ?? null);
        $region = $this->trimOrNull($request['region'] ?? null) ?? $node?->region;
        $vultrRegion = $this->trimOrNull($request['vultr_region'] ?? null);
        $vultrPlan = $this->trimOrNull($request['vultr_plan'] ?? null);

        $host = null;
        if ($node?->url) {
            $host = parse_url((string) $node->url, PHP_URL_HOST) ?: null;
        }

        $endedAt = $launch->finished_at ?? $launch->failed_at;
        $durationSeconds = null;
        if ($launch->started_at !== null) {
            $end = $endedAt ?? ($launch->isInFlight() ? now() : ($launch->updated_at ?? now()));
            $durationSeconds = max(0, $launch->started_at->diffInSeconds($end, false));
            $durationSeconds = (int) round($durationSeconds);
        }

        $step = $this->trimOrNull($launch->current_step);
        $status = (string) $launch->status;
        $isAuto = $launch->gym_id !== null || ($request['source'] ?? null) === 'gym_auto_launch';

        return [
            'id' => (int) $launch->id,
            'uuid' => (string) $launch->uuid,
            'status' => $status,
            'statusLabel' => self::STATUS_OPTIONS[$status] ?? ucfirst($status),
            'isInFlight' => $launch->isInFlight(),
            'progressPercent' => max(0, min(100, (int) $launch->progress_percent)),
            'currentStep' => $step,
            'currentStepLabel' => $step !== null ? (self::STEP_LABELS[$step] ?? $this->humanize($step)) : null,
            'message' => $this->trimOrNull($launch->message),
            'errorMessage' => $launch->error_message !== null && trim((string) $launch->error_message) !== ''
                ? mb_substr(trim((string) $launch->error_message), 0, 300)
                : null,
            'node' => [
                'name' => $name,
                'subdomain' => $subdomain,
                'region' => $region,
                'vultrRegion' => $vultrRegion,
                'vultrPlan' => $vultrPlan,
            ],
            'server' => $node !== null ? [
                'id' => (int) $node->id,
                'uuid' => (string) $node->uuid,
                'name' => (string) $node->name,
                'host' => $host,
                'url' => (string) $node->url,
                'showUrl' => route('admin.servers.show', $node),
            ] : null,
            'vultr' => [
                'instanceId' => $this->trimOrNull($launch->vultr_instance_id),
                'ip' => $this->trimOrNull($launch->vultr_instance_ip),
            ],
            'source' => $isAuto ? 'auto' : 'manual',
            'gym' => $launch->gym !== null ? [
                'id' => (int) $launch->gym->id,
                'name' => (string) $launch->gym->name,
                'url' => route('admin.gyms.show', $launch->gym),
            ] : null,
            'requestedBy' => $launch->requestedBy !== null ? [
                'id' => (int) $launch->requestedBy->id,
                'name' => (string) $launch->requestedBy->name,
                'email' => (string) $launch->requestedBy->email,
            ] : null,
            'createdAt' => $launch->created_at?->toIso8601String(),
            'startedAt' => $launch->started_at?->toIso8601String(),
            'endedAt' => $endedAt?->toIso8601String(),
            'updatedAt' => $launch->updated_at?->toIso8601String(),
            'durationSeconds' => $durationSeconds,
            'canRetry' => $status === ServerNodeLaunch::STATUS_FAILED,
            'canCleanup' => $status !== ServerNodeLaunch::STATUS_SUCCEEDED,
            'urls' => [
                'show' => route('admin.servers.launches.show', $launch),
                'status' => route('admin.servers.launches.status', $launch),
                'retry' => route('admin.servers.launches.retry', $launch),
                'cleanup' => route('admin.servers.launches.cleanup', $launch),
            ],
        ];
    }

    /**
     * @param array<string, string> $map
     * @return array<int, array{value: string, label: string}>
     */
    private function optionList(array $map): array
    {
        return collect($map)
            ->map(fn (string $label, string $value): array => ['value' => $value, 'label' => $label])
            ->values()
            ->all();
    }

    /**
     * @param array<int, string> $allowed
     */
    private function validOption(mixed $value, array $allowed): ?string
    {
        $value = is_string($value) ? trim($value) : '';

        return $value !== '' && in_array($value, $allowed, true) ? $value : null;
    }

    private function validDate(mixed $value): ?string
    {
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)?->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }

    private function humanize(string $value): string
    {
        return ucfirst(str_replace(['_', '-'], ' ', $value));
    }

    private function trimOrNull(mixed $value): ?string
    {
        if (! is_scalar($value)) {
            return null;
        }
        $value = trim((string) $value);

        return $value === '' ? null : $value;
    }
}
