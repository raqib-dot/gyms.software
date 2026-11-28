<?php

declare(strict_types=1);

namespace App\Services\Offline;

use App\Models\OfflineOutboxEntry;
use App\Support\DatabaseSessionZone;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Writing down what happened here so the cloud can be told later.
 *
 * The hub never waits for the internet. A sale is rung up, a member is signed
 * in, and the fact of it goes in this queue in the same breath — in the same
 * database transaction as the row itself, wherever a caller can manage it, so
 * there is no window where the gym has a sale and the queue does not.
 *
 * Every call is safe on a cloud node: it returns null and does nothing. That
 * is what lets the ordinary write paths call this unconditionally instead of
 * asking whether they are on a hub first, which is the kind of check that gets
 * forgotten in one branch out of five.
 */
class OfflineOutboxRecorder
{
    /** @var array<string, array<int, string>> connection|table => TIMESTAMP column names */
    private static array $timestampColumns = [];

    public function __construct(
        private readonly OfflineMode $mode,
        private readonly OfflineMirrorService $mirror,
    ) {}

    /**
     * Queue one thing that happened.
     *
     * @param  array<int, array<string, mixed>>  $ops
     */
    public function record(
        string $eventType,
        array $ops,
        ?string $streamKey = null,
        ?Carbon $occurredAt = null,
    ): ?OfflineOutboxEntry {
        $gymId = $this->mode->gymId();

        if (! $this->mode->isHub() || $gymId === null || $ops === []) {
            return null;
        }

        return OfflineOutboxEntry::query()->create([
            'gym_id' => $gymId,
            'event_id' => (string) Str::uuid(),
            'sequence_no' => $this->nextSequence($gymId),
            'event_type' => $eventType,
            'stream_key' => $streamKey === null ? null : mb_substr($streamKey, 0, 64),
            'payload' => $ops,
            'status' => OfflineOutboxEntry::STATUS_PENDING,
            'occurred_at' => $occurredAt ?? now(),
        ]);
    }

    /**
     * An op that writes a model's row at the other end.
     *
     * The row goes up as it is here, with its foreign keys turned into uuids.
     * The cloud is being told what this gym did, not asked to decide whether it
     * was allowed: the rules already ran here, on the same code, at the moment
     * somebody was standing at the kiosk. Re-running them a day later would let
     * a membership that lapsed overnight reject a visit by somebody the gym
     * already let through the door.
     *
     * @return array<string, mixed>
     */
    public function upsert(Model $model): array
    {
        $table = $model->getTable();

        $attributes = $this->timestampsInUtc($model, $model->getAttributes());

        $row = $this->mirror->toWire($table, [$attributes])[0] ?? [];

        // The other side issues its own. Sending ours would be read as an
        // instruction to use it.
        unset($row['id']);

        return [
            'op' => OfflineSyncService::OP_UPSERT,
            'table' => $table,
            'row' => $row,
        ];
    }

    /**
     * An op that adds to a number at the other end.
     *
     * For stock, and anything else two tills can both change. A delta survives
     * the front desk having sold off the same shelf while this PC was offline;
     * an absolute count would throw one of the two sets of sales away.
     *
     * @return array<string, mixed>
     */
    public function adjust(string $table, string $uuid, string $column, float|int $by): array
    {
        return [
            'op' => OfflineSyncService::OP_ADJUST,
            'table' => $table,
            'uuid' => $uuid,
            'column' => $column,
            'by' => $by,
        ];
    }

    /**
     * What ties together the items that must land in order.
     *
     * Usually a member: their registration has to arrive before the membership
     * that points at it. Items in different streams never wait for each other,
     * so one member's stuck registration cannot stop the rest of the gym's day
     * from syncing.
     */
    public function streamForMember(?string $memberUuid): ?string
    {
        return $memberUuid === null || $memberUuid === '' ? null : 'user:'.$memberUuid;
    }

    /**
     * TIMESTAMP columns as UTC clock times.
     *
     * A kiosk or till request on the hub runs in the gym's timezone, so
     * Eloquent holds its times as the gym's clock time: 18:00 for a visit at
     * 18:00 BST. The cloud writes the row as it comes, on a UTC session, and
     * would store that visit as 18:00 UTC, an hour late, and a visit at 23:30
     * on the next day. Sent as UTC, it lands on the right moment.
     *
     * The clock times are read in the hub database session's zone, not
     * PHP's. Without MySQL's zone tables (the usual gym PC) the session has
     * today's offset, so a July time read back in winter is already at the
     * winter offset. Read with PHP's zone rules it moved an hour again, and
     * the cloud's right value was overwritten an hour early.
     *
     * DATETIME columns (a payment's billing period) hold a calendar date and
     * time, not a moment, and the cloud never converts them, so they go as
     * they are.
     *
     * @param  array<string, mixed>  $attributes
     * @return array<string, mixed>
     */
    private function timestampsInUtc(Model $model, array $attributes): array
    {
        // Only a hub sends anything (record() drops the op on a cloud node),
        // so a cloud check-in or sale does not pay for the schema lookup.
        if (! $this->mode->isHub()) {
            return $attributes;
        }

        $connection = $model->getConnection();
        $zone = DatabaseSessionZone::of($connection) ?? date_default_timezone_get();
        if (DatabaseSessionZone::isUtc($zone)) {
            return $attributes;
        }

        foreach ($this->timestampColumns($model) as $column) {
            $value = $attributes[$column] ?? null;
            if ($value === null || $value === '') {
                continue;
            }

            try {
                $moment = $value instanceof \DateTimeInterface
                    ? Carbon::instance($value)
                    : Carbon::parse((string) $value, $zone);
            } catch (\Throwable) {
                // Not a time we can read: send it as it is rather than lose the row.
                continue;
            }

            $attributes[$column] = $moment->utc()->format('Y-m-d H:i:s');
        }

        return $attributes;
    }

    /**
     * The table's TIMESTAMP columns, asked of the database once per table.
     *
     * @return array<int, string>
     */
    private function timestampColumns(Model $model): array
    {
        $key = $model->getConnectionName().'|'.$model->getTable();

        if (! array_key_exists($key, self::$timestampColumns)) {
            try {
                self::$timestampColumns[$key] = collect($model->getConnection()->getSchemaBuilder()->getColumns($model->getTable()))
                    ->filter(static fn (array $column): bool => strtolower((string) ($column['type_name'] ?? '')) === 'timestamp')
                    ->pluck('name')
                    ->values()
                    ->all();
            } catch (\Throwable) {
                // No schema to ask (never the case on a real hub): the row
                // goes up as it is, as it always did.
                return [];
            }
        }

        return self::$timestampColumns[$key];
    }

    /**
     * The next number in this hub's queue.
     *
     * Taken under a lock on the table's own high-water mark. Two kiosks
     * finishing a sale in the same millisecond would otherwise both read the
     * same max and both claim it, and the queue would drain out of order.
     */
    private function nextSequence(int $gymId): int
    {
        return (int) DB::transaction(function () use ($gymId): int {
            $max = OfflineOutboxEntry::query()
                ->where('gym_id', $gymId)
                ->lockForUpdate()
                ->max('sequence_no');

            return (int) $max + 1;
        });
    }
}
