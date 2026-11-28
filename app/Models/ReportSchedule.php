<?php

namespace App\Models;

use App\Services\Reports\GymReportBuilder;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A saved instruction to email an admin report on a repeating schedule.
 *
 * Schedules are an admin-node concept and are not gym-scoped: any software
 * admin can see and manage the whole list.
 */
class ReportSchedule extends Model
{
    public const FREQUENCY_DAILY = 'daily';

    public const FREQUENCY_WEEKLY = 'weekly';

    public const FREQUENCY_MONTHLY = 'monthly';

    public const FREQUENCIES = [self::FREQUENCY_DAILY, self::FREQUENCY_WEEKLY, self::FREQUENCY_MONTHLY];

    public const REPORT_GYMS = 'gyms';

    protected $fillable = [
        'uuid',
        'report_key',
        'name',
        'filters',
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
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'filters' => 'array',
            'recipients' => 'array',
            'is_active' => 'boolean',
            'next_run_at' => 'datetime',
            'last_run_at' => 'datetime',
        ];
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
     * The next moment this schedule should send, as UTC.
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

        return $candidate->setTimezone('UTC');
    }

    private function nextWeekly(Carbon $candidate, Carbon $after): Carbon
    {
        $target = $this->day_of_week === null ? 1 : max(0, min(6, (int) $this->day_of_week));

        while ($candidate->dayOfWeek !== $target || $candidate->lte($after)) {
            $candidate->addDay();
        }

        return $candidate->setTimezone('UTC');
    }

    private function nextMonthly(Carbon $candidate, Carbon $after): Carbon
    {
        // Capped at 28 so every month has the day.
        $target = $this->day_of_month === null ? 1 : max(1, min(28, (int) $this->day_of_month));

        $candidate = $candidate->copy()->day($target);
        if ($candidate->lte($after)) {
            $candidate = $candidate->addMonthNoOverflow()->day($target);
        }

        return $candidate->setTimezone('UTC');
    }

    /**
     * Shape used by the React reports page.
     *
     * @return array<string, mixed>
     */
    public function toPayload(GymReportBuilder $builder): array
    {
        return [
            'id' => (int) $this->id,
            'name' => (string) $this->name,
            'cadence' => $this->cadenceLabel(),
            'frequency' => (string) $this->frequency,
            'dayOfWeek' => $this->day_of_week === null ? null : (int) $this->day_of_week,
            'dayOfMonth' => $this->day_of_month === null ? null : (int) $this->day_of_month,
            'sendAt' => substr((string) $this->send_at, 0, 5),
            'timezone' => (string) $this->timezone,
            'recipients' => array_values((array) $this->recipients),
            'isActive' => (bool) $this->is_active,
            'filterSummary' => $builder->describeFilters((array) $this->filters),
            'nextRunAt' => $this->next_run_at?->toIso8601String(),
            'lastRunAt' => $this->last_run_at?->toIso8601String(),
            'lastStatus' => $this->last_status,
            'lastError' => $this->last_error,
            'urls' => [
                'update' => route('admin.reports.schedules.update', $this),
                'destroy' => route('admin.reports.schedules.destroy', $this),
                'sendNow' => route('admin.reports.schedules.send-now', $this),
            ],
        ];
    }

    /**
     * Plain-English cadence, e.g. "Every Monday at 07:00 (Europe/London)".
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

        return sprintf('%s at %s (%s)', $when, $time, $this->timezone ?: 'UTC');
    }
}
