<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\ClusterSyncJob;
use App\Models\ServerNode;
use App\Services\ClusterSyncJobService;
use App\Services\ServerConnector;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Schema;
use Illuminate\View\View;

class AdminClusterSyncJobController extends Controller
{
    use ReadsScalarQueryInput;

    private const PER_PAGE = 15;

    /** Analysis rows fetched for sparklines/performance; newest first. */
    private const ANALYSIS_ROW_LIMIT = 20000;

    public function index(Request $request): View
    {
        $this->authorizeSoftwareAdmin($request);

        return view('admin.cluster-sync-jobs.index', [
            'syncQueuePayload' => $this->buildPayload($request, includeRemote: true),
        ]);
    }

    /**
     * JSON payload the React page fetches for filtering and refreshes.
     * Remote client-node queue checks are HTTP calls, so they only run
     * when the client explicitly asks (initial load / manual refresh).
     */
    public function data(Request $request): JsonResponse
    {
        $this->authorizeSoftwareAdmin($request);

        return response()->json(
            $this->buildPayload($request, includeRemote: $request->boolean('remote'))
        );
    }

    /**
     * Put a job back in the queue as due-now. Failed jobs get one extra
     * attempt allowance so the processor does not immediately re-fail them.
     */
    public function retry(Request $request, ClusterSyncJob $job): JsonResponse
    {
        $this->authorizeSoftwareAdmin($request);

        if ($job->status === ClusterSyncJob::STATUS_DELIVERED) {
            return response()->json([
                'success' => false,
                'message' => 'Delivered jobs cannot be retried.',
            ], 422);
        }

        // Saved with the password or secrets taken out: sending it would set
        // them to the text "[REDACTED]" on the node.
        if (ClusterSyncJobService::jobHoldsRedactedCopy($job)) {
            return response()->json([
                'success' => false,
                'message' => 'This job was saved without its passwords and secrets, so it cannot be sent again. Make the change again where it was first made.',
            ], 422);
        }

        // Stopped on purpose, usually because a newer change replaced it.
        // Sending it again would be stopped the same way.
        if (ClusterSyncJobService::wasSkippedOnPurpose($job)) {
            return response()->json([
                'success' => false,
                'message' => 'This job was not sent on purpose, so it cannot be sent again. The reason is shown with the job.',
            ], 422);
        }

        if ((int) $job->attempts >= (int) $job->max_attempts) {
            $job->max_attempts = (int) $job->attempts + 1;
        }

        $job->status = ClusterSyncJob::STATUS_PENDING;
        $job->next_attempt_at = now();
        $job->save();

        return response()->json(['success' => true]);
    }

    private function authorizeSoftwareAdmin(Request $request): void
    {
        if (!$request->user()?->isSoftwareAdmin()) {
            abort(403, 'Unauthorized access.');
        }
    }

