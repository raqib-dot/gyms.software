<?php

namespace App\Models;

use App\Support\DatabaseSessionZone;
use App\Traits\BelongsToGym;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A gym's saved instruction to email one of its own reports on a repeating
 * schedule. Distinct from ReportSchedule, which is the admin-node concept.
 */
class GymReportSchedule extends Model
{
    use BelongsToGym;

    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCIES = [self::FREQUENCY_DAILY, self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY];

    public const REPORT_TYPES = ['overview', 'revenue', 'memberships', 'attendance', 'classes'];

    protected $fillable = [
        'uuid',
        'gym_id',
        'created_by',
        'name',
        'report_type',
        'frequency',
        'day_of_week',
        'day_of_month',
        'send_at',
        'timezone',
        'recipients',
        'is_active',
        'next_run_at',
        'last_run_at',
        'last_status',
        'last_error',
    ];

    protected function casts(): array
    {
        return [
            'recipients' => 'array',
            'is_active' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
    }

    /**
     * Schedules are stored in the central DB even in multi_db mode: the
     * scheduler reads every gym's due schedules in one query, with no gym
     * database selected.
     */
    protected function usesTenantConnection(): bool
    {
        return false;
    }

    protected static function boot(): void
    {
        parent::boot();

        static::creating(function (self $schedule): void {
            if (empty($schedule->uuid)) {
                $schedule->uuid = (string) Str::uuid();
            }
        });
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function scopeDue(Builder $query, ?Carbon $now = null): Builder
    {
        return $query->where('is_active', true)
            ->whereNotNull('next_run_at')
            ->where('next_run_at', '<=', $now ?? now());
    }

    /**
     * The next moment this schedule should send, expressed in the DB
     * session's current UTC offset so it can be saved straight into
     * next_run_at (see inSessionOffset).
     *
     * `$after` is the point to search forward from — the previous run for a
     * reschedule, or now for a freshly saved schedule.
     */
    public function computeNextRunAt(?Carbon $after = null): Carbon
    {
        $timezone = $this->timezone ?: 'UTC';
        $after = ($after ?? now())->copy()->setTimezone($timezone);

        [$hour, $minute] = $this->sendAtParts();

        $candidate = $after->copy()->setTime($hour, $minute, 0);

        return match ($this->frequency) {
            self::FREQUENCY_DAILY => $this->nextDaily($candidate, $after),
            self::FREQUENCY_MONTHLY => $this->nextMonthly($candidate, $after),
            default => $this->nextWeekly($candidate, $after),
        };
    }

    /**
     * @return array{0: int, 1: int}
     */
    private function sendAtParts(): array
    {
        $raw = (string) ($this->send_at ?? '07:00:00');
        $parts = explode(':', $raw);

        return [
            max(0, min(23, (int) ($parts[0] ?? 7))),
            max(0, min(59, (int) ($parts[1] ?? 0))),
        ];
    }

    private function nextDaily(Carbon $candidate, Carbon $after): Carbon
    {
        if ($candidate->lte($after)) {
            $candidate->addDay();
        }

        return $this->inSessionOffset($candidate);
    }

    private function nextWeekly(Carbon $candidate, Carbon $after): Carbon
    {
        $target = $this->day_of_week === null ? 1 : max(0, min(6, (int) $this->day_of_week));

        while ($candidate->dayOfWeek !== $target || $candidate->lte($after)) {
            $candidate->addDay();
        }

        return $this->inSessionOffset($candidate);
    }

    private function nextMonthly(Carbon $candidate, Carbon $after): Carbon
    {
        // Capped at 28 so every month has the day.
        $target = $this->day_of_month === null ? 1 : max(1, min(28, (int) $this->day_of_month));

        $candidate = $candidate->copy()->day($target);
        if ($candidate->lte($after)) {
            $candidate = $candidate->addMonthNoOverflow()->day($target);
        }

        return $this->inSessionOffset($candidate);
    }

    /**
     * next_run_at is a TIMESTAMP: MySQL reads the wall-clock string Eloquent
     * writes in the DB session's offset. TenantContext sets that offset to the
     * gym's current UTC offset whenever it applies a gym timezone (sender and
     * web requests both do), while the cron reads the row back at +00:00. A
     * UTC value written under a gym offset was stored shifted by that offset
     * (a BST gym's report went out an hour early, over and over). Writing the
     * value in the offset the session really has keeps the instant exact,
     * even when the next run falls on the other side of a clock change.
     *
     * The offset is read from the connection rather than taken from PHP's
     * clock, because a reconnect (after a dropped connection, or a tenant
     * switch) puts the session back on the config offset while PHP stays on
     * the gym's zone.
     */
    public function inSessionOffset(Carbon $candidate): Carbon
    {
        return $candidate->setTimezone($this->sessionOffset());
    }

    private function sessionOffset(): string
    {
        $fallback = now()->format('P');

        try {
            // The session's zone name where TenantContext set one (the
            // server has the zone tables): a name reads each time with the
            // offset of its own date, so a run after the clocks change does
            // not land an hour out. Otherwise the offset in force.
            return DatabaseSessionZone::of($this->getConnection()) ?? $fallback;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    /**
     * Whether `$at` is one of this schedule's send moments (the right day at
     * send_at in the schedule's timezone).
     */
    public function isSendMoment(Carbon $at): bool
    {
        return $this->computeNextRunAt($at->copy()->subSecond())->equalTo($at);
    }

    /**
     * Plain-English cadence, e.g. "Every Monday at 07:00".
     */
    public function cadenceLabel(): string
    {
        [$hour, $minute] = $this->sendAtParts();
        $time = sprintf('%02d:%02d', $hour, $minute);

        $when = match ($this->frequency) {
            self::FREQUENCY_DAILY => 'Every day',
            self::FREQUENCY_MONTHLY => sprintf('Day %d of each month', $this->day_of_month ?? 1),
            default => 'Every ' . Carbon::now()->startOfWeek(Carbon::SUNDAY)->addDays((int) ($this->day_of_week ?? 1))->format('l'),
        };

        return sprintf('%s at %s', $when, $time);
    }
}
