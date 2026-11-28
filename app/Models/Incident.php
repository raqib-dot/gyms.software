<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;
use App\Traits\Auditable;

class Incident extends Model
{
    use HasFactory, SoftDeletes, Auditable, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'uuid',
        'reported_by_user_id',
        'related_member_id',
        'type',
        'severity',
        'title',
        'description',
        'location',
        'occurred_at',
        'witnesses',
        'status',
        'resolution',
        'resolved_at',
        'resolved_by',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'datetime',
            'resolved_at' => 'datetime',
            'witnesses' => 'array',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($incident) {
            if (empty($incident->uuid)) {
                $incident->uuid = (string) Str::uuid();
            }
        });
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function reportedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_by_user_id');
    }

    public function relatedMember(): BelongsTo
    {
        return $this->belongsTo(User::class, 'related_member_id');
    }

    public function resolvedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by');
    }

    // Scopes
    public function scopeOpen($query)
    {
        return $query->whereIn('status', ['reported', 'investigating']);
    }

    public function scopeResolved($query)
    {
        return $query->whereIn('status', ['resolved', 'closed']);
    }

    public function scopeOfType($query, string $type)
    {
        return $query->where('type', $type);
    }

    public function scopeOfSeverity($query, string $severity)
    {
        return $query->where('severity', $severity);
    }

    public function scopeCritical($query)
    {
        return $query->where('severity', 'critical');
    }

    public function scopeHighPriority($query)
    {
        return $query->whereIn('severity', ['critical', 'high']);
    }

    public function scopeRecent($query, int $days = 30)
    {
        return $query->where('occurred_at', '>=', now()->subDays($days));
    }

    // Helper methods
    public function isOpen(): bool
    {
        return in_array($this->status, ['reported', 'investigating']);
    }

    public function isResolved(): bool
    {
        return in_array($this->status, ['resolved', 'closed']);
    }

    public function isCritical(): bool
    {
        return $this->severity === 'critical';
    }

    public function markAsInvestigating(): void
    {
        $this->update(['status' => 'investigating']);
    }

    public function resolve(int $userId, string $resolution): void
    {
        $this->update([
            'status' => 'resolved',
            'resolved_by' => $userId,
            'resolved_at' => now(),
            'resolution' => $resolution,
        ]);
    }

    public function close(): void
    {
        $this->update(['status' => 'closed']);
    }

    public function reopen(): void
    {
        $this->update([
            'status' => 'investigating',
            'resolved_at' => null,
            'resolved_by' => null,
            'resolution' => null,
        ]);
    }

    public function getTypeLabelAttribute(): string
    {
        return match ($this->type) {
            'injury' => 'Injury',
            'harassment' => 'Harassment',
            'equipment_failure' => 'Equipment Failure',
            'theft' => 'Theft',
            'security_breach' => 'Security Breach',
            'health_emergency' => 'Health Emergency',
            'property_damage' => 'Property Damage',
            'policy_violation' => 'Policy Violation',
            'other' => 'Other',
            default => ucfirst($this->type),
        };
    }

    public function getSeverityColorAttribute(): string
    {
        return match ($this->severity) {
            'critical' => 'red',
            'high' => 'orange',
            'medium' => 'yellow',
            'low' => 'green',
            default => 'gray',
        };
    }

    public function getStatusLabelAttribute(): string
    {
        return match ($this->status) {
            'reported' => 'Reported',
            'investigating' => 'Under Investigation',
            'resolved' => 'Resolved',
            'closed' => 'Closed',
            default => ucfirst($this->status),
        };
    }
}