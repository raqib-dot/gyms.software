<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One thing this hub did that the cloud has not been told about yet.
 *
 * Lives on the PC in the gym. The hub never waits for the cloud: it writes what
 * it did here and flushes when it can. That means the same item can arrive at
 * the cloud twice — once from the send that worked but whose reply was lost,
 * once from the retry — so `event_id` is generated here and is what the cloud
 * matches on.
 *
 * No BelongsToGym: a hub serves one gym, every query here names its gym_id, and
 * a global scope would only surprise the console commands that drain this.
 */
class OfflineOutboxEntry extends Model
{
    use HasFactory;

    protected $table = 'offline_outbox';

    /** Waiting to go up. */
    public const STATUS_PENDING = 'pending';

    /** Acked by the cloud. Kept a while so the gym can see what went up. */
    public const STATUS_SENT = 'sent';

    /** Out of attempts, or refused outright. Never deleted, always shown. */
    public const STATUS_FAILED = 'failed';

    protected $fillable = [
        'gym_id',
        'event_id',
        'sequence_no',
        'event_type',
        'stream_key',
        'payload',
        'status',
        'attempts',
        'last_error',
        'ack',
        'occurred_at',
        'next_attempt_at',
        'sent_at',
    ];

    protected function casts(): array
    {
        return [
            'payload' => 'array',
            'sequence_no' => 'integer',
            'attempts' => 'integer',
            'occurred_at' => 'datetime',
            'next_attempt_at' => 'datetime',
            'sent_at' => 'datetime',
        ];
    }

    /** Items due for another go, oldest first. */
    public function scopeReady($query)
    {
        return $query
            ->where('status', self::STATUS_PENDING)
            ->where(function ($q): void {
                $q->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '<=', now());
            })
            ->orderBy('sequence_no');
    }

    /**
     * Streams that are stuck.
     *
     * An item that errored holds back later items for the same member, because
     * a membership that lands before the registration it belongs to is worse
     * than one that lands late. Everything in other streams keeps moving.
     */
    public function scopeBlockedStreams($query, int $gymId)
    {
        return $query
            ->where('gym_id', $gymId)
            ->where('status', self::STATUS_PENDING)
            ->whereNotNull('stream_key')
            ->where('attempts', '>', 0)
            ->where(function ($q): void {
                $q->whereNull('next_attempt_at')
                    ->orWhere('next_attempt_at', '>', now());
            })
            ->distinct()
            ->pluck('stream_key');
    }

    public function scopeUnsent($query)
    {
        return $query->whereIn('status', [self::STATUS_PENDING, self::STATUS_FAILED]);
    }

    /**
     * Items that ran out of attempts, as opposed to ones the cloud refused
     * outright. Only a refusal comes with an ack.
     */
    public function scopeGaveUp($query)
    {
        return $query->where('status', self::STATUS_FAILED)->whereNull('ack');
    }

    /**
     * When to try again, given how many times we already have.
     *
     * The backoff list in config runs out on purpose and its last value
     * repeats: a hub that has been off all weekend should be knocking every
     * fifteen minutes, not every five seconds.
     */
    public static function nextAttemptAfter(int $attempts): Carbon
    {
        $backoff = self::backoff();
        $index = min(max($attempts - 1, 0), count($backoff) - 1);

        return now()->addSeconds((int) $backoff[$index]);
    }

    /** How many attempts it takes for the wait to reach its longest. */
    public static function attemptsToLongestWait(): int
    {
        return count(self::backoff());
    }

    /** @return array<int, int|float|string> */
    private static function backoff(): array
    {
        $backoff = (array) config('offline.sync.backoff', [5, 15, 60, 300, 900]);
        $backoff = array_values(array_filter($backoff, 'is_numeric'));

        return $backoff === [] ? [60] : $backoff;
    }
}
