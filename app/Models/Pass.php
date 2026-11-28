<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Traits\Auditable;

class Pass extends Model
{
    use HasFactory, SoftDeletes, Auditable, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'user_id',
        'uuid',
        'type',
        'label',
        'total_quantity',
        'remaining',
        'price',
        'purchased_at',
        'activated_at',
        'expires_at',
        'is_active',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'total_quantity' => 'integer',
            'remaining' => 'integer',
            'price' => 'decimal:2',
            'purchased_at' => 'datetime',
            'activated_at' => 'datetime',
            'expires_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($pass) {
            if (empty($pass->uuid)) {
                $pass->uuid = (string) Str::uuid();
            }
            if (is_null($pass->remaining)) {
                $pass->remaining = $pass->total_quantity;
            }
        });
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function usages(): HasMany
    {
        return $this->hasMany(PassUsage::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('is_active', true)
            ->where('remaining', '>', 0)
            ->where(function ($q) {
                $q->whereNull('expires_at')
                  ->orWhere('expires_at', '>', now());
            });
    }

    public function scopeExpired($query)
    {
        return $query->where(function ($q) {
            $q->where('remaining', '<=', 0)
              ->orWhere(function ($q2) {
                  $q2->whereNotNull('expires_at')
                     ->where('expires_at', '<=', now());
              });
        });
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    // Helper methods
    public function isValid(): bool
    {
        if (!$this->is_active) {
            return false;
        }

        if ($this->remaining <= 0) {
            return false;
        }

        if ($this->expires_at && $this->expires_at->isPast()) {
            return false;
        }

        return true;
    }

    public function canDeduct(int $quantity = 1): bool
    {
        return $this->isValid() && $this->remaining >= $quantity;
    }

    public function deduct(int $quantity = 1, ?string $reason = null, ?int $checkInId = null, ?int $classBookingId = null): ?PassUsage
    {
        if (!$this->canDeduct($quantity)) {
            return null;
        }

        $this->decrement('remaining', $quantity);

        return $this->usages()->create([
            'gym_id' => $this->gym_id,
            'user_id' => $this->user_id,
            'check_in_id' => $checkInId,
            'class_booking_id' => $classBookingId,
            'quantity_used' => $quantity,
            'reason' => $reason,
            'used_at' => now(),
        ]);
    }

    public function getStatusAttribute(): string
    {
        if (!$this->is_active) {
            return 'inactive';
        }

        if ($this->remaining <= 0) {
            return 'exhausted';
        }

        if ($this->expires_at && $this->expires_at->isPast()) {
            return 'expired';
        }

        return 'active';
    }

    public function getUsagePercentageAttribute(): float
    {
        if ($this->total_quantity <= 0) {
            return 0;
        }

        return round((($this->total_quantity - $this->remaining) / $this->total_quantity) * 100, 1);
    }
}