<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class ServerNode extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'name',
        'url',
        'region',
        'api_token_hash',
        'api_token_encrypted',
        'is_admin_node',
        'is_default_assignment',
        'status',
        'health_status',
        'max_tenants',
        'request_timeout_seconds',
        'retry_attempts',
        'rate_limit_per_minute',
        'data_center',
        'availability_zone',
        'internal_ip',
        'tags',
        'last_heartbeat_at',
        'stats',
        'notes',
        'created_by',
        'updated_by',
    ];

    /** Timeout used for admin → node HTTP calls when the node has no override. */
    public const DEFAULT_REQUEST_TIMEOUT_SECONDS = 30;

    /** Retries (after the first attempt) for admin → node HTTP calls when the node has no override. */
    public const DEFAULT_RETRY_ATTEMPTS = 1;

    protected function casts(): array
    {
        return [
            'is_admin_node' => 'boolean',
            'is_default_assignment' => 'boolean',
            'max_tenants' => 'integer',
            'request_timeout_seconds' => 'integer',
            'retry_attempts' => 'integer',
            'rate_limit_per_minute' => 'integer',
            'tags' => 'array',
            'last_heartbeat_at' => 'datetime',
            'stats' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ServerNode $node) {
            if (empty($node->uuid)) {
                $node->uuid = (string) Str::uuid();
            }
        });
    }

    // ==================
    // RELATIONSHIPS
    // ==================

    /**
     * Get all gyms hosted on this server node.
     */
    public function gyms(): HasMany
    {
        return $this->hasMany(Gym::class);
    }

    /**
     * Get all tenant migrations targeting this node.
     */
    public function incomingMigrations(): HasMany
    {
        return $this->hasMany(TenantMigration::class, 'to_node_id');
    }

    /**
     * Get all tenant migrations originating from this node.
     */
    public function outgoingMigrations(): HasMany
    {
        return $this->hasMany(TenantMigration::class, 'from_node_id');
    }

    public function outages(): HasMany
    {
        return $this->hasMany(ServerNodeOutage::class);
    }

    public function launches(): HasMany
    {
        return $this->hasMany(ServerNodeLaunch::class, 'server_node_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function updater(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by');
    }

    // ==================
    // OPERATIONAL SETTINGS
    // ==================

    /**
     * Seconds the admin node waits for this node to answer an HTTP call.
     */
    public function requestTimeoutSeconds(): int
    {
        $value = (int) ($this->request_timeout_seconds ?? 0);

        return $value > 0 ? $value : self::DEFAULT_REQUEST_TIMEOUT_SECONDS;
    }

    /**
     * Retries after the first failed attempt for admin → node HTTP calls.
     */
    public function retryAttempts(): int
    {
        if ($this->retry_attempts === null) {
            return self::DEFAULT_RETRY_ATTEMPTS;
        }

        return max(0, (int) $this->retry_attempts);
    }

    /**
     * Max signed inbound requests per minute accepted from this node (null = unlimited).
     */
    public function rateLimitPerMinute(): ?int
    {
        $value = (int) ($this->rate_limit_per_minute ?? 0);

        return $value > 0 ? $value : null;
    }

    // ==================
    // SCOPES
    // ==================

    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopeAvailable($query)
    {
        return $query->where('status', 'active')
            ->where('health_status', '!=', 'draining')
            ->where('is_admin_node', false);
    }

    public function scopeHealthy($query)
    {
        return $query->whereIn('health_status', ['healthy', 'degraded']);
    }

    public function scopeInRegion($query, string $region)
    {
        return $query->where('region', $region);
    }

    public function scopeDefaultAssignment($query)
    {
        return $query->where('is_default_assignment', true);
    }

    // ==================
    // ACCESSORS
    // ==================

    /**
     * Get the current tenant count from stats or live query.
     */
    public function getCurrentTenantCountAttribute(): int
    {
        return $this->gyms()->count();
    }

    /**
     * Check if this node can accept more tenants.
     *
     * Returns false when admin-controlled status is not active,
     * or when health_status is draining or unreachable.
     */
    public function getCanAcceptTenantsAttribute(): bool
    {
        if ($this->status !== 'active') {
            return false;
        }

        if (in_array($this->health_status, ['draining', 'unreachable'])) {
            return false;
        }

        if ($this->max_tenants === null) {
            return true;
        }

        return $this->current_tenant_count < $this->max_tenants;
    }

    /**
     * Check if the node is online (heartbeat within 3× the interval).
     */
    public function getIsOnlineAttribute(): bool
    {
        if ($this->is_admin_node) {
            return true; // Admin node is always "online" from its own perspective.
        }

        if ($this->last_heartbeat_at === null) {
            return false;
        }

        $threshold = (int) config('cluster.heartbeat_stale_after', (int) config('cluster.heartbeat_interval', 60) * 3);

        return $this->last_heartbeat_at->diffInSeconds(now()) < $threshold;
    }

    /**
     * Whether this node is in draining mode (no new tenants, existing ones work).
     */
    public function getIsDrainingAttribute(): bool
    {
        return $this->health_status === 'draining';
    }

    // ==================
    // METHODS
    // ==================

    /**
     * Verify that a given plain-text API token matches this node's stored hash.
     */
    public function verifyApiToken(string $token): bool
    {
        return Hash::check($token, $this->api_token_hash);
    }

    /**
     * Generate a fresh API token, hash it, and return the plain-text value.
     *
     * The caller MUST securely deliver the plain-text token to the target node.
     */
    public function rotateApiToken(): string
    {
        $plain = Str::random(64);

        $this->update([
            'api_token_hash' => Hash::make($plain),
            'api_token_encrypted' => encrypt($plain),
        ]);

        return $plain;
    }

    /**
     * Record a heartbeat from this node.
     */
    public function recordHeartbeat(array $stats = []): void
    {
        $receivedAt = now();
        $existingStats = is_array($this->stats) ? $this->stats : [];

        $sampleEpochs = collect($existingStats['heartbeat_samples'] ?? [])
            ->map(function ($value): ?int {
                if (!is_numeric($value)) {
                    return null;
                }

                $timestamp = (int) $value;
                return $timestamp > 0 ? $timestamp : null;
            })
            ->filter(fn (?int $timestamp): bool => $timestamp !== null)
            ->values()
            ->all();

        $sampleEpochs[] = $receivedAt->timestamp;
        $sampleEpochs = array_values(array_unique($sampleEpochs));
        sort($sampleEpochs);
        $sampleEpochs = array_slice($sampleEpochs, -180);

        $mergedStats = array_merge($existingStats, $stats);
        $mergedStats['heartbeat_samples'] = $sampleEpochs;
        $mergedStats['heartbeat_sample_interval_seconds'] = (int) config('cluster.heartbeat_interval', 60);
        $mergedStats['heartbeat_sample_updated_at'] = $receivedAt->toIso8601String();
        $mergedStats['metric_samples'] = self::appendMetricSample(
            $existingStats['metric_samples'] ?? [],
            $mergedStats,
            $receivedAt->timestamp
        );

        $this->update([
            'last_heartbeat_at' => $receivedAt,
            'stats' => $mergedStats,
        ]);
    }

    /**
     * Append a resource snapshot to the rolling metric history stored in stats.
     *
     * Samples are spaced at least ~4 minutes apart and capped at 288 entries,
     * giving roughly 24 hours of 5-minute-resolution history for report trends.
     *
     * @param mixed $existingSamples
     * @param array<string, mixed> $stats
     * @return array<int, array<string, mixed>>
     */
    public static function appendMetricSample(mixed $existingSamples, array $stats, int $epoch): array
    {
        $samples = collect(is_array($existingSamples) ? $existingSamples : [])
            ->filter(fn ($sample): bool => is_array($sample) && is_numeric($sample['t'] ?? null))
            ->sortBy(fn (array $sample): int => (int) $sample['t'])
            ->values();

        $last = $samples->last();
        if (is_array($last) && $epoch - (int) $last['t'] < 240) {
            return $samples->all();
        }

        $number = fn (string $key): float|int|null => is_numeric($stats[$key] ?? null) ? $stats[$key] + 0 : null;

        $samples->push([
            't' => $epoch,
            'cpu' => $number('cpu_percent'),
            'mem_used_mb' => $number('mem_used_mb'),
            'mem_total_mb' => $number('mem_total_mb'),
            'disk_free_gb' => $number('disk_free_gb'),
            'disk_total_gb' => $number('disk_total_gb'),
            'connections' => $number('active_connections'),
            'tenants' => $number('tenant_count'),
        ]);

        return $samples->slice(-288)->values()->all();
    }

    /**
     * Get per-gym stats from the most recent heartbeat.
     *
     * Returns an associative array keyed by gym UUID:
     *   ['uuid' => ['name' => ..., 'member_count' => ..., 'active_membership_count' => ...]]
     */
    public function getGymStats(): array
    {
        return $this->stats['gym_stats'] ?? [];
    }

    /**
     * Get stats for a specific gym (by UUID) from the heartbeat data.
     */
    public function getGymStatsByUuid(string $gymUuid): ?array
    {
        return $this->stats['gym_stats'][$gymUuid] ?? null;
    }

    /**
     * Find the best available server node for a new tenant.
     *
     * Priority: region match → lowest tenant count → first available.
     * Excludes draining and unreachable nodes.
     */
    public static function findBestForTenant(?string $preferredRegion = null): ?self
    {
        $defaultNode = static::findBestDefaultForTenant($preferredRegion);
        if ($defaultNode !== null) {
            return $defaultNode;
        }

        $query = static::available();

        return static::pickBestNode($query, $preferredRegion);
    }

    /**
     * Find the best default-assignment node for a tenant.
     */
    public static function findBestDefaultForTenant(?string $preferredRegion = null): ?self
    {
        $query = static::available()
            ->healthy()
            ->defaultAssignment();

        return static::pickBestNode($query, $preferredRegion);
    }

    private static function pickBestNode($query, ?string $preferredRegion): ?self
    {
        $preferredRegion = static::normalizePreferredRegion($preferredRegion);

        if ($preferredRegion !== null) {
            $regionMatch = (clone $query)
                ->where('region', $preferredRegion)
                ->get()
                ->filter(fn (self $n) => $n->can_accept_tenants)
                ->sortBy(fn (self $n) => $n->current_tenant_count)
                ->first();

            if ($regionMatch) {
                return $regionMatch;
            }
        }

        return $query->get()
            ->filter(fn (self $n) => $n->can_accept_tenants)
            ->sortBy(fn (self $n) => $n->current_tenant_count)
            ->first();
    }

    private static function normalizePreferredRegion(?string $value): ?string
    {
        if (!is_string($value)) {
            return null;
        }

        $normalized = strtolower(trim($value));
        if ($normalized === '') {
            return null;
        }

        // Country fallback for common deployments where the gym stores country code.
        $countryToRegion = [
            'gb' => 'eu-west',
            'ie' => 'eu-west',
            'fr' => 'eu-west',
            'de' => 'eu-west',
            'nl' => 'eu-west',
            'be' => 'eu-west',
            'us' => 'us-east',
            'ca' => 'us-east',
            'au' => 'ap-southeast',
            'nz' => 'ap-southeast',
            'sg' => 'ap-southeast',
            'in' => 'ap-south',
        ];

        return $countryToRegion[$normalized] ?? $normalized;
    }
}
