<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

class TurnstileEvent extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'terminal_id',
        'user_id',
        'check_in_id',
        'event_type',
        'success',
        'details',
        'error_message',
        'event_at',
    ];

    protected function casts(): array
    {
        return [
            'success' => 'boolean',
            'details' => 'array',
            'event_at' => 'datetime',
        ];
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function terminal(): BelongsTo
    {
        return $this->belongsTo(Terminal::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(CheckIn::class);
    }

    // Scopes
    public function scopeSuccessful($query)
    {
        return $query->where('success', true);
    }

    public function scopeFailed($query)
    {
        return $query->where('success', false);
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('event_type', $type);
    }

    public function scopeRecent($query, int $minutes = 60)
    {
        return $query->where('event_at', '>=', now()->subMinutes($minutes));
    }

    public function scopeForTerminal($query, int $terminalId)
    {
        return $query->where('terminal_id', $terminalId);
    }

    // Static factory methods
    public static function logUnlockRequest(int $gymId, int $terminalId, ?int $userId = null, ?int $checkInId = null, array $details = []): self
    {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'user_id' => $userId,
            'check_in_id' => $checkInId,
            'event_type' => 'unlock_request',
            'success' => false, // Will be updated on success
            'details' => $details,
            'event_at' => now(),
        ]);
    }

    public static function logUnlockSuccess(int $gymId, int $terminalId, ?int $userId = null, ?int $checkInId = null): self
    {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'user_id' => $userId,
            'check_in_id' => $checkInId,
            'event_type' => 'unlock_success',
            'success' => true,
            'event_at' => now(),
        ]);
    }

    public static function logUnlockFailure(int $gymId, int $terminalId, ?int $userId = null, ?string $reason = null): self
    {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'user_id' => $userId,
            'event_type' => 'unlock_failure',
            'success' => false,
            'error_message' => $reason,
            'event_at' => now(),
        ]);
    }

    public static function logTailgateDetected(int $gymId, int $terminalId, array $details = []): self
    {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'event_type' => 'tailgate_detected',
            'success' => false,
            'details' => $details,
            'event_at' => now(),
        ]);
    }

    public static function logEmergencyUnlock(int $gymId, int $terminalId, ?int $userId = null, ?string $reason = null): self
    {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'user_id' => $userId,
            'event_type' => 'emergency_unlock',
            'success' => true,
            'details' => ['reason' => $reason],
            'event_at' => now(),
        ]);
    }
}