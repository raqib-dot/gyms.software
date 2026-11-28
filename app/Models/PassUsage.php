<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PassUsage extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'pass_id',
        'user_id',
        'check_in_id',
        'class_booking_id',
        'quantity_used',
        'reason',
        'used_at',
    ];

    protected function casts(): array
    {
        return [
            'quantity_used' => 'integer',
            'used_at' => 'datetime',
        ];
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function pass(): BelongsTo
    {
        return $this->belongsTo(Pass::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function checkIn(): BelongsTo
    {
        return $this->belongsTo(CheckIn::class);
    }

    public function classBooking(): BelongsTo
    {
        return $this->belongsTo(ClassBooking::class);
    }

    // Scopes
    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    public function scopeForUser($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    public function scopeForPass($query, int $passId)
    {
        return $query->where('pass_id', $passId);
    }

    public function scopeUsedBetween($query, $start, $end)
    {
        return $query->whereBetween('used_at', [$start, $end]);
    }
}