    /**
     * Everything the React sync queue page needs, in one payload.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(Request $request, bool $includeRemote): array
    {
        $hasTable = Schema::hasTable('cluster_sync_jobs');

        $filters = [
            'q' => trim($this->scalarInput($request, 'q', '')),
            'status' => $this->validOption($request->input('status'), [
                ClusterSyncJob::STATUS_PENDING,
                ClusterSyncJob::STATUS_RETRYING,
                ClusterSyncJob::STATUS_FAILED,
                ClusterSyncJob::STATUS_DELIVERED,
            ]),
            'direction' => $this->validOption($request->input('direction'), [
                'admin_to_client',
                'client_to_admin',
            ]),
            'from' => $this->validDate($request->input('from')),
            'to' => $this->validDate($request->input('to')),
        ];

        $counts = [
            'pending' => 0,
            'retrying' => 0,
            'failed' => 0,
            'delivered' => 0,
        ];
        $jobs = [];
        $pagination = [
            'page' => 1,
            'perPage' => self::PER_PAGE,
            'total' => 0,
            'lastPage' => 1,
            'from' => 0,
            'to' => 0,
        ];
        $analysisRows = collect();

        $nodes = ServerNode::query()->orderByDesc('is_admin_node')->orderBy('name')->get();
        $nodesByUuid = $nodes->keyBy(fn (ServerNode $node): string => (string) $node->uuid);
        $adminNode = $nodes->first(fn (ServerNode $node): bool => (bool) $node->is_admin_node);

        if ($hasTable) {
            foreach ($this->statusCounts() as $status => $count) {
                if (array_key_exists($status, $counts)) {
                    $counts[$status] = $count;
                }
            }

            $paginator = $this->filteredQuery($filters)
                ->orderByDesc('id')
                ->paginate(self::PER_PAGE)
                ->withQueryString();

            $jobs = collect($paginator->items())
                ->map(fn (ClusterSyncJob $job): array => $this->presentJob($job, $nodesByUuid, $adminNode))
                ->values()
                ->all();

            $pagination = [
                'page' => $paginator->currentPage(),
                'perPage' => $paginator->perPage(),
                'total' => $paginator->total(),
                'lastPage' => $paginator->lastPage(),
                'from' => (int) ($paginator->firstItem() ?? 0),
                'to' => (int) ($paginator->lastItem() ?? 0),
            ];

            $analysisRows = ClusterSyncJob::query()
                ->where('updated_at', '>=', now()->subDays(14))
                ->orderByDesc('updated_at')
                ->limit(self::ANALYSIS_ROW_LIMIT)
                ->get(['status', 'created_at', 'updated_at', 'delivered_at']);
        }

        $remote = $includeRemote ? $this->fetchRemoteQueueSummaries($nodes) : [];

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'tableMissing' => !$hasTable,
            'counts' => $counts,
            'total' => array_sum($counts),
            'sparklines' => $this->buildSparklines($analysisRows),
            'jobs' => $jobs,
            'pagination' => $pagination,
            'filters' => $filters,
            'performance' => $this->buildPerformanceWindows($analysisRows),
            'nodes' => $nodes
                ->map(fn (ServerNode $node): array => $this->presentNode($node, $remote))
                ->values()
                ->all(),
            'remoteChecked' => $includeRemote,
            'urls' => [
                'data' => route('admin.cluster-sync-jobs.data'),
                'serversIndex' => route('admin.servers.index'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * @return array<string, int>
     */
    private function statusCounts(): array
    {
        return ClusterSyncJob::query()
            ->selectRaw('status, COUNT(*) as aggregate_count')
            ->groupBy('status')
            ->pluck('aggregate_count', 'status')
            ->mapWithKeys(fn ($count, $status): array => [(string) $status => (int) $count])
            ->all();
    }

    /**
     * @param array{q: string, status: ?string, direction: ?string, from: ?string, to: ?string} $filters
     */
    private function filteredQuery(array $filters): \Illuminate\Database\Eloquent\Builder
    {
        $query = ClusterSyncJob::query();

        if ($filters['status'] !== null) {
            $query->where('status', $filters['status']);
        }

        if ($filters['direction'] !== null) {
            $query->where('direction', $filters['direction']);
        }

        if ($filters['from'] !== null) {
            $query->whereDate('created_at', '>=', $filters['from']);
        }

        if ($filters['to'] !== null) {
            $query->whereDate('created_at', '<=', $filters['to']);
        }

        $term = $filters['q'];
        if ($term !== '') {
            $query->where(function ($inner) use ($term): void {
                $numeric = ltrim($term, '#');
                if (ctype_digit($numeric)) {
                    $inner->orWhere('id', (int) $numeric);
                }

                $like = '%'.str_replace(['%', '_'], ['\\%', '\\_'], $term).'%';
                $inner->orWhere('event_type', 'like', $like)
                    ->orWhere('endpoint', 'like', $like)
                    ->orWhere('idempotency_key', 'like', $like)
                    ->orWhere('target_url', 'like', $like)
                    ->orWhere('uuid', 'like', $like);
            });
        }

        return $query;
    }

