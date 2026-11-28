<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class StaffInvitation extends Model
{
    protected $fillable = [
        'gym_id',
        'invited_by_user_id',
        'accepted_user_id',
        'email',
        'first_name',
        'last_name',
        'role',
        'token_hash',
        'expires_at',
        'accepted_at',
        'revoked_at',
        'last_sent_at',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'accepted_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_sent_at' => 'datetime',
        ];
    }

    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function invitedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invited_by_user_id');
    }

    public function acceptedUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'accepted_user_id');
    }

    public function scopePending(Builder $query): Builder
    {
        return $query
            ->whereNull('accepted_at')
            ->whereNull('revoked_at');
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query
            ->pending()
            ->where('expires_at', '>', now());
    }

    public static function hashToken(string $token): string
    {
        return hash('sha256', trim($token));
    }

    public static function generateToken(): string
    {
        return Str::random(64);
    }

    public static function fromToken(string $token): ?self
    {
        $hashedToken = static::hashToken($token);

        return static::query()
            ->where('token_hash', $hashedToken)
            ->first();
    }

    public function isExpired(): bool
    {
        if ($this->expires_at === null) {
            return true;
        }

        return $this->expires_at->isPast();
    }

    public function isAccepted(): bool
    {
        return $this->accepted_at !== null;
    }

    public function isRevoked(): bool
    {
        return $this->revoked_at !== null;
    }

    public function isPendingAcceptance(): bool
    {
        return !$this->isAccepted() && !$this->isRevoked() && !$this->isExpired();
    }

    public function getRoleDisplayAttribute(): string
    {
        $roleLabels = User::ownerAssignableStaffRoles();

        return $roleLabels[$this->role] ?? ucfirst(str_replace('_', ' ', (string) $this->role));
    }
}
