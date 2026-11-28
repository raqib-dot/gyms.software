<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Storage;

class WebcamCapture extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'terminal_id',
        'user_id',
        'check_in_id',
        's3_key',
        'local_path',
        'reason',
        'captured_at',
        'reviewed',
        'reviewed_by',
        'reviewed_at',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'captured_at' => 'datetime',
            'reviewed' => 'boolean',
            'reviewed_at' => 'datetime',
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

    public function reviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by');
    }

    // Scopes
    public function scopeUnreviewed($query)
    {
        return $query->where('reviewed', false);
    }

    public function scopeReviewed($query)
    {
        return $query->where('reviewed', true);
    }

    public function scopeForReason($query, string $reason)
    {
        return $query->where('reason', $reason);
    }

    public function scopeRecent($query, int $hours = 24)
    {
        return $query->where('captured_at', '>=', now()->subHours($hours));
    }

    public function scopeSecurityAlerts($query)
    {
        return $query->whereIn('reason', ['failed_pin', 'failed_fingerprint', 'unknown_member']);
    }

    // Helper methods
    public function getImageUrl(): ?string
    {
        if ($this->id) {
            return '/webcam-captures/' . $this->id . '/image';
        }

        return null;
    }

    public function markAsReviewed(int $userId, ?string $notes = null): void
    {
        $this->update([
            'reviewed' => true,
            'reviewed_by' => $userId,
            'reviewed_at' => now(),
            'notes' => $notes ?? $this->notes,
        ]);
    }

    public static function captureFailedAttempt(
        int $gymId,
        string $reason,
        string $s3Key,
        ?int $terminalId = null,
        ?int $userId = null,
        ?int $checkInId = null
    ): self {
        return static::create([
            'gym_id' => $gymId,
            'terminal_id' => $terminalId,
            'user_id' => $userId,
            'check_in_id' => $checkInId,
            's3_key' => $s3Key,
            'reason' => $reason,
            'captured_at' => now(),
            'reviewed' => false,
        ]);
    }

    public function getReasonLabelAttribute(): string
    {
        return match ($this->reason) {
            'failed_pin' => 'Failed PIN Entry',
            'failed_fingerprint' => 'Failed Fingerprint',
            'expired_membership' => 'Expired Membership',
            'no_pass_remaining' => 'No Pass Remaining',
            'unknown_member' => 'Unknown Member',
            'manual_capture' => 'Manual Capture',
            'security_check' => 'Security Check',
            'validated_sign_in' => 'Validated Sign-in',
            default => ucfirst(str_replace('_', ' ', $this->reason)),
        };
    }
}