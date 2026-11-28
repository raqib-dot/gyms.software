<?php

namespace App\Services;

use App\Models\ServerNode;
use App\Models\ServerNodeLaunch;
use App\Models\User;
use Illuminate\Support\Facades\Schema;

/**
 * Everything the React edit-node page (/admin/servers/{id}/edit) needs, in one JSON blob.
 */
class ServerNodeEditPayload
{
    /**
     * Cluster regions the tenant-placement code already understands, in the order they
     * should appear. Regions found on existing nodes are appended so nothing gets hidden.
     */
    private const KNOWN_REGIONS = [
        'eu-west',
        'eu-central',
        'eu-north',
        'us-east',
        'us-central',
        'us-west',
        'na-south',
        'sa-east',
        'sa-west',
        'ap-south',
        'ap-southeast',
        'ap-northeast',
        'me-west',
        'af-south',
    ];

    /**
     * @return array<string, mixed>
     */
    public function build(ServerNode $server): array
    {
        $server->loadMissing(['creator:id,name,email', 'updater:id,name,email']);

        $stats = is_array($server->stats) ? $server->stats : [];
        $heartbeatInterval = max(30, (int) config('cluster.heartbeat_interval', 60));
        $staleAfter = max($heartbeatInterval, (int) config('cluster.heartbeat_stale_after', 135));
        $lastHeartbeat = $server->last_heartbeat_at;
        $secondsSince = $lastHeartbeat?->diffInSeconds(now());

        return [
            'generatedAt' => now()->toIso8601String(),
            'timezone' => (string) config('app.timezone', 'UTC'),
            'node' => [
                'id' => (int) $server->id,
                'uuid' => (string) $server->uuid,
                'name' => (string) $server->name,
                'url' => (string) $server->url,
                'region' => $this->trimOrNull($server->region),
                'status' => (string) $server->status,
                'healthStatus' => (string) ($server->health_status ?? 'unknown'),
                'isAdmin' => (bool) $server->is_admin_node,
                'isDefaultAssignment' => (bool) $server->is_default_assignment,
                'maxTenants' => $server->max_tenants !== null ? (int) $server->max_tenants : null,
                'requestTimeoutSeconds' => $server->request_timeout_seconds !== null ? (int) $server->request_timeout_seconds : null,
                'retryAttempts' => $server->retry_attempts !== null ? (int) $server->retry_attempts : null,
                'rateLimitPerMinute' => $server->rate_limit_per_minute !== null ? (int) $server->rate_limit_per_minute : null,
                'dataCenter' => $this->trimOrNull($server->data_center),
                'availabilityZone' => $this->trimOrNull($server->availability_zone),
                'internalIp' => $this->trimOrNull($server->internal_ip),
                'tags' => $this->normalizeTags($server->tags),
                'notes' => $server->notes !== null && trim((string) $server->notes) !== '' ? (string) $server->notes : '',
                'tenants' => (int) $server->gyms()->count(),
            ],
            'defaults' => [
                'requestTimeoutSeconds' => ServerNode::DEFAULT_REQUEST_TIMEOUT_SECONDS,
                'retryAttempts' => ServerNode::DEFAULT_RETRY_ATTEMPTS,
            ],
            'heartbeat' => [
                'interval' => $heartbeatInterval,
                'staleAfter' => $staleAfter,
                'lastAt' => $lastHeartbeat?->toIso8601String(),
                'secondsSince' => $secondsSince !== null ? (int) $secondsSince : null,
                'isCurrent' => $secondsSince !== null && $secondsSince <= $heartbeatInterval,
                'isStale' => $secondsSince === null || $secondsSince > $staleAfter,
                'isLocal' => (bool) $server->is_admin_node,
            ],
            'system' => [
                'createdAt' => $server->created_at?->toIso8601String(),
                'updatedAt' => $server->updated_at?->toIso8601String(),
                'createdBy' => $this->userSummary($server->creator),
                'updatedBy' => $this->userSummary($server->updater),
                'phpVersion' => is_string($stats['php_version'] ?? null) ? $stats['php_version'] : null,
                'laravelVersion' => is_string($stats['laravel_version'] ?? null) ? $stats['laravel_version'] : null,
                'environment' => is_string($stats['app_env'] ?? null) && trim($stats['app_env']) !== '' ? strtolower(trim($stats['app_env'])) : null,
                'statsAt' => is_string($stats['timestamp'] ?? null) ? $stats['timestamp'] : null,
            ],
            'launch' => $this->latestLaunchSummary($server),
            'options' => [
                'regions' => $this->regionOptions($server),
                'statuses' => [
                    ['value' => 'active', 'label' => 'Active', 'tone' => 'green'],
                    ['value' => 'maintenance', 'label' => 'Maintenance', 'tone' => 'amber'],
                    ['value' => 'offline', 'label' => 'Offline', 'tone' => 'rose'],
                ],
            ],
            'limits' => [
                'notesMax' => 2000,
                'tagsMax' => 12,
                'tagLength' => 30,
            ],
            'urls' => [
                'index' => route('admin.servers.index'),
                'show' => route('admin.servers.show', $server),
                'update' => route('admin.servers.update', $server),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * Everything the React register-node page (/admin/servers/create) needs.
     *
     * @return array<string, mixed>
     */
    public function buildForCreate(string $suggestedUuid): array
    {
        return [
            'generatedAt' => now()->toIso8601String(),
            'node' => [
                'uuid' => $suggestedUuid,
                'name' => '',
                'url' => '',
                'region' => null,
                'status' => 'active',
                'isAdmin' => false,
                'isDefaultAssignment' => false,
                'maxTenants' => null,
                'requestTimeoutSeconds' => null,
                'retryAttempts' => null,
                'rateLimitPerMinute' => null,
                'dataCenter' => null,
                'availabilityZone' => null,
                'internalIp' => null,
                'tags' => [],
                'notes' => '',
                'tenants' => 0,
            ],
            'defaults' => [
                'requestTimeoutSeconds' => ServerNode::DEFAULT_REQUEST_TIMEOUT_SECONDS,
                'retryAttempts' => ServerNode::DEFAULT_RETRY_ATTEMPTS,
            ],
            'heartbeat' => [
                'interval' => max(30, (int) config('cluster.heartbeat_interval', 60)),
            ],
            'options' => [
                'regions' => $this->regionOptions(null),
                'statuses' => [
                    ['value' => 'active', 'label' => 'Active', 'tone' => 'green'],
                ],
            ],
            'limits' => [
                'notesMax' => 2000,
                'tagsMax' => 12,
                'tagLength' => 30,
            ],
            'urls' => [
                'index' => route('admin.servers.index'),
                'store' => route('admin.servers.store'),
                'launchCreate' => route('admin.servers.launch.create'),
            ],
            'csrf' => csrf_token(),
        ];
    }

    /**
     * @return array<int, array{value: string, label: string}>
     */
    private function regionOptions(?ServerNode $server): array
    {
        $values = self::KNOWN_REGIONS;

        $existing = ServerNode::query()
            ->whereNotNull('region')
            ->where('region', '!=', '')
            ->distinct()
            ->orderBy('region')
            ->pluck('region')
            ->map(fn ($region): string => strtolower(trim((string) $region)))
            ->filter()
            ->all();

        foreach ($existing as $region) {
            if (! in_array($region, $values, true)) {
                $values[] = $region;
            }
        }

        $current = $server ? $this->trimOrNull($server->region) : null;
        if ($current !== null && ! in_array(strtolower($current), $values, true)) {
            $values[] = strtolower($current);
        }

        return array_map(fn (string $region): array => [
            'value' => $region,
            'label' => $region,
        ], $values);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function latestLaunchSummary(ServerNode $server): ?array
    {
        if (! Schema::hasTable('server_node_launches')) {
            return null;
        }

        $launch = ServerNodeLaunch::query()
            ->where('server_node_id', $server->id)
            ->latest('id')
            ->first(['id', 'status', 'request_payload', 'vultr_instance_ip', 'finished_at']);

        if (! $launch) {
            return null;
        }

        $request = is_array($launch->request_payload) ? $launch->request_payload : [];

        return [
            'id' => (int) $launch->id,
            'status' => (string) $launch->status,
            'vultrRegion' => $this->trimOrNull($request['region'] ?? null),
            'publicIp' => $this->trimOrNull($launch->vultr_instance_ip),
            'finishedAt' => $launch->finished_at?->toIso8601String(),
        ];
    }

    /**
     * @return array{id: int, name: string, email: string}|null
     */
    private function userSummary(?User $user): ?array
    {
        if (! $user) {
            return null;
        }

        return [
            'id' => (int) $user->id,
            'name' => (string) ($user->name ?: $user->email),
            'email' => (string) $user->email,
        ];
    }

    /**
     * @return array<int, string>
     */
    private function normalizeTags(mixed $tags): array
    {
        if (! is_array($tags)) {
            return [];
        }

        $clean = [];
        foreach ($tags as $tag) {
            if (! is_scalar($tag)) {
                continue;
            }
            $value = trim((string) $tag);
            if ($value === '' || in_array($value, $clean, true)) {
                continue;
            }
            $clean[] = $value;
        }

        return $clean;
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
