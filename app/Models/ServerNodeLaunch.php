<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class ServerNodeLaunch extends Model
{
    use HasFactory;

    public const STATUS_PENDING = 'pending';
    public const STATUS_RUNNING = 'running';
    public const STATUS_FAILED = 'failed';
    public const STATUS_SUCCEEDED = 'succeeded';

    protected $fillable = [
        'uuid',
        'server_node_id',
        'gym_id',
        'requested_by_user_id',
        'status',
        'current_step',
        'progress_percent',
        'message',
        'request_payload',
        'state_payload',
        'error_message',
        'error_context',
        'vultr_account_id',
        'vultr_instance_id',
        'vultr_instance_ip',
        'nodepanel_server_id',
        'nodepanel_site_id',
        'nodepanel_database_id',
        'runcloud_server_id',
        'runcloud_system_user_id',
        'runcloud_database_id',
        'runcloud_database_user_id',
        'runcloud_webapp_id',
        'runcloud_git_id',
        'github_deploy_key_id',
        'cloudflare_hostname_id',
        'started_at',
        'finished_at',
        'failed_at',
    ];

    protected function casts(): array
    {
        return [
            'request_payload' => 'array',
            'state_payload' => 'array',
            'error_context' => 'array',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'failed_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ServerNodeLaunch $launch): void {
            if (!is_string($launch->uuid) || trim($launch->uuid) === '') {
                $launch->uuid = (string) Str::uuid();
            }
        });
    }

    public function serverNode(): BelongsTo
    {
        return $this->belongsTo(ServerNode::class, 'server_node_id');
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_user_id');
    }

    /**
     * The gym this launch provisions a dedicated node for (auto-launch only).
     */
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class, 'gym_id');
    }

    public function isInFlight(): bool
    {
        return in_array($this->status, [self::STATUS_PENDING, self::STATUS_RUNNING], true);
    }

    public function isStepCompleted(string $step): bool
    {
        $steps = (array) (($this->state_payload ?? [])['steps'] ?? []);
        $meta = $steps[$step] ?? null;

        return is_array($meta) && ($meta['status'] ?? null) === 'completed';
    }

    /**
     * Start of every NodePanel Idempotency-Key this launch sends. NodePanel
     * remembers a key for 24 hours and rejects it for a different request,
     * so a launch rebuilt after cleanup needs keys the first build never used.
     */
    public function idempotencyKeyPrefix(): string
    {
        $rebuilds = (int) data_get($this->state_payload, 'cleanup.rebuilds', 0);

        return 'gsl-' . $this->uuid . ($rebuilds > 0 ? '-r' . $rebuilds : '');
    }

    public function externalIds(): array
    {
        return [
            'vultr_instance_id' => $this->vultr_instance_id,
            'nodepanel_server_id' => $this->nodepanel_server_id,
            'nodepanel_site_id' => $this->nodepanel_site_id,
            'nodepanel_database_id' => $this->nodepanel_database_id,
            'github_deploy_key_id' => $this->github_deploy_key_id,
            'cloudflare_hostname_id' => $this->cloudflare_hostname_id,
        ];
    }
}

