<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Support\GymReportingCache;
use Illuminate\Support\Str;

class ClassSchedule extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'gym_id',
        'gym_class_id',
        'trainer_id',
        'uuid',
        'starts_at',
        'ends_at',
        'duration_minutes',
        'max_capacity',
        'location',
        'notes',
        'checkin_opens_minutes',
        'booking_closes_minutes',
        'allows_waitlist',
        'is_recurring',
        'recurrence_rule',
        'parent_schedule_id',
        'booked_count',
        'waitlist_count',
        'attended_count',
        'status',
        'cancelled_at',
        'cancellation_reason',
        'cancelled_by',
        'substitute_trainer_id',
        'is_substitute',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'is_recurring' => 'boolean',
            'is_substitute' => 'boolean',
            'allows_waitlist' => 'boolean',
        ];
    }

    // Legacy attribute aliases (older UI/services still reference these)
    public function getStartTimeAttribute()
    {
        return $this->starts_at;
    }

    public function setStartTimeAttribute($value): void
    {
        $this->attributes['starts_at'] = $value;
    }

    public function getEndTimeAttribute()
    {
        return $this->ends_at;
    }

    public function setEndTimeAttribute($value): void
    {
        $this->attributes['ends_at'] = $value;
    }

    public function getCapacityAttribute(): int
    {
        return $this->getEffectiveCapacity();
    }

    public function setCapacityAttribute($value): void
    {
        $this->attributes['max_capacity'] = $value;
    }

    protected static function boot(): void
    {
        parent::boot();

        // gym_id is a denormalized copy of the owning GymClass gym_id.
        // Keep it consistent so tenant scoping (BelongsToGym) doesn't hide schedules.
        static::saving(function (ClassSchedule $schedule) {
            if (!$schedule->gym_class_id) {
                return;
            }

            $gymClass = GymClass::withoutGlobalScope('gym')->find($schedule->gym_class_id);
            if (!$gymClass) {
                return;
            }

            if ((int) $schedule->gym_id !== (int) $gymClass->gym_id) {
                $schedule->gym_id = (int) $gymClass->gym_id;
            }
        });

        static::creating(function ($schedule) {
            if (empty($schedule->uuid)) {
                $schedule->uuid = (string) Str::uuid();
            }
        });

        static::created(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::updated(function (self $model) {
            static::flushRelevantCache($model);
        });

        static::deleted(function (self $model) {
            static::flushRelevantCache($model);
        });
    }

    /**
     * Drop this gym's cached dashboard and report figures. On a file or
     * database store this must not flush the whole cache: that also wipes the
     * kiosk PIN lockout counters, login throttles and signup codes. See
     * GymReportingCache.
     */
    protected static function flushRelevantCache(?self $model = null): void
    {
        GymReportingCache::forgetForGym($model?->gym_id, ['class_schedules', 'dashboard', 'analytics', 'reporting']);
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function gymClass(): BelongsTo
    {
        return $this->belongsTo(GymClass::class);
    }

    public function trainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'trainer_id');
    }

    public function substituteTrainer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'substitute_trainer_id');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function parentSchedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class, 'parent_schedule_id');
    }

    public function childSchedules(): HasMany
    {
        return $this->hasMany(ClassSchedule::class, 'parent_schedule_id');
    }

    public function bookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    public function confirmedBookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class)->where('status', 'confirmed');
    }

    public function waitlistBookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class)
                    ->where('status', 'waitlisted')
                    ->orderBy('waitlist_position');
    }

    // Scopes
    public function scopeScheduled($query)
    {
        return $query->where('status', 'scheduled');
    }

    public function scopeUpcoming($query)
    {
        return $query->where('starts_at', '>=', now())
                     ->where('status', 'scheduled');
    }

    public function scopeToday($query)
    {
        return $query->whereDate('starts_at', today());
    }

    public function scopeThisWeek($query)
    {
        return $query->whereBetween('starts_at', [
            now()->startOfWeek(),
            now()->endOfWeek(),
        ]);
    }

    public function scopeForTrainer($query, int $trainerId)
    {
        return $query->where('trainer_id', $trainerId);
    }

    // Status checks
    public function isScheduled(): bool
    {
        return $this->status === 'scheduled';
    }

    public function isInProgress(): bool
    {
        return $this->status === 'in_progress';
    }

    public function isCompleted(): bool
    {
        return $this->status === 'completed';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function hasStarted(): bool
    {
        return $this->starts_at->isPast();
    }

    public function hasEnded(): bool
    {
        return $this->ends_at->isPast();
    }

    // Capacity
    public function getEffectiveCapacity(): int
    {
        return $this->max_capacity ?? $this->gymClass->max_capacity;
    }

    public function getSpotsAvailableAttribute(): int
    {
        return max(0, $this->getEffectiveCapacity() - $this->booked_count);
    }

    public function isFull(): bool
    {
        return $this->spots_available <= 0;
    }

    public function hasWaitlistSpace(): bool
    {
        // The session-level flag (Schedule a Class form) overrides the class type.
        $allowsWaitlist = $this->allows_waitlist ?? $this->gymClass->allows_waitlist;
        $maxWaitlist = $this->gymClass->waitlist_max;

        return $allowsWaitlist && $this->waitlist_count < $maxWaitlist;
    }

    // Booking
    public function canAcceptBooking(): bool
    {
        if (!$this->isScheduled()) {
            return false;
        }

        if ($this->hasStarted()) {
            return false;
        }

        return !$this->isFull() || $this->hasWaitlistSpace();
    }

    public function isBookingOpen(): bool
    {
        return $this->gymClass->isBookingOpen($this);
    }

    // Actions
    public function cancel(?int $cancelledBy = null, ?string $reason = null): void
    {
        $this->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
        ]);

        // A booking the member cancelled earlier keeps its own time and reason.
        $this->bookings()->whereIn('status', $this->bookingStatusesCancelledWithSession())->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancellation_reason' => 'Class cancelled',
        ]);
    }

    /**
     * The bookings cancel() cancels, and so the members to tell.
     *
     * Once the session has started, attended and no-show bookings are the
     * record of a class that ran, and they stay. Before the start nobody has
     * attended anything: a member checked in early (check-in opens before
     * the start) is cancelled with everyone else, or the booking would stay
     * 'attended' on a class that never ran and keep using a class credit.
     *
     * Session times are the gym's wall-clock time, so the caller applies the
     * gym timezone first.
     *
     * @return array<int, string>
     */
    public function bookingStatusesCancelledWithSession(): array
    {
        if ($this->starts_at === null || $this->hasStarted()) {
            return ['confirmed', 'waitlisted'];
        }

        return ['confirmed', 'waitlisted', 'attended', 'no_show'];
    }

    public function markInProgress(): void
    {
        $this->update(['status' => 'in_progress']);
    }

    public function markCompleted(): void
    {
        $this->update(['status' => 'completed']);
    }

    public function assignSubstitute(int $trainerId): void
    {
        $this->update([
            'substitute_trainer_id' => $trainerId,
            'is_substitute' => true,
        ]);
    }

    // Helpers

    /**
     * The trainer taking this session, or null when it is unassigned. The
     * schedule form offers "Unassigned", so callers must handle null.
     */
    public function getActiveTrainer(): ?User
    {
        return $this->is_substitute && $this->substituteTrainer
            ? $this->substituteTrainer
            : $this->trainer;
    }

    public function incrementBookedCount(): void
    {
        $this->increment('booked_count');
    }

    public function decrementBookedCount(): void
    {
        $this->decrement('booked_count');
    }

    public function incrementWaitlistCount(): void
    {
        $this->increment('waitlist_count');
    }

    public function decrementWaitlistCount(): void
    {
        $this->decrement('waitlist_count');
    }

    public function incrementAttendedCount(): void
    {
        $this->increment('attended_count');
    }
}