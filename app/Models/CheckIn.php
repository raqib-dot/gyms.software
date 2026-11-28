<?php

namespace App\Models;

use App\Support\Kiosk\VisitorCategory;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use App\Support\GymReportingCache;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class CheckIn extends Model
{
    use HasFactory, BelongsToGym;

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'membership_id',
        'check_in_method',
        'status',
        'failure_reason',
        'checked_in_at',
        'checked_out_at',
        'duration_minutes',
        'checkout_source',
        'terminal_id',
        'ip_address',
        'location',
        'is_valid',
        'validation_status',
        'validation_message',
        'is_manual_override',
        'override_by',
        'override_reason',
        'desk_hold_state',
        'desk_hold_note',
        'webcam_capture_id',
        'is_guest',
        'host_member_id',
        'guest_name',
        'guest_phone',
        'guest_company',
        'guest_category',
        'guest_reason_for_visit',
    ];

    protected function casts(): array
    {
        return [
            'checked_in_at' => 'datetime',
            'checked_out_at' => 'datetime',
            'is_valid' => 'boolean',
            'is_manual_override' => 'boolean',
            'is_guest' => 'boolean',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($checkIn) {
            if (empty($checkIn->uuid)) {
                $checkIn->uuid = (string) Str::uuid();
            }
            if (empty($checkIn->checked_in_at)) {
                $checkIn->checked_in_at = now();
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
        GymReportingCache::forgetForGym($model?->gym_id, ['checkins', 'dashboard', 'analytics', 'reporting']);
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

    public function membership(): BelongsTo
    {
        return $this->belongsTo(Membership::class);
    }

    public function webcamCapture(): BelongsTo
    {
        return $this->belongsTo(WebcamCapture::class, 'webcam_capture_id');
    }

    public function overrideByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'override_by');
    }

    // Scopes
    public function scopeValid($query)
    {
        return $query->where('is_valid', true);
    }

    public function scopeInvalid($query)
    {
        return $query->where('is_valid', false);
    }

    public function scopeToday($query)
    {
        return $query->whereDate('checked_in_at', today());
    }

    public function scopeThisWeek($query)
    {
        return $query->whereBetween('checked_in_at', [
            now()->startOfWeek(),
            now()->endOfWeek(),
        ]);
    }

    public function scopeThisMonth($query)
    {
        return $query->whereMonth('checked_in_at', now()->month)
                     ->whereYear('checked_in_at', now()->year);
    }

    public function scopeMethod($query, string $method)
    {
        return $query->where('check_in_method', $method);
    }

    public function scopeGuests($query)
    {
        return $query->where('is_guest', true);
    }

    public function scopeSuccessful($query)
    {
        return $query->where('status', 'success');
    }

    public function scopeFailed($query)
    {
        return $query->where('status', 'failed');
    }

    public function scopeAttempts($query)
    {
        return $query; // All check-ins including both successful and failed
    }

    /*
     * scopeForGym is deliberately NOT redeclared here. BelongsToGym's version
     * drops the tenant global scope before pinning the gym; this class used to
     * shadow it with a bare where(), which left every forGym() query still
     * subject to that scope. When the two disagreed the scope appended
     * `1 = 0` and the caller got an empty result with no error — a sign-out
     * sheet that reads "nobody is signed in" rather than failing out loud.
     */

    /**
     * Scope to a specific member/user.
     */
    public function scopeByMember($query, int $userId)
    {
        return $query->where('user_id', $userId);
    }

    /**
     * Scope to currently active check-ins (not yet checked out).
     */
    public function scopeCurrentlyInGym($query)
    {
        // In normal operation `checked_out_at` is only set at checkout (and should
        // therefore be <= now). Some demo/seed datasets pre-populate `checked_out_at`
        // to simulate an expected departure time; treat future values as still active.
        return $query->where(function ($q) {
            $q->whereNull('checked_out_at')
              ->orWhere('checked_out_at', '>', now());
        });
    }

    /**
     * How long an open visit still counts as somebody being in the building.
     *
     * Matches the horizon autoCheckOutStaleCheckIns() uses to close visits
     * nobody signed out of.
     */
    public const PRESENCE_HOURS = 12;

    /**
     * How soon after a visit began another sign-in at the same gym is still
     * part of it: the barrier that did not turn, a retry on the kiosk, a tap
     * at a second door on the way in.
     *
     * Much shorter than PRESENCE_HOURS on purpose. Plenty of members never
     * sign out, so their visit stays open for the whole twelve hours, and
     * treating everything in that time as one visit let a member on "one
     * visit a day" come back in the evening without using anything.
     */
    public const REPEAT_SCAN_MINUTES = 30;

    /**
     * Which of one member's sign-ins began a visit, as the visit limit
     * counts them.
     *
     * A sign-in is part of a visit already under way, and uses no visit,
     * when the member had a visit open at the same gym (signed in within
     * PRESENCE_HOURS and not signed out by then) that began at most
     * REPEAT_SCAN_MINUTES earlier. A class check-in while they have a visit
     * open there is always part of it: they came in through the door and
     * are now at the class, which is not a second trip to the gym.
     *
     * @param  Collection<int, self>  $rows  the member's successful sign-ins, oldest first
     * @return array<int, bool>  true where the row began a visit, keyed by position in $rows
     */
    public static function visitStarts(Collection $rows): array
    {
        $rows = $rows->values();
        $startedAt = [];
        $starts = [];

        foreach ($rows as $index => $row) {
            $at = $row->checked_in_at;
            $startedAt[$index] = $at;
            $starts[$index] = true;

            $presenceFrom = $at->copy()->subHours(self::PRESENCE_HOURS);
            $repeatFrom = $at->copy()->subMinutes(self::REPEAT_SCAN_MINUTES);

            for ($earlier = $index - 1; $earlier >= 0; $earlier--) {
                $previous = $rows[$earlier];

                if ($previous->checked_in_at->lessThan($presenceFrom)) {
                    break;
                }

                // Signed out in the same second counts as still open: a
                // sign-out closes every open row at once with one time, and
                // nobody leaves and comes back inside a second.
                $open = (int) $previous->gym_id === (int) $row->gym_id
                    && ($previous->checked_out_at === null || $previous->checked_out_at->greaterThanOrEqualTo($at));

                if ($open && ($row->check_in_method === 'class_booking' || $startedAt[$earlier]->greaterThanOrEqualTo($repeatFrom))) {
                    $starts[$index] = false;
                    $startedAt[$index] = $startedAt[$earlier];
                    break;
                }
            }
        }

        return $starts;
    }

    /**
     * Whether a sign-in by this member at this gym right now would be part
     * of a visit already under way (see visitStarts()), and so use no visit.
     */
    public static function repeatsOpenVisit(int $userId, int $gymId, string $method): bool
    {
        $now = now();

        // Twice the presence window: the rows that could still be open need
        // what came before them to say when their visit began.
        $rows = static::query()
            ->withoutGlobalScope('gym')
            ->where('user_id', $userId)
            ->successful()
            ->where('checked_in_at', '>=', $now->copy()->subHours(2 * self::PRESENCE_HOURS))
            ->where('checked_in_at', '<=', $now)
            ->orderBy('checked_in_at')
            ->orderBy('id')
            ->get(['id', 'gym_id', 'check_in_method', 'checked_in_at', 'checked_out_at']);

        $probe = (new static)->forceFill([
            'gym_id' => $gymId,
            'check_in_method' => $method,
            'checked_in_at' => $now,
            'checked_out_at' => null,
        ]);

        $starts = static::visitStarts($rows->push($probe));

        return end($starts) === false;
    }

    /**
     * Scope to people who are on site right now.
     *
     * Occupancy used to mean "checked in today and not checked out", which
     * empties the building at midnight. At a 24-hour gym the 23:59 arrival is
     * still on the floor at 04:00: the desk stopped seeing them, capacity
     * stopped counting them, and a second scan read as a brand new visit that
     * left their first one open for good.
     *
     * Bounding by elapsed time instead of the calendar day keeps them counted
     * across midnight, while still not letting a visit nobody ever closed sit
     * in the occupancy figure forever.
     */
    public function scopeStillOnSite($query, ?int $maxHours = null)
    {
        $hours = max(1, (int) ($maxHours ?? self::PRESENCE_HOURS));

        return $query->currentlyInGym()
            ->where('checked_in_at', '>=', now()->subHours($hours));
    }

    /**
     * Scope to guest check-ins.
     */
    public function scopeWithGuests($query)
    {
        return $query->where('is_guest', true);
    }

    // Status checks
    public function isCheckedOut(): bool
    {
        return $this->checked_out_at !== null && !$this->checked_out_at->isFuture();
    }

    public function isActive(): bool
    {
        return $this->checked_out_at === null || $this->checked_out_at->isFuture();
    }

    public function isSuccessful(): bool
    {
        return $this->status === 'success';
    }

    public function isFailed(): bool
    {
        return $this->status === 'failed';
    }

    // Actions
    public function checkOut(): void
    {
        $duration = $this->checked_in_at->diffInMinutes(now());
        
        $this->update([
            'checked_out_at' => now(),
            'duration_minutes' => $duration,
        ]);
    }

    // Accessors
    public function getDurationFormattedAttribute(): ?string
    {
        if (!$this->duration_minutes) {
            if ($this->isActive()) {
                $minutes = $this->checked_in_at->diffInMinutes(now());
            } else {
                return null;
            }
        } else {
            $minutes = $this->duration_minutes;
        }

        $hours = floor($minutes / 60);
        $mins = $minutes % 60;

        if ($hours > 0) {
            return "{$hours}h {$mins}m";
        }
        return "{$mins}m";
    }

    public function getMethodDisplayAttribute(): string
    {
        return match($this->check_in_method) {
            'pin' => 'PIN Code',
            'biometric' => 'Fingerprint',
            'qr_code' => 'QR Code',
            'manual' => 'Manual Entry',
            'card' => 'Access Card',
            default => ucfirst($this->check_in_method),
        };
    }

    public function getStatusDisplayAttribute(): string
    {
        return match($this->validation_status) {
            'valid' => 'Valid',
            'expired_membership' => 'Expired Membership',
            'no_membership' => 'No Active Membership',
            'awaiting_reception_payment' => 'Awaiting Reception Payment',
            'blocked' => 'Access Blocked',
            default => ucfirst($this->validation_status),
        };
    }

    /** The entry carries a hold the front desk has not lifted yet. */
    public const HOLD_ON = 'held';

    /** The entry carried a hold, and staff have since let the member go. */
    public const HOLD_RELEASED = 'released';

    /**
     * A sign-in the front desk stopped on purpose. It is recorded like a failed
     * attempt so the desk still sees it (and its photo), but it is not the
     * member failing at anything, so it is never labelled "failed".
     */
    public function isHeldAtDeskAttempt(): bool
    {
        return $this->status === 'failed' && $this->failure_reason === 'held_at_desk';
    }

    /**
     * A sign-in turned away because the member was already on site. The desk
     * needs it apart from an ordinary failure: nothing is wrong with the
     * membership, somebody is just using a PIN that is already inside.
     */
    public function isPassbackDenied(): bool
    {
        return $this->status === 'failed' && $this->failure_reason === 'passback_denied';
    }

    /** Stamp the hold (and the note staff left) onto this entry. */
    public function stampDeskHold(?string $note): void
    {
        $note = trim((string) $note);

        $this->forceFill([
            'desk_hold_state' => self::HOLD_ON,
            'desk_hold_note' => $note !== '' ? $note : null,
        ])->save();
    }

    public function getFailureReasonDisplayAttribute(): ?string
    {
        if ($this->status !== 'failed' || !$this->failure_reason) {
            return null;
        }

        return match($this->failure_reason) {
            'rate_limited' => 'Too Many Attempts',
            'invalid_pin' => 'Invalid PIN Code',
            'fingerprint_not_recognized' => 'Fingerprint Not Recognized',
            'fingerprint_ambiguous' => 'Fingerprint matches multiple members',
            'fingerprint_service_offline' => 'Fingerprint service offline',
            'invalid_qr_code' => 'Invalid QR Code',
            'membership_expired' => 'Membership Expired',
            'no_membership' => 'No Active Membership',
            'awaiting_reception_payment' => 'Awaiting Reception Payment',
            'membership_paused' => 'Membership Paused',
            'membership_not_started' => 'Membership Not Started',
            'access_restricted' => 'Access Restricted',
            'already_checked_in' => 'Already Checked In',
            'visit_limit_reached' => 'Visit Limit Reached',
            'gym_at_capacity' => 'Gym At Capacity',
            'member_not_found' => 'Member Not Found',
            'held_at_desk' => 'Held at desk',
            'passback_denied' => 'Already signed in — entry denied',
            default => ucfirst(str_replace('_', ' ', $this->failure_reason)),
        };
    }

    // Static methods
    public static function createForUser(User $user, string $method, array $attributes = []): self
    {
        $membership = $user->getCurrentMembership();
        
        // Validate access
        $isValid = true;
        $validationStatus = 'valid';
        $validationMessage = null;

        if (!$membership || !$membership->isActive()) {
            $isValid = false;
            $validationStatus = $membership ? 'expired_membership' : 'no_membership';
            $validationMessage = $membership 
                ? 'Membership has expired' 
                : 'No active membership found';
        }

        $checkIn = static::create(array_merge([
            'gym_id' => $user->gym_id,
            'user_id' => $user->id,
            'membership_id' => $membership?->id,
            'check_in_method' => $method,
            'is_valid' => $isValid,
            'validation_status' => $validationStatus,
            'validation_message' => $validationMessage,
        ], $attributes));

        if ($isValid) {
            $user->recordCheckIn();
            $membership?->update(['last_check_in_at' => now()]);
            $membership?->increment('check_ins_this_period');
        }

        return $checkIn;
    }

    public static function createGuest(Gym $gym, string $name, ?string $phone, array $attributes = []): self
    {
        return static::create(array_merge([
            'gym_id' => $gym->id,
            'check_in_method' => 'manual',
            'is_guest' => true,
            'guest_name' => $name,
            'guest_phone' => $phone,
            'is_valid' => true,
            'validation_status' => 'valid',
        ], $attributes));
    }

    /**
     * Factory helper used by CheckInService for member check-ins.
     */
    public static function createMemberCheckIn(
        int $gymId,
        int $userId,
        string $method,
        ?int $membershipId = null,
        ?int $classScheduleId = null
    ): self {
        // Note: classScheduleId is accepted for future extension but not currently persisted
        return static::create([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'membership_id' => $membershipId,
            'check_in_method' => $method,
            'is_valid' => true,
            'validation_status' => 'valid',
        ]);
    }

    /**
     * Whether this connection's check_ins table carries guest_category.
     *
     * A gym on its own database migrates from database/migrations/tenant only,
     * so a column added to the shared schema is missing there until that gym is
     * provisioned. Somebody standing at the kiosk must still be able to sign in
     * — an optional field on their record is not worth turning them away for.
     * Memoised per database, so it costs one lookup per process.
     */
    public static function supportsGuestCategory(): bool
    {
        $connection = (new static)->getConnection();
        $key = $connection->getName().'@'.$connection->getDatabaseName();

        return static::$guestCategorySupport[$key] ??= $connection
            ->getSchemaBuilder()
            ->hasColumn('check_ins', 'guest_category');
    }

    /** @var array<string, bool> Memoised per database, not per gym. */
    protected static array $guestCategorySupport = [];

    /** Tests add and drop the column mid-process; the memo must not outlive it. */
    public static function flushGuestCategorySupport(): void
    {
        static::$guestCategorySupport = [];
        static::$hostMemberSupport = [];
    }

    /**
     * Whether this connection's check_ins table can say which member brought
     * a guest. Guarded like supportsGuestCategory(): a gym on its own
     * database gets the column only when its tenant migrations run.
     */
    public static function supportsHostMember(): bool
    {
        $connection = (new static)->getConnection();
        $key = $connection->getName().'@'.$connection->getDatabaseName();

        return static::$hostMemberSupport[$key] ??= $connection
            ->getSchemaBuilder()
            ->hasColumn('check_ins', 'host_member_id');
    }

    /** @var array<string, bool> Memoised per database, not per gym. */
    protected static array $hostMemberSupport = [];

    /**
     * Factory helper used by CheckInService for guest check-ins.
     */
    public static function createGuestCheckIn(
        int $gymId,
        string $name,
        ?string $email = null,
        ?string $phone = null,
        ?int $hostMemberId = null,
        ?int $userId = null,
        ?string $company = null,
        ?string $reasonForVisit = null,
        ?string $category = null
    ): self {
        $attributes = [
            'gym_id' => $gymId,
            'user_id' => $userId,
            'check_in_method' => 'guest',
            'is_guest' => true,
            'guest_name' => $name,
            'guest_phone' => $phone,
            'guest_company' => $company,
            'guest_reason_for_visit' => $reasonForVisit,
            'is_valid' => true,
            'validation_status' => 'valid',
            'status' => 'success',
        ];

        // Which of the four site-visitor tiles they tapped. A member's guest
        // taps none of them, so this stays null for them — and a gym whose
        // database has not been provisioned with the column signs them in
        // without it rather than refusing them at the door.
        if (static::supportsGuestCategory()) {
            $attributes['guest_category'] = VisitorCategory::normalise($category);
        }

        // The member who brought them. It was taken in here and then dropped,
        // so the per-member guest limit had nothing to count and never
        // stopped anybody.
        if ($hostMemberId !== null && static::supportsHostMember()) {
            $attributes['host_member_id'] = $hostMemberId;
        }

        return static::create($attributes);
    }

    /**
     * Create a failed check-in attempt record.
     */
    public static function createFailedAttempt(
        int $gymId,
        string $method,
        string $reason,
        ?int $userId = null,
        ?string $terminalId = null,
        ?string $ipAddress = null,
        array $additionalData = []
    ): self {
        return static::create(array_merge([
            'gym_id' => $gymId,
            'user_id' => $userId,
            'check_in_method' => $method,
            'status' => 'failed',
            'failure_reason' => $reason,
            'terminal_id' => $terminalId,
            'ip_address' => $ipAddress,
            'is_valid' => false,
            'validation_status' => $reason,
            'validation_message' => static::getFailureMessage($reason),
        ], $additionalData));
    }

    /**
     * Get a human-readable failure message.
     */
    protected static function getFailureMessage(string $reason): string
    {
        return match($reason) {
            'rate_limited' => 'Too many failed attempts. Please try again later.',
            'invalid_pin' => 'The PIN code you entered is invalid.',
            'fingerprint_not_recognized' => 'Your fingerprint was not recognized.',
            'fingerprint_ambiguous' => 'This fingerprint matches multiple members. Please contact staff.',
            'fingerprint_service_offline' => 'Fingerprint service is offline. Please contact staff.',
            'invalid_qr_code' => 'The QR code is invalid or expired.',
            'membership_expired' => 'Your membership has expired.',
            'no_membership' => 'No active membership found.',
            'awaiting_reception_payment' => 'You are yet to complete your payment at reception.',
            'membership_paused' => 'Your membership is currently paused.',
            'membership_not_started' => 'Your membership has not started yet. Please see reception.',
            'access_restricted' => 'Access is restricted at this time.',
            'already_checked_in' => 'You are already checked in.',
            'visit_limit_reached' => 'You have reached your visit limit.',
            'gym_at_capacity' => 'The gym is currently at capacity.',
            'member_not_found' => 'Member not found.',
            'held_at_desk' => 'Please see the front desk.',
            'passback_denied' => 'You are already signed in. Please see reception.',
            default => 'Check-in failed.',
        };
    }
}
