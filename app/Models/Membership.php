<?php

namespace App\Models;

use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use App\Support\GymReportingCache;
use Illuminate\Support\Str;

class Membership extends Model
{
    use HasFactory, SoftDeletes, BelongsToGym;

    public const STATUS_PENDING = 'pending';
    public const STATUS_ACTIVE = 'active';
    public const STATUS_PAUSED = 'paused';
    public const STATUS_CANCELLED = 'cancelled';
    public const STATUS_EXPIRED = 'expired';
    public const STATUS_AWAITING_RECEPTION_PAYMENT = 'awaiting_reception_payment';

    /** Money state, separate from status: is the membership paid up? */
    public const BILLING_OK = 'ok';
    public const BILLING_PAST_DUE = 'past_due';
    public const BILLING_PAYMENT_METHOD_REQUIRED = 'payment_method_required';

    /** How the next period gets paid. */
    public const RENEWAL_MODE_AUTOMATIC = 'automatic';
    public const RENEWAL_MODE_AT_GYM = 'at_gym';

    protected $fillable = [
        'uuid',
        'gym_id',
        'user_id',
        'membership_plan_id',
        'membership_number',
        'status',
        'start_date',
        'end_date',
        'next_billing_date',
        'billing_day',
        'activated_at',
        'paused_at',
        'cancelled_at',
        'expired_at',
        'renewed_at',
        'expiry_reminder_sent_at',
        'pause_days_used',
        'pause_days_allowed',
        'pause_resume_date',
        'classes_booked_this_period',
        'trainer_sessions_this_period',
        'check_ins_this_period',
        'last_check_in_at',
        'price_paid',
        'currency',
        'payment_method',
        'auto_renew',
        'billing_state',
        'past_due_since',
        'last_payment_failure_reason',
        'unpaid_reminder_sent_at',
        'unpaid_reminder_count',
        'renewal_preference_asked_at',
        'renewal_preference_source',
        'contract_ends_at',
        'unpaid_door_alert_sent_at',
        'last_billing_date',
        'last_payment_date',
        'renewal_count',
        'gocardless_subscription_id',
        'gocardless_mandate_id',
        'mandate_setup_url',
        'mandate_setup_id',
        'cancellation_reason',
        'cancellation_notes',
        'cancellation_requested_at',
        'cancelled_by',
        'previous_plan_id',
        'pending_plan_id',
        'plan_change_effective_date',
        'plan_changed_at',
        'dormant_at',
        'dormant_reason',
        'suspended_at',
        'suspended_reason',
        'notes',
    ];

