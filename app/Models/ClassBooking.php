<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use App\Support\GymReportingCache;
use Illuminate\Support\Str;

class ClassBooking extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    protected $fillable = [
        'uuid',
        'gym_id',
        'class_schedule_id',
        'user_id',
        'membership_id',
        'booking_reference',
        'status',
        'waitlist_position',
        'booked_at',
        'confirmed_at',
        'checked_in_at',
        'cancelled_at',
        'cancellation_reason',
        'cancelled_by',
        'late_cancellation',
        'is_paid',
        'amount_paid',
        'payment_method',
        'transaction_id',
        'notes',
        'staff_notes',
    ];

    protected function casts(): array
    {
        return [
            'booked_at' => 'datetime',
            'confirmed_at' => 'datetime',
            'checked_in_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'late_cancellation' => 'boolean',
            'is_paid' => 'boolean',
            'amount_paid' => 'decimal:2',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($booking) {
            if (empty($booking->uuid)) {
                $booking->uuid = (string) Str::uuid();
            }
            if (empty($booking->booking_reference)) {
                $booking->booking_reference = static::generateBookingReference();
            }
            if (empty($booking->booked_at)) {
                $booking->booked_at = now();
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
        GymReportingCache::forgetForGym($model?->gym_id, ['class_bookings', 'dashboard', 'analytics', 'reporting']);
    }

    // Relationships
    public function gym(): BelongsTo
    {
        return $this->belongsTo(Gym::class);
    }

    public function classSchedule(): BelongsTo
    {
        return $this->belongsTo(ClassSchedule::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function transaction(): BelongsTo
    {
        return $this->belongsTo(Transaction::class);
    }

    // Scopes
    public function scopeConfirmed($query)
    {
        return $query->where('status', 'confirmed');
    }

    public function scopeWaitlisted($query)
    {
        return $query->where('status', 'waitlisted');
    }

    public function scopeCancelled($query)
    {
        return $query->where('status', 'cancelled');
    }

    public function scopeAttended($query)
    {
        return $query->where('status', 'attended');
    }

    public function scopeNoShow($query)
    {
        return $query->where('status', 'no_show');
    }

    public function scopeUpcoming($query)
    {
        return $query->whereHas('classSchedule', function ($q) {
            $q->where('starts_at', '>=', now());
        });
    }

    // Status checks
    public function isConfirmed(): bool
    {
        return $this->status === 'confirmed';
    }

    public function isWaitlisted(): bool
    {
        return $this->status === 'waitlisted';
    }

    public function isCancelled(): bool
    {
        return $this->status === 'cancelled';
    }

    public function hasAttended(): bool
    {
        return $this->status === 'attended';
    }

    public function isNoShow(): bool
    {
        return $this->status === 'no_show';
    }

    public function hasCheckedIn(): bool
    {
        return $this->checked_in_at !== null;
    }

    // Actions
    public function confirm(): void
    {
        $this->update([
            'status' => 'confirmed',
            'confirmed_at' => now(),
            'waitlist_position' => null,
        ]);

        $this->classSchedule->incrementBookedCount();
    }

    public function addToWaitlist(int $position): void
    {
        $this->update([
            'status' => 'waitlisted',
            'waitlist_position' => $position,
        ]);

        $this->classSchedule->incrementWaitlistCount();
    }

    public function cancel(?int $cancelledBy = null, ?string $reason = null): void
    {
        // markNoShow() leaves the place counted in booked_count, and a
        // no-show can still be cancelled before the class starts. Treating
        // only confirmed bookings as holding a place kept that seat taken for
        // good: the session showed a free spot but sent every new booking to
        // the waitlist and promoted nobody.
        $wasConfirmed = $this->isConfirmed() || $this->isNoShow();
        $wasWaitlisted = $this->isWaitlisted();

        // Late when the class starts sooner than the gym's cancellation
        // window. Carbon 3 returns a signed difference (argument minus
        // subject), so this must measure from now to the start: the other
        // way round is negative for every future class and marked every
        // cancellation late.
        //
        // Only a booking that held a place can be late. A late cancellation
        // keeps using the member's class credit because they kept the place
        // until too late for anyone else to take it; someone leaving the
        // waitlist never had a place, so they lost a credit for nothing.
        $cancellationHours = (int) ($this->classSchedule->gymClass->cancellation_hours ?? 0);
        $hoursUntilStart = now()->diffInHours($this->classSchedule->starts_at, false);
        $isLate = $wasConfirmed && $hoursUntilStart < $cancellationHours;

        $this->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
            'late_cancellation' => $isLate,
        ]);

        if ($wasConfirmed) {
            $this->classSchedule->decrementBookedCount();
        } elseif ($wasWaitlisted) {
            $this->classSchedule->decrementWaitlistCount();
            $this->reorderWaitlist();
        }
    }

    public function checkIn(): void
    {
        $this->update([
            'status' => 'attended',
            'checked_in_at' => now(),
        ]);

        $this->classSchedule->incrementAttendedCount();
    }

    public function markNoShow(): void
    {
        $this->update(['status' => 'no_show']);
    }

    public function promoteFromWaitlist(): void
    {
        if ($this->isWaitlisted()) {
            $this->classSchedule->decrementWaitlistCount();
            $this->confirm();
        }
    }

    // Helpers
    protected function reorderWaitlist(): void
    {
        $waitlistBookings = ClassBooking::where('class_schedule_id', $this->class_schedule_id)
            ->where('status', 'waitlisted')
            ->where('waitlist_position', '>', $this->waitlist_position)
            ->orderBy('waitlist_position')
            ->get();

        foreach ($waitlistBookings as $booking) {
            $booking->decrement('waitlist_position');
        }
    }

    public static function generateBookingReference(): string
    {
        return 'BK' . now()->format('ymd') . strtoupper(Str::random(6));
    }

    public function canCancel(): bool
    {
        if ($this->isCancelled() || $this->hasAttended()) {
            return false;
        }

        return !$this->classSchedule->hasStarted();
    }

    /**
     * Minutes before the start that staff can mark someone as attended.
     *
     * The session's own check-in setting when it is longer, but never less
     * than the half hour the member check-in window has always allowed.
     */
    public const STAFF_ATTENDANCE_LEAD_MINUTES = 30;

    /**
     * Whether staff can mark this booking attended now.
     *
     * Marking a class days ahead counted the member as there, raised the
     * attended figure early and stopped the member cancelling.
     */
    public function attendanceCanBeMarked(?ClassSchedule $schedule = null): bool
    {
        if (!$this->isConfirmed()) {
            return false;
        }

        $schedule ??= $this->classSchedule;
        if (!$schedule?->starts_at) {
            return false;
        }

        $lead = max(self::STAFF_ATTENDANCE_LEAD_MINUTES, (int) ($schedule->checkin_opens_minutes ?? 0));

        return !now()->lt($schedule->starts_at->copy()->subMinutes($lead));
    }

    /**
     * Whether staff can mark this booking a no-show now: only once the class
     * has started. Before that the member can still turn up or cancel.
     */
    public function noShowCanBeMarked(?ClassSchedule $schedule = null): bool
    {
        $schedule ??= $this->classSchedule;

        return $this->isConfirmed()
            && $schedule?->starts_at !== null
            && $schedule->hasStarted();
    }

    public function canCheckIn(): bool
    {
        if (!$this->isConfirmed()) {
            return false;
        }

        if ($this->hasCheckedIn()) {
            return false;
        }

        // Allow check-in 30 minutes before class starts until class ends
        $schedule = $this->classSchedule;
        $checkInStart = $schedule->starts_at->subMinutes(30);
        
        return now()->between($checkInStart, $schedule->ends_at);
    }
}