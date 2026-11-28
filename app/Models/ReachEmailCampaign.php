<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

class ReachEmailCampaign extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'uuid',
        'name',
        'segment_key',
        'subject',
        'editor_state_json',
        'html',
        'source_template_id',
        'replies_enabled',
        'is_marketing',
        'status',
        'queued_at',
        'sent_at',
        'created_by_user_id',
    ];

    protected function casts(): array
    {
        return [
            'editor_state_json' => 'array',
            'replies_enabled' => 'boolean',
            'is_marketing' => 'boolean',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $campaign) {
            if (empty($campaign->uuid)) {
                $campaign->uuid = (string) Str::uuid();
            }
        });
    }

    protected static function useTenantDatasetScope(): bool
    {
        // Reach is explicitly per-gym; do not automatically broaden to linked-gym datasets.
        return false;
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }
}