    protected function casts(): array
    {
        return [
            'start_date' => 'date',
            'end_date' => 'date',
            'next_billing_date' => 'date',
            'billing_day' => 'integer',
            'pause_resume_date' => 'date',
            'activated_at' => 'datetime',
            'paused_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'expired_at' => 'datetime',
            'renewed_at' => 'datetime',
            'expiry_reminder_sent_at' => 'datetime',
            'last_check_in_at' => 'datetime',
            'last_billing_date' => 'date',
            'last_payment_date' => 'datetime',
            'price_paid' => 'decimal:2',
            'auto_renew' => 'boolean',
            'past_due_since' => 'datetime',
            'unpaid_reminder_sent_at' => 'datetime',
            'unpaid_reminder_count' => 'integer',
            'renewal_preference_asked_at' => 'datetime',
            'contract_ends_at' => 'date',
            'unpaid_door_alert_sent_at' => 'datetime',
            'dormant_at' => 'datetime',
            'suspended_at' => 'datetime',
            'plan_change_effective_date' => 'date',
            'plan_changed_at' => 'datetime',
            'cancellation_requested_at' => 'datetime',
        ];
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function ($membership) {
            if (empty($membership->uuid)) {
                $membership->uuid = (string) Str::uuid();
            }
            if (empty($membership->membership_number)) {
                $membership->membership_number = static::generateMembershipNumber();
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
        GymReportingCache::forgetForGym($model?->gym_id, ['memberships', 'dashboard', 'analytics', 'reporting']);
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

    public function membershipPlan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class);
    }

    /**
     * Alias relation used by some services/jobs (e.g. ProcessBilling).
     */
    public function plan(): BelongsTo
    {
        return $this->belongsTo(MembershipPlan::class, 'membership_plan_id');
    }

    public function cancelledByUser(): BelongsTo
    {
        return $this->belongsTo(User::class, 'cancelled_by');
    }

    public function classBookings(): HasMany
    {
        return $this->hasMany(ClassBooking::class);
    }

    public function checkIns(): HasMany
    {
        return $this->hasMany(CheckIn::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    // Scopes
    public function scopeActive($query)
    {
        return $query->where('status', 'active');
    }

    public function scopePaused($query)
    {
        return $query->where('status', 'paused');
    }

    public function scopeExpired($query)
    {
        return $query->where('status', 'expired');
    }

    public function scopeCancelled($query)
    {
        return $query->where('status', 'cancelled');
    }

    /**
     * Scope memberships for a given gym.
     */
    /**
     * Leaves out members who are on their way out: a cancellation booked for
     * the end of the period, or a GDPR erasure (a cancellation date and no
     * request). A member who gave notice and then paid again is kept. Paying
     * at the till, the kiosk or online renews the same membership and leaves
     * the cancellation columns as they were, so the renewal coming after the
     * request is the only sign that they stayed.
     */
    public function scopeNotLeaving($query)
    {
        return $query->where(function ($query) {
            $query
                ->where(function ($query) {
                    $query->whereNull('cancellation_requested_at')->whereNull('cancelled_at');
                })
                ->orWhere(function ($query) {
                    $query->whereNotNull('cancellation_requested_at')
                        ->whereColumn('renewed_at', '>', 'cancellation_requested_at');
                });
        });
    }

    /**
     * Leaves out memberships that ran out without renewing: not set to rebill
     * and past their end date. Nothing moves these to expired, so the status
     * column still says active. The members list shows them as no membership
     * (MembersIndexPayload::whereNotLapsed); anything counting active
     * memberships adds this to count the same people. Columns are qualified
     * because the reports join membership_plans.
     */
    public function scopeNotLapsed($query)
    {
        return $query->where(function ($query) {
            $query->where('memberships.auto_renew', true)
                ->orWhereNull('memberships.end_date')
                ->orWhere('memberships.end_date', '>=', today()->toDateString());
        });
    }

    /**
     * The other side of scopeNotLapsed().
     */
    public function scopeLapsed($query)
    {
        return $query->where('memberships.auto_renew', false)
            ->whereNotNull('memberships.end_date')
            ->where('memberships.end_date', '<', today()->toDateString());
    }

    public function scopeForGym($query, int $gymId)
    {
        return $query->where('gym_id', $gymId);
    }

    // Status checks
    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isPaused(): bool
    {
        return $this->status === self::STATUS_PAUSED;
    }

    public function isExpired(): bool
    {
        return $this->status === self::STATUS_EXPIRED ||
               ($this->end_date && now()->greaterThan($this->end_date->copy()->endOfDay()));
    }

    public function isCancelled(): bool
    {
        return $this->status === self::STATUS_CANCELLED;
    }

    /**
     * Cancelled "at the end of the period": it keeps running until its end
     * date, with the day it stops recorded. cancelMembership sets
     * cancellation_requested_at and cancelled_at for this; a cancellation
     * made straight away sets the status instead.
     */
    public function hasScheduledCancellation(): bool
    {
        return ! $this->isCancelled() && $this->cancellation_requested_at !== null;
    }

    /**
     * Stamped with a cancellation date but never cancelled through the
     * cancel flow: a GDPR erasure sets cancelled_at and leaves the status as
     * it was. The nightly run does not charge it, and nothing staff or the
     * member do to its renewal should bring it back.
     */
    public function hasCancellationDateOnly(): bool
    {
        return ! $this->isCancelled()
            && $this->cancelled_at !== null
            && $this->cancellation_requested_at === null;
    }

    public function isAwaitingReceptionPayment(): bool
    {
        return $this->status === self::STATUS_AWAITING_RECEPTION_PAYMENT;
    }

    /**
     * Why the member cannot put this membership on Direct Debit themselves
     * ('cancelled' or 'unpaid'), or null when they can.
     *
     * Finishing the mandate marks the membership active and starts a
     * subscription, and takes nothing when the next payment is not due yet.
     * That started a membership waiting to be paid for at reception without
     * a payment, and brought back one the gym had cancelled. A membership
     * cancelled at the end of its period kept its end date as well, so the
     * new subscription went on collecting after the member was shut out.
     *
     * An expired membership is not held back by an old cancellation: the
     * member pays for a new period to come back. A pending membership sold
     * as Direct Debit is waiting for this mandate.
     */
    public function directDebitSwitchBlock(): ?string
    {
        if ($this->isCancelled() || $this->hasCancellationDateOnly()) {
            return 'cancelled';
        }

        if ($this->hasScheduledCancellation() && $this->status !== self::STATUS_EXPIRED) {
            return 'cancelled';
        }

        if ($this->isAwaitingReceptionPayment()
            || ($this->status === self::STATUS_PENDING && $this->payment_method !== 'direct_debit')) {
            return 'unpaid';
        }

        return null;
    }

    /**
     * Staff can sell a membership that starts on a later date. It is active
     * from the day it is sold (so it counts as the member's membership and
     * is billed from its own start), but it does not let them in yet.
     *
     * The start date is taken as it stands. A sign-up recorded by a Stripe
     * or GoCardless webhook, which runs on UTC, is dated on the gym's own
     * clock when it is made (nowAtGym), so it has started the day it is
     * paid for. Guessing that from created_at could not tell it apart from a
     * start staff chose for tomorrow, and let that member in the evening
     * before at gyms west of UTC.
     */
    public function hasNotStarted(): bool
    {
        return $this->start_date instanceof Carbon
            && $this->start_date->copy()->startOfDay()->gt(now()->startOfDay());
    }

    /**
     * Now on the gym's own clock, for dating a membership sold now. A
     * webhook or the nightly run works on UTC, and west of UTC in the gym's
     * evening that date is already tomorrow: the member who had just paid
     * was turned away until midnight, and billed from the wrong day. In a
     * request for the gym this is the same as now().
     */
    public static function nowAtGym(?Gym $gym): Carbon
    {
        $timezone = trim((string) ($gym?->timezone ?? ''));
        if ($timezone === '') {
            return now();
        }

        try {
            return now(new \DateTimeZone($timezone));
        } catch (\Throwable) {
            return now();
        }
    }

    /**
     * A day pass, single session or other one-off plan whose last day has
     * gone. Nothing moves these to expired, so they stay "active" for good.
     * Counting one as a running membership gave a one-time visitor member
     * prices for ever and stopped staff selling them a proper plan.
     *
     * Only when it will never be charged again: a membership that renews
     * automatically is still running whatever its end date says, so selling
     * a second one beside it could bill the member twice.
     */
    public function isLapsedOneOffPass(): bool
    {
        if ($this->status !== self::STATUS_ACTIVE || (bool) $this->auto_renew) {
            return false;
        }

        if (! $this->end_date instanceof Carbon || ! now()->greaterThan($this->end_date->copy()->endOfDay())) {
            return false;
        }

        // A plan the gym has since deleted still says what was sold.
        $plan = $this->membershipPlan ?? $this->membershipPlan()->withTrashed()->first();

        return $plan instanceof MembershipPlan && $plan->isOneOff();
    }

    public function isOverdue(): bool
    {
        $daysLeft = $this->renewal_days_left;
        return is_int($daysLeft) && $daysLeft < 0;
    }

    public function canRenew(): bool
    {
        return in_array($this->status, [self::STATUS_ACTIVE, self::STATUS_EXPIRED], true) && !$this->isCancelled();
    }

    public function canPause(): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        return $this->pause_days_used < $this->pause_days_allowed;
    }

    public function canCancel(): bool
    {
        if (!in_array($this->status, [
            self::STATUS_PENDING,
            self::STATUS_ACTIVE,
            self::STATUS_PAUSED,
            self::STATUS_AWAITING_RECEPTION_PAYMENT,
        ], true)) {
            return false;
        }

        return !$this->hasMinimumContractTermRemaining();
    }

    public function minimumContractEndDate(): ?Carbon
    {
        // The date fixed at sign-up wins: editing the plan's term later must
        // not move contracts people have already signed.
        if ($this->contract_ends_at instanceof Carbon) {
            return $this->contract_ends_at->copy()->startOfDay();
        }

        if (!$this->start_date instanceof Carbon) {
            return null;
        }

        $plan = $this->membershipPlan;
        if (!$plan) {
            return null;
        }

        return $plan->contractMinimumEndDate($this->start_date);
    }

    /**
     * A contract membership whose minimum term has not run out yet.
     */
    public function isUnderContract(): bool
    {
        if (!$this->membershipPlan?->isContract()) {
            return false;
        }

        return $this->hasMinimumContractTermRemaining();
    }

    /**
     * Whether the last recurring payment failed and has not been made good.
     */
    public function isPastDue(): bool
    {
        return $this->billing_state === self::BILLING_PAST_DUE;
    }

    /**
     * The member wants automatic renewal but has no card or Direct Debit on
     * file yet. Access is not blocked; the next due date is where it bites.
     */
    public function needsPaymentMethod(): bool
    {
        return $this->billing_state === self::BILLING_PAYMENT_METHOD_REQUIRED;
    }

    /**
     * 'automatic' (card or Direct Debit taken when due) or 'at_gym' (the
     * member pays at the kiosk or reception when the period is up).
     */
    public function renewalMode(): string
    {
        return $this->auto_renew ? self::RENEWAL_MODE_AUTOMATIC : self::RENEWAL_MODE_AT_GYM;
    }

    /**
     * Hook used by Payment::markAsSuccessful for recurring payments: the
     * membership is paid up again.
     */
    public function recordSuccessfulPayment(?Payment $payment = null): void
    {
        app(\App\Services\MembershipBillingStateService::class)->recordSuccess($this, $payment);
    }

    public function hasMinimumContractTermRemaining(): bool
    {
        $minimumEndDate = $this->minimumContractEndDate();
        if (!$minimumEndDate) {
            return false;
        }

        return now()->startOfDay()->lt($minimumEndDate->copy()->startOfDay());
    }

    /**
     * Determine whether the member is allowed to access the gym right now,
     * based on membership status and plan access windows.
     */
    /**
     * @param  bool  $withinGracePeriod  the member's payment is late but the
     *                                    gym's grace period lets them in; the
     *                                    time rules below still apply
     */
    public function canAccessNow(bool $withinGracePeriod = false): bool
    {
        if ($this->isCancelled() || $this->isExpired() || $this->isPaused()) {
            return false;
        }

        // Nothing checked the start date, so a membership sold today to start
        // next month let the member in straight away.
        if ($this->hasNotStarted()) {
            return false;
        }

        if (! $withinGracePeriod && ($this->isOverdue() || $this->isPastDue())) {
            return false;
        }

        $plan = $this->membershipPlan;
        if (!$plan) {
            return true;
        }

        // 24/7 access overrides any time-based rules
        if ($plan->has_24_7_access) {
            return true;
        }

        $accessHours = $plan->access_hours ?? null;
        if (!$accessHours) {
            // No explicit restriction configured
            return true;
        }

        $now = now();
        $dayKey = strtolower($now->format('D')); // mon, tue, ...
        $dayConfig = $accessHours[$dayKey] ?? null;

        if (!$dayConfig || empty($dayConfig['enabled'])) {
            return false;
        }

        $start = $dayConfig['from'] ?? null;
        $end = $dayConfig['to'] ?? null;

        if (!$start || !$end) {
            // Treat missing window as unrestricted for that day
            return true;
        }

        $currentTime = $now->format('H:i');
        return $currentTime >= $start && $currentTime <= $end;
    }

    /**
     * Check whether this membership has reached any configured visit limit.
     *
     * Visits are counted from the check-in rows rather than the cached
     * check_ins_this_period counter, which can drift or miss a reset. See
     * visitsBetween() for what counts as a visit and visitPeriodBounds() for
     * which days make up "this period".
     */
    public function hasReachedVisitLimit(): bool
    {
        $plan = $this->membershipPlan;
        if (!$plan) {
            return false;
        }

        // Generic per-period visit limit (if configured on the plan).
        // Treat null/0/negative as "unlimited" (defensive against accidental 0 values).
        $periodLimit = (int) ($plan->visit_limit_per_period ?? 0);
        if ($periodLimit > 0) {
            $bounds = $this->visitPeriodBounds($plan);

            if ($bounds !== null && $this->visitsBetween($bounds[0], $bounds[1]) >= $periodLimit) {
                return true;
            }
        }

        // Optional per-day access limit.
        $perDayLimit = (int) ($plan->max_access_per_day ?? 0);
        if ($perDayLimit > 0) {
            $today = now()->startOfDay();

            if ($this->visitsBetween($today, $today->copy()->addDay()) >= $perDayLimit) {
                return true;
            }
        }

        return false;
    }

    /**
     * How many visits the member made on this membership from $from up to
     * (not including) $before.
     *
     * A visit is a sign-in that brought the member in. A repeat scan just
     * after it (the barrier did not turn, a retry on the kiosk, a tap at a
     * second door) is saved as a sign-in row of its own, but it is not a new
     * visit: CheckInService does not count it, and neither may the limit.
     * Counting every row, a member on "8 visits a month" who double-tapped a
     * few times was turned away before they had used the visits they paid
     * for. CheckIn::visitStarts() decides which rows began a visit, the same
     * test the kiosk ran when it let the member in. A member who comes back
     * later without having signed out is on a new visit.
     *
     * Visits at a linked gym count too: they are made on this membership.
     */
    public function visitsBetween(Carbon $from, ?Carbon $before = null): int
    {
        // Every gym: a visit at a linked gym uses this membership too, and
        // the gym scope in use would hide it. The hours before $from are read
        // too, so a visit that began before $from marks a scan after it as a
        // repeat. By member rather than membership, so an open visit on an
        // earlier membership still makes the next scan a repeat, the way the
        // kiosk judged it.
        $rows = CheckIn::query()
            ->withoutGlobalScope('gym')
            ->where('user_id', (int) $this->user_id)
            ->successful()
            ->where('checked_in_at', '>=', $from->copy()->subHours(CheckIn::PRESENCE_HOURS))
            ->when($before, fn ($query) => $query->where('checked_in_at', '<', $before))
            ->orderBy('checked_in_at')
            ->orderBy('id')
            ->get(['id', 'gym_id', 'membership_id', 'check_in_method', 'checked_in_at', 'checked_out_at'])
            ->values();

        $starts = CheckIn::visitStarts($rows);
        $visits = 0;

        foreach ($rows as $index => $row) {
            if ($starts[$index]
                && (int) $row->membership_id === (int) $this->id
                && $row->checked_in_at->greaterThanOrEqualTo($from)) {
                $visits++;
            }
        }

        return $visits;
    }

    /**
     * The visit-limit period today falls in: its first day, and the first
     * day of the next one (null when it runs on with no end).
     *
     * Periods are counted back from the day the member's paid time runs
     * out: the next billing date on automatic renewal, otherwise the end
     * date. Buying three months at the till, or renewing early, moves that
     * day on by whole periods and leaves the periods where they were.
     * Measured from the last payment to the paid-through date instead, as
     * this used to be, three months bought at once became one period with a
     * single month's visits, and an early renewal started a fresh count in
     * the middle of a period, forgetting the visits already used.
     *
     * A fixed term's end date is its last day, not the day after, so that
     * day counts with the period before it rather than as a one-day period
     * with a whole allowance of its own. A term past its last day that is
     * not yet marked expired is judged on its last period.
     *
     * With no paid-through day the periods run on from the last payment (or
     * the start date), one period at a time. A plan with no period length
     * keeps its whole paid term as one period.
     *
     * Anything that moves the paid-through day by less than a whole period
     * (a freeze, a free extension, an end date edited by hand) moves every
     * boundary with it, and that is accepted, not an accident. The period
     * in progress then starts part-way through the old one, so visits made
     * before the new boundary count towards the period before it, and the
     * membership's first period comes out short with a whole allowance.
     * Both err towards the member, never against them. A term too long to
     * count back through (more than 2000 periods, such as a daily plan paid
     * years ahead) is counted as one period, the way every term used to be.
     *
     * @return array{0: Carbon, 1: ?Carbon}|null
     */
    private function visitPeriodBounds(MembershipPlan $plan): ?array
    {
        $today = now()->startOfDay();
        $day = fn ($date) => $date ? Carbon::instance($date)->startOfDay() : null;

        $lastDay = $this->auto_renew ? null : $day($this->end_date);
        $paidUntil = $this->auto_renew
            ? $day($this->next_billing_date)
            : ($lastDay ?? $day($this->next_billing_date));
        $anchor = $day($this->last_billing_date ?? $this->start_date);

        if ($paidUntil === null) {
            if ($anchor === null) {
                return null;
            }

            return $this->visitPeriodAround($anchor, $plan, $today) ?? [$anchor, null];
        }

        $lookup = $lastDay !== null && $today->greaterThanOrEqualTo($lastDay)
            ? $lastDay->copy()->subDay()
            : $today;

        $bounds = $this->visitPeriodAround($paidUntil, $plan, $lookup);

        if ($bounds === null) {
            if ($anchor === null) {
                return null;
            }

            $bounds = [$anchor, $paidUntil];
        }

        if ($lastDay !== null && $bounds[1]->greaterThanOrEqualTo($lastDay)) {
            $bounds[1] = $lastDay->copy()->addDay();
        }

        return $bounds;
    }

    /**
     * The period $day falls in, counting whole periods back (or on) from
     * $edge, which is always a boundary between two periods. Null when the
     * plan has no period length.
     *
     * @return array{0: Carbon, 1: Carbon}|null
     */
    private function visitPeriodAround(Carbon $edge, MembershipPlan $plan, Carbon $day): ?array
    {
        // Bounded like classPeriodAt(): a daily plan paid years ahead cannot spin.
        if ($day->lessThan($edge)) {
            $end = $edge->copy();
            for ($step = 1; $step <= 2000; $step++) {
                $start = $this->renewalLengthFrom($edge, $plan, -$step);
                if ($start === null || $start->greaterThanOrEqualTo($end)) {
                    return null;
                }

                if ($start->lessThanOrEqualTo($day)) {
                    return [$start, $end];
                }

                $end = $start;
            }

            return null;
        }

        $start = $edge->copy();
        for ($step = 1; $step <= 2000; $step++) {
            $end = $this->renewalLengthFrom($edge, $plan, $step);
            if ($end === null || $end->lessThanOrEqualTo($start)) {
                return null;
            }

            if ($end->greaterThan($day)) {
                return [$start, $end];
            }

            $start = $end;
        }

        return null;
    }

    // Actions
    public function activate(): void
    {
        $this->update([
            'status' => 'active',
            'activated_at' => now(),
        ]);
        $this->membershipPlan->incrementMemberCount();
    }

    public function pause(?\DateTimeInterface $resumeDate = null, ?string $reason = null): void
    {
        $attributes = [
            'status' => 'paused',
            'paused_at' => now(),
        ];

        if ($resumeDate) {
            $attributes['pause_resume_date'] = $resumeDate;
        }

        if ($reason) {
            $attributes['notes'] = $this->notes
                ? $this->notes . "\n\nPaused: {$reason}"
                : "Paused: {$reason}";
        }

        $this->update($attributes);
    }

    public function resume(): void
    {
        $pausedDays = $this->paused_at ? now()->diffInDays($this->paused_at) : 0;
        
        $this->update([
            'status' => 'active',
            'pause_days_used' => $this->pause_days_used + $pausedDays,
            'paused_at' => null,
            'end_date' => $this->end_date?->addDays($pausedDays),
        ]);
    }

    public function cancel(int|string|null $cancelledBy = null, ?string $reason = null, ?string $notes = null): void
    {
        // Backwards-compat: allow calls like cancel($reason) from older services.
        if (is_string($cancelledBy) && $reason === null && $notes === null) {
            $reason = $cancelledBy;
            $cancelledBy = null;
        }

        $this->update([
            'status' => 'cancelled',
            'cancelled_at' => now(),
            'cancelled_by' => $cancelledBy,
            'cancellation_reason' => $reason,
            'cancellation_notes' => $notes,
        ]);

        $this->membershipPlan->decrementMemberCount();
    }

    public function expire(): void
    {
        $this->update([
            'status' => 'expired',
            'expired_at' => now(),
        ]);
        $this->membershipPlan->decrementMemberCount();
    }

    // Helpers
    public function canBookClass(): bool
    {
        if (!$this->isActive()) {
            return false;
        }

        if ($this->isOverdue() || $this->isPastDue()) {
            return false;
        }

        if (!$this->membershipPlan->has_class_access) {
            return false;
        }

        $limit = $this->membershipPlan->class_bookings_per_period;
        if ($limit !== null && $this->classesBookedThisPeriod() >= $limit) {
            return false;
        }

        return true;
    }

    /**
     * How many of the plan's class bookings the member has used this billing
     * period, counted from the booking rows.
     *
     * The classes_booked_this_period column only ever went up: nothing reset
     * it at renewal and nothing gave a credit back on cancel, so a monthly
     * limit became a lifetime one. Counting the rows, the same way the visit
     * limit counts check-ins, starts again with each new period and drops a
     * cancelled booking on its own.
     *
     * A booking counts once it holds a place (confirmed, attended or a
     * no-show). A late cancellation still counts: the member kept the place
     * until too late for anyone else to take it. A waitlisted booking does
     * not count until it is promoted.
     *
     * Bookings are counted by the date of the class, and every class from
     * the start of this period onwards counts, including ones booked ahead.
     * Counting by the day the booking was made let a member book next
     * month's classes at the end of this month and then get a full new
     * allowance on top of them at renewal.
     */
    public function classesBookedThisPeriod(): int
    {
        return $this->classCreditBookings($this->classPeriodStart())->count();
    }

    /**
     * How many of the classes counted in classesBookedThisPeriod() are on or
     * after the day the next period starts: classes booked ahead. The member
     * portal says so, or "4 of 4 used this period" looked wrong to a member
     * who had only been to two classes.
     */
    public function classesBookedAheadOfThisPeriod(): int
    {
        $bounds = $this->classPeriodBounds();
        if ($bounds === null || $bounds[1] === null) {
            return 0;
        }

        return $this->classCreditBookings($bounds[1])->count();
    }

    /**
     * The booking rows that use a class credit, for classes from
     * $periodStart on (all of them when it is null), and before $before
     * when that is given.
     */
    private function classCreditBookings(?Carbon $periodStart, ?Carbon $before = null): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        $bookings = $this->classBookings()
            // A linked-gym booking still uses this membership's credit.
            ->withoutGlobalScope('gym')
            ->where(function ($query) {
                $query->whereIn('status', ['confirmed', 'attended', 'no_show'])
                    ->orWhere(function ($query) {
                        // A row cancelled while it was still waiting keeps
                        // its waitlist number and never got confirmed_at.
                        // Older code flagged those late too; they never held
                        // a place, so they use no credit.
                        $query->where('status', 'cancelled')
                            ->where('late_cancellation', true)
                            ->where(function ($query) {
                                $query->whereNotNull('confirmed_at')->orWhereNull('waitlist_position');
                            });
                    });
            });

        if ($periodStart || $before) {
            // Plain subquery so the gym scope on sessions cannot hide a
            // linked gym's class. A session the gym deleted uses no credit.
            $bookings->whereIn('class_schedule_id', function ($query) use ($periodStart, $before) {
                $query->select('id')
                    ->from('class_schedules')
                    ->when($periodStart, fn ($query) => $query->where('starts_at', '>=', $periodStart))
                    ->when($before, fn ($query) => $query->where('starts_at', '<', $before))
                    ->whereNull('deleted_at');
            });
        }

        return $bookings;
    }

    /**
     * The first day of the current class-credit period.
     */
    public function classPeriodStart(): ?Carbon
    {
        return $this->classPeriodBounds()[0] ?? null;
    }

    /**
     * The current class-credit period: its first day, and the first day of
     * the next one (null when the membership has no plan to measure by).
     *
     * Anchored on the later of the last payment and the start date. Some
     * memberships have no billing date at all, and staff renewals at the
     * desk move renewed_at but not last_billing_date; anchored on
     * last_billing_date alone, those periods never started again and the
     * monthly limit became a lifetime one.
     *
     * A desk renewal restarts the period only when the member's paid time
     * had run out before it, like a lapsed member coming back: they have
     * just paid for a fresh stretch that starts on the renewal day. A
     * renewal made while paid time was still running adds its time after
     * that (MembershipService::renewMembership() extends from the old
     * paid-through date), so restarting the count there gave the member a
     * fresh allowance mid-period on top of the one the renewal paid for.
     * See renewalStartedAfterCoverRanOut().
     *
     * Judged against the first period after the anchor, as it once was,
     * every renewal after the first month counted as a lapse: a member
     * paying monthly in cash at the desk got a fresh allowance at each
     * renewal, sometimes a whole one for a couple of days. Judged on
     * whether any credit had been used, a lapsed member who had used their
     * classes before the lapse stayed locked out of the month they had just
     * paid for.
     *
     * The anchor then rolls forward one billing period at a time up to
     * today, so a membership with no payment or renewal recorded since still
     * gets a fresh allowance each period, as its plan says. Each period is
     * worked out from the anchor itself: chaining month on month let the
     * day drift (31 Jan, 28 Feb, 28 Mar, ...) away from the billing day.
     *
     * @return array{0: Carbon, 1: ?Carbon}|null
     */
    private function classPeriodBounds(): ?array
    {
        $today = now()->startOfDay();
        $day = fn ($date) => $date ? Carbon::instance($date)->startOfDay() : null;

        $base = collect([$day($this->last_billing_date), $day($this->start_date)])->filter();
        $renewedAt = $day($this->renewed_at);
        if ($renewedAt !== null && $renewedAt->greaterThan($today)) {
            $renewedAt = null;
        }

        if ($base->isEmpty() && $renewedAt === null) {
            return null;
        }

        // A date still to come (a membership starting next week) is no
        // anchor for today; fall back to the earliest one we have.
        $anchor = $base->filter(fn (Carbon $date) => $date->lessThanOrEqualTo($today))->max()
            ?? $base->min()
            ?? $renewedAt;

        $plan = $this->membershipPlan;
        if (!$plan) {
            // No period length to judge the renewal by; the latest date wins.
            return [collect([$anchor, $renewedAt])->filter()->max(), null];
        }

        if ($renewedAt !== null && $renewedAt->greaterThan($anchor)) {
            $restart = $this->renewalStartedAfterCoverRanOut($plan, $renewedAt);

            if ($restart === null) {
                // No paid-through date to judge by (edited since, or a plan
                // with no length). Restart only when that cannot hand out a
                // second allowance: nothing used earlier in the period the
                // renewal fell in. This is the only path here that queries.
                [$renewalPeriodStart] = $this->classPeriodAt($anchor, $plan, $renewedAt);

                $restart = !($renewalPeriodStart->lessThan($renewedAt)
                    && $this->classCreditBookings($renewalPeriodStart, $renewedAt)->exists());
            }

            if ($restart) {
                $anchor = $renewedAt;
            }
        }

        return $this->classPeriodAt($anchor, $plan, $today);
    }

    /**
     * Whether the desk renewal on $renewedAt came after the member's paid
     * time had run out. Null when that cannot be told.
     *
     * MembershipService::renewMembership() extends the paid-through date
     * (next_billing_date on auto-renew, end_date otherwise) from the later
     * of that date and the renewal day. After a lapse it starts from the
     * renewal day, so the new paid-through date is a whole number of
     * renewal lengths after it. Renewed while paid time was still running,
     * it is later than that by the time that was left.
     *
     * A day either way still counts as a lapse: renewed_at is a time, and
     * can read back as the day before or after in another zone. Renewing
     * the day before the paid time ran out starts the new allowance one day
     * early, no more.
     */
    private function renewalStartedAfterCoverRanOut(MembershipPlan $plan, Carbon $renewedAt): ?bool
    {
        $paidThrough = $this->auto_renew ? $this->next_billing_date : $this->end_date;
        if ($paidThrough === null) {
            return null;
        }

        $paidThrough = Carbon::instance($paidThrough)->startOfDay();
        if ($paidThrough->lessThanOrEqualTo($renewedAt)) {
            // Moved back by hand since the renewal: nothing to measure.
            return null;
        }

        $earliest = $paidThrough->copy()->subDay();
        $latest = $paidThrough->copy()->addDay();

        // Bounded like classPeriodAt(): a renewal is a handful of lengths.
        $date = $renewedAt->copy();
        for ($step = 1; $step <= 400; $step++) {
            $next = $this->renewalLengthFrom($date, $plan);
            if ($next === null || $next->lessThanOrEqualTo($date)) {
                return null;
            }

            $date = $next;

            if ($date->greaterThan($latest)) {
                return false;
            }

            if ($date->greaterThanOrEqualTo($earliest)) {
                return true;
            }
        }

        return null;
    }

    /**
     * The paid-through date one renewal after $from, worked out the way
     * MembershipService::renewMembership() does it: a billing period on
     * auto-renew (calculateNextBillingDate), otherwise the plan's length
     * (calculateEndDate, with the length inferred from the billing period).
     * Null when the plan has no length. Keep in step with those two.
     *
     * $steps renewals on, measured from $from each time so month lengths
     * cannot shift the day; a negative number counts back (the visit limit
     * finds its periods that way).
     */
    private function renewalLengthFrom(Carbon $from, MembershipPlan $plan, int $steps = 1): ?Carbon
    {
        if ($this->auto_renew) {
            return $this->classPeriodStepFrom($from, $plan, $steps);
        }

        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';
        $interval = max(1, (int) ($plan->billing_interval ?? 1));

        if ($period === 'bi_annual' && $plan->duration_days === null) {
            return $from->copy()->addMonthsNoOverflow(6 * $interval * $steps);
        }

        // A session pass lasts the day it is bought: no length to measure.
        if ($period === 'per_session') {
            return null;
        }

        if ($plan->duration_days !== null) {
            $days = (int) $plan->duration_days;

            return $days > 0 ? $from->copy()->addDays($days * $steps) : null;
        }

        $days = match ($period) {
            'daily' => $interval,
            'weekly' => 7 * $interval,
            'monthly' => 30 * $interval,
            'quarterly' => 90 * $interval,
            'bi_annual' => 182 * $interval,
            'yearly' => 365 * $interval,
            'one_time', 'one-time' => 1,
            default => null,
        };

        return $days !== null ? $from->copy()->addDays($days * $steps) : null;
    }

    /**
     * The class-credit period that $day falls in, counting whole billing
     * periods on from $anchor: its first day, and the first day of the next.
     *
     * @return array{0: Carbon, 1: ?Carbon}
     */
    private function classPeriodAt(Carbon $anchor, MembershipPlan $plan, Carbon $day): array
    {
        // Bounded so a daily plan with an anchor years back cannot spin.
        $start = $anchor;
        for ($step = 1; $step <= 2000; $step++) {
            $next = $this->classPeriodStepFrom($anchor, $plan, $step);

            if ($next->greaterThan($day) || $next->lessThanOrEqualTo($start)) {
                return [$start, $next->greaterThan($start) ? $next : null];
            }

            $start = $next;
        }

        return [$start, null];
    }

    /**
     * The day $steps billing periods after $anchor. Mirrors
     * MembershipPlan::billingPeriodWindow() for one step, but measures every
     * step from the anchor so month lengths cannot shift the day.
     */
    private function classPeriodStepFrom(Carbon $anchor, MembershipPlan $plan, int $steps): Carbon
    {
        $start = $anchor->copy()->startOfDay();
        $interval = max(1, (int) ($plan->billing_interval ?? 1)) * $steps;
        $period = MembershipPlan::normalizeBillingPeriod((string) ($plan->billing_period ?? 'monthly')) ?? 'monthly';

        return match ($period) {
            'daily' => $start->addDays($interval),
            'weekly' => $start->addWeeks($interval),
            'quarterly' => $start->addMonthsNoOverflow(3 * $interval),
            'bi_annual' => $start->addMonthsNoOverflow(6 * $interval),
            'yearly' => $start->addYearsNoOverflow($interval),
            'per_session' => $start->addDays($steps),
            default => $start->addMonthsNoOverflow($interval),
        };
    }

    public function getDaysRemainingAttribute(): ?int
    {
        if (!$this->end_date || $this->end_date->isPast()) {
            return 0;
        }
        return now()->diffInDays($this->end_date);
    }

    public function getPaymentMethodDisplayAttribute(): ?string
    {
        $method = strtolower(trim((string) $this->payment_method));
        if ($method === '') {
            return null;
        }

        return match ($method) {
            'direct_debit' => 'Direct Debit',
            'card' => 'Card',
            'cash' => 'Cash',
            'bank_transfer' => 'Bank Transfer',
            default => ucfirst(str_replace('_', ' ', $method)),
        };
    }

    /**
     * The date the membership is expected to renew (billing) or end.
     *
     * For auto-renewing plans, this is the next billing date.
     * For non-renewing plans, we fall back to the end date.
     */
    public function getRenewalDateAttribute(): ?Carbon
    {
        if ($this->auto_renew && $this->next_billing_date) {
            return $this->next_billing_date;
        }

        return $this->end_date;
    }

    /**
     * Days until renewal (positive), or days overdue (negative).
     */
    public function getRenewalDaysLeftAttribute(): ?int
    {
        $renewalDate = $this->renewal_date;
        if (!$renewalDate) {
            return null;
        }

        return now()->startOfDay()->diffInDays($renewalDate->startOfDay(), false);
    }

    public function getPauseDaysRemainingAttribute(): int
    {
        return max(0, $this->pause_days_allowed - $this->pause_days_used);
    }

    public static function generateMembershipNumber(): string
    {
        return 'MS' . now()->format('ymd') . strtoupper(Str::random(6));
    }

    public function resetPeriodCounters(): void
    {
        $this->update([
            'classes_booked_this_period' => 0,
            'trainer_sessions_this_period' => 0,
            'check_ins_this_period' => 0,
        ]);
    }
}
