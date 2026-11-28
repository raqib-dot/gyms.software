<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class BillingIntent extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'membership_id',
        'membership_plan_id',
        'provider',
        'flow_type',
        'status',
        'amount',
        'currency',
        'provider_billing_request_id',
        'provider_flow_id',
        'return_host',
        'expires_at',
        'completed_at',
        'failed_at',
        'metadata',
    ];

    protected function casts(): array
    {
        return [
            'amount' => 'decimal:2',
            'expires_at' => 'datetime',
            'completed_at' => 'datetime',
            'failed_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $intent): void {
            if (empty($intent->uuid)) {
                $intent->uuid = (string) Str::uuid();
            }
        });
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }
}
