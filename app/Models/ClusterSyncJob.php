<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class ClusterSyncJob extends Model
{
    public const STATUS_PENDING = 'pending';
    public const STATUS_RETRYING = 'retrying';
    public const STATUS_DELIVERED = 'delivered';
    public const STATUS_FAILED = 'failed';

    public const TARGET_NODE = 'node';
    public const TARGET_ADMIN = 'admin';

    protected $fillable = [
        'uuid',
        'direction',
        'event_type',
        'idempotency_key',
        'status',
        'target_kind',
        'source_node_uuid',
        'target_node_uuid',
        'target_url',
        'method',
        'endpoint',
        'payload',
        'attempts',
        'max_attempts',
        'next_attempt_at',
        'last_attempt_at',
        'last_http_status',
        'last_error',
        'delivered_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'next_attempt_at' => 'datetime',
            'last_attempt_at' => 'datetime',
            'delivered_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (ClusterSyncJob $job): void {
            if (!is_string($job->uuid) || trim($job->uuid) === '') {
                $job->uuid = (string) Str::uuid();
            }
        });
    }

    public function scopeQueued(Builder $query): Builder
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_RETRYING]);
    }

    public function scopeDue(Builder $query): Builder
    {
        return $query
            ->queued()
            ->where(function (Builder $inner): void {
                $inner->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', now());
            });
    }
}