    /**
     * @param \Illuminate\Support\Collection<string, ServerNode> $nodesByUuid
     * @return array<string, mixed>
     */
    private function presentJob(ClusterSyncJob $job, Collection $nodesByUuid, ?ServerNode $adminNode): array
    {
        $targetNode = null;
        if ($job->target_kind === ClusterSyncJob::TARGET_ADMIN) {
            $targetNode = $adminNode;
        } elseif (is_string($job->target_node_uuid) && $job->target_node_uuid !== '') {
            $targetNode = $nodesByUuid->get($job->target_node_uuid);
        }

        $targetUrl = trim((string) $job->target_url);
        if ($targetUrl === '' && $targetNode !== null) {
            $targetUrl = (string) $targetNode->url;
        }

        $nodeName = $targetNode?->name;
        if ($nodeName === null && $job->target_kind === ClusterSyncJob::TARGET_ADMIN) {
            $nodeName = 'Admin Node';
        }

        $payload = is_array($job->payload) ? $job->payload : [];
        // Account syncs carry the owner's password hash; the page never shows it.
        if (array_key_exists('password_hash', $payload)) {
            $payload['password_hash'] = '[hidden]';
        }
        $payloadJson = json_encode($payload, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
        if (is_string($payloadJson) && mb_strlen($payloadJson) > 6000) {
            $payloadJson = mb_substr($payloadJson, 0, 6000)."\n… truncated";
        }

        return [
            'id' => (int) $job->id,
            'uuid' => (string) $job->uuid,
            'eventType' => (string) $job->event_type,
            'subtitle' => $this->payloadSubtitle($payload),
            'direction' => (string) $job->direction,
            'status' => (string) $job->status,
            'attempts' => (int) $job->attempts,
            'maxAttempts' => (int) $job->max_attempts,
            'idempotencyKey' => (string) ($job->idempotency_key ?? ''),
            'method' => (string) $job->method,
            'endpoint' => (string) $job->endpoint,
            'nodeName' => $nodeName,
            'nodeUrl' => $targetUrl !== '' ? $targetUrl : null,
            'lastError' => is_string($job->last_error) && $job->last_error !== ''
                ? mb_substr($job->last_error, 0, 500)
                : null,
            'lastHttpStatus' => $job->last_http_status !== null ? (int) $job->last_http_status : null,
            'createdAt' => $job->created_at?->toIso8601String(),
            'updatedAt' => $job->updated_at?->toIso8601String(),
            'nextAttemptAt' => $job->next_attempt_at?->toIso8601String(),
            'lastAttemptAt' => $job->last_attempt_at?->toIso8601String(),
            'deliveredAt' => $job->delivered_at?->toIso8601String(),
            'payloadJson' => is_string($payloadJson) ? $payloadJson : '{}',
            'canRetry' => $job->status !== ClusterSyncJob::STATUS_DELIVERED
                && ! ClusterSyncJobService::jobHoldsRedactedCopy($job)
                && ! ClusterSyncJobService::wasSkippedOnPurpose($job),
            'retryUrl' => route('admin.cluster-sync-jobs.retry', $job),
        ];
    }

    /**
     * Best-effort human label pulled from the job payload (gym/user name etc.).
     *
     * @param array<mixed> $payload
     */
    private function payloadSubtitle(array $payload): ?string
    {
        foreach (['name', 'gym_name', 'title', 'subject', 'email'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return mb_substr(trim($value), 0, 80);
            }
        }

        $gym = $payload['gym'] ?? null;
        if (is_array($gym) && is_string($gym['name'] ?? null) && trim($gym['name']) !== '') {
            return mb_substr(trim($gym['name']), 0, 80);
        }

        return null;
    }

    /**
     * 24 hourly buckets per status over the last day, oldest bucket first.
     *
     * @param \Illuminate\Support\Collection<int, ClusterSyncJob> $rows
     * @return array<string, array<int, int>>
     */
    private function buildSparklines(Collection $rows): array
    {
        $series = [
            'pending' => array_fill(0, 24, 0),
            'retrying' => array_fill(0, 24, 0),
            'failed' => array_fill(0, 24, 0),
            'delivered' => array_fill(0, 24, 0),
        ];

        $now = CarbonImmutable::now();
        $start = $now->subHours(24);

        foreach ($rows as $row) {
            $status = (string) $row->status;
            if (!array_key_exists($status, $series) || $row->updated_at === null) {
                continue;
            }

            $updated = CarbonImmutable::parse($row->updated_at);
            if ($updated->lessThan($start) || $updated->greaterThan($now)) {
                continue;
            }

            $bucket = min(23, (int) floor($start->diffInSeconds($updated) / 3600));
            $series[$status][$bucket]++;
        }

        return $series;
    }

    /**
     * Success rate / avg processing time / processed volume for the 1h, 6h,
     * 24h and 7d windows, each with a delta vs the preceding equal window.
     *
     * @param \Illuminate\Support\Collection<int, ClusterSyncJob> $rows
     * @return array<int, array<string, mixed>>
     */
    private function buildPerformanceWindows(Collection $rows): array
    {
        $now = CarbonImmutable::now();
        $windows = [
            ['key' => '1h', 'label' => '1H', 'hours' => 1],
            ['key' => '6h', 'label' => '6H', 'hours' => 6],
            ['key' => '24h', 'label' => '24H', 'hours' => 24],
            ['key' => '7d', 'label' => '7D', 'hours' => 168],
        ];

        $terminalRows = $rows
            ->filter(fn (ClusterSyncJob $row): bool => in_array((string) $row->status, [
                ClusterSyncJob::STATUS_DELIVERED,
                ClusterSyncJob::STATUS_FAILED,
            ], true))
            ->map(function (ClusterSyncJob $row) use ($now): ?array {
                $finishedAtRaw = $row->status === ClusterSyncJob::STATUS_DELIVERED
                    ? ($row->delivered_at ?? $row->updated_at)
                    : $row->updated_at;
                if ($finishedAtRaw === null) {
                    return null;
                }

                $finishedAt = CarbonImmutable::parse($finishedAtRaw);
                $seconds = null;
                if ($row->status === ClusterSyncJob::STATUS_DELIVERED && $row->created_at !== null && $row->delivered_at !== null) {
                    $seconds = max(0, CarbonImmutable::parse($row->created_at)->diffInSeconds($row->delivered_at));
                }

                return [
                    'delivered' => $row->status === ClusterSyncJob::STATUS_DELIVERED,
                    'ageSeconds' => $finishedAt->diffInSeconds($now),
                    'processingSeconds' => $seconds,
                ];
            })
            ->filter()
            ->values();

        $metricsFor = function (int $minAge, int $maxAge) use ($terminalRows): array {
            $slice = $terminalRows->filter(
                fn (array $row): bool => $row['ageSeconds'] >= $minAge && $row['ageSeconds'] < $maxAge
            );
            $processed = $slice->count();
            $delivered = $slice->where('delivered', true)->count();
            $durations = $slice->pluck('processingSeconds')->filter(fn ($value) => $value !== null);

            return [
                'processed' => $processed,
                'delivered' => $delivered,
                'failed' => $processed - $delivered,
                'successRate' => $processed > 0 ? round(($delivered / $processed) * 100, 1) : null,
                'avgSeconds' => $durations->isNotEmpty() ? round((float) $durations->avg(), 2) : null,
            ];
        };

        return array_map(function (array $window) use ($metricsFor): array {
            $seconds = $window['hours'] * 3600;
            $current = $metricsFor(0, $seconds);
            $previous = $metricsFor($seconds, $seconds * 2);

            $delta = fn (?float $currentValue, ?float $previousValue): ?float => (
                $currentValue !== null && $previousValue !== null
                    ? round($currentValue - $previousValue, 2)
                    : null
            );

            return [
                'key' => $window['key'],
                'label' => $window['label'],
                ...$current,
                'deltas' => [
                    'processed' => $current['processed'] - $previous['processed'],
                    'successRate' => $delta($current['successRate'], $previous['successRate']),
                    'avgSeconds' => $delta($current['avgSeconds'], $previous['avgSeconds']),
                ],
            ];
        }, $windows);
    }

    /**
     * @param array<int, array<string, mixed>> $remote keyed by server node id
     * @return array<string, mixed>
     */
    private function presentNode(ServerNode $node, array $remote): array
    {
        $staleAfter = max(
            (int) config('cluster.heartbeat_interval', 60),
            (int) config('cluster.heartbeat_stale_after', 135),
        );
        $isStale = !$node->is_admin_node
            && ($node->last_heartbeat_at === null || $node->last_heartbeat_at->diffInSeconds(now()) > $staleAfter);

        if ($node->status === 'maintenance' || $node->health_status === 'draining') {
            $state = 'maintenance';
        } elseif (!$node->is_admin_node && ($node->status === 'offline' || $node->health_status === 'unreachable' || $isStale)) {
            $state = 'offline';
        } elseif ($node->health_status === 'degraded') {
            $state = 'degraded';
        } else {
            $state = 'healthy';
        }

        $summary = $remote[$node->id] ?? null;

        return [
            'id' => (int) $node->id,
            'uuid' => (string) $node->uuid,
            'name' => (string) $node->name,
            'url' => (string) $node->url,
            'isAdmin' => (bool) $node->is_admin_node,
            'state' => $state,
            'lastHeartbeatAt' => $node->last_heartbeat_at?->toIso8601String(),
            'queue' => $summary !== null && $summary['ok'] ? $summary['counts'] : null,
            'queueError' => $summary !== null && !$summary['ok'] ? $summary['error'] : null,
            'showUrl' => route('admin.servers.show', $node),
        ];
    }

    /**
     * Ask each active client node for its local queue counts. Keyed by node id.
     *
     * @param \Illuminate\Support\Collection<int, ServerNode> $nodes
     * @return array<int, array<string, mixed>>
     */
    private function fetchRemoteQueueSummaries(Collection $nodes): array
    {
        if ((string) config('cluster.node_role', 'admin') !== 'admin') {
            return [];
        }

        $summaries = [];
        $clientNodes = $nodes->filter(
            fn (ServerNode $node): bool => !$node->is_admin_node && $node->status === 'active'
        );

        // Go through ServerConnector so summary checks behave the same as
        // verify-health checks on proxied node URLs. All nodes are asked at
        // once and each is tried once, so a node that hangs holds the page
        // for one timeout and no longer.
        $responses = app(ServerConnector::class)
            ->getFromNodes($clientNodes, '/api/internal/sync-jobs/summary', retryAttempts: 0);

        foreach ($clientNodes as $node) {
            try {
                $response = $responses[$node->id];
                if ($response instanceof \Throwable) {
                    throw $response;
                }

                if ($response->successful() && (bool) $response->json('success')) {
                    $counts = $response->json('counts');
                    $summaries[$node->id] = [
                        'ok' => true,
                        'counts' => [
                            'pending' => (int) ($counts['pending'] ?? 0),
                            'retrying' => (int) ($counts['retrying'] ?? 0),
                            'failed' => (int) ($counts['failed'] ?? 0),
                            'delivered' => (int) ($counts['delivered'] ?? 0),
                        ],
                        'error' => null,
                    ];
                } else {
                    $summaries[$node->id] = [
                        'ok' => false,
                        'counts' => null,
                        'error' => (string) ($response->json('message') ?? 'Unknown response'),
                    ];
                }
            } catch (\Throwable $e) {
                $summaries[$node->id] = [
                    'ok' => false,
                    'counts' => null,
                    'error' => mb_substr($e->getMessage(), 0, 220),
                ];
            }
        }

        return $summaries;
    }

    /**
     * @param array<int, string> $allowed
     */
    private function validOption(mixed $value, array $allowed): ?string
    {
        // ?status[]=x arrives as an array; treat it as not sent rather than 500.
        $value = is_scalar($value) ? trim((string) $value) : '';

        return in_array($value, $allowed, true) ? $value : null;
    }

    private function validDate(mixed $value): ?string
    {
        // ?from[]=x arrives as an array; treat it as not sent rather than 500.
        $value = is_scalar($value) ? trim((string) $value) : '';
        if ($value === '' || !preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }

        try {
            return CarbonImmutable::createFromFormat('Y-m-d', $value)->format('Y-m-d');
        } catch (\Throwable) {
            return null;
        }
    }
}
