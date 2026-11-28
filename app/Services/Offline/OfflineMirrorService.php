<?php

declare(strict_types=1);

namespace App\Services\Offline;

use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

/**
 * The cloud half of the mirror: handing a hub the rows it has not seen.
 *
 * Everything here goes through DB::table() rather than Eloquent, on purpose.
 * A replication feed must send exactly what is in the table — including rows a
 * global scope would hide and rows SoftDeletes would filter out, because a
 * deleted member is precisely the change a hub most needs to hear about.
 * Eloquent would quietly withhold both.
 *
 * Two things stop a page boundary losing rows:
 *
 *  - the cursor is a pair, (updated_at, id), not a timestamp. Twenty members
 *    imported together share a timestamp to the second, and a page can end in
 *    the middle of them;
 *  - the feed stops short of the present by SAFETY_LAG_SECONDS. An UPDATE to
 *    an old row stamps it now() with a low id. If the cursor were allowed to
 *    reach the second currently being written, it could pass (now, high_id)
 *    and then never look at (now, low_id) again. Staying a second behind means
 *    the cursor only ever enters a second that has finished;
 *
 *  - the cursor itself stays SETTLE_SECONDS behind the present. A row's
 *    updated_at is stamped when it is written, not when its transaction
 *    commits, and some transactions stay open for seconds: selling a
 *    membership at the desk sends the staff email and SMS before it commits.
 *    A row that commits late carries a stamp the cursor may already have
 *    passed. So recent rows are sent straight away, but the cursor only moves
 *    over rows that are old enough to have committed, and anything newer is
 *    sent again on the next pull. Landing a row twice is an update by uuid, so
 *    that costs a few repeated rows, where the alternative loses one for good.
 */
class OfflineMirrorService
{
    /**
     * How far behind the present rows are sent. It only has to outlast the
     * second currently being written.
     */
    public const SAFETY_LAG_SECONDS = 1;

    /**
     * How far behind the present the cursor stays. Long enough for any
     * request's transaction to have committed or rolled back; a web request
     * is stopped by its time limit well before this.
     */
    public const SETTLE_SECONDS = 300;

    public function __construct(
        private readonly OfflineEntitlements $entitlements,
        private readonly OfflinePinWire $pins,
    ) {}

    /**
     * Rows of one table a hub has not seen, oldest first.
     *
     * @param  array{since_at: ?string, since_id: int}  $cursor
     * The page for the gym's own row also carries `entitlements`: see
     * withEntitlements().
     *
     * @return array{table: string, rows: array<int, array<string, mixed>>, cursor: array{since_at: ?string, since_id: int}, has_more: bool, entitlements?: array<string, mixed>}
     */
    public function page(int $gymId, string $table, array $cursor, int $limit): array
    {
        $spec = $this->spec($table);

        if ($spec === null || ! Schema::hasTable($table)) {
            // A hub on a newer build asking for a table this server does not
            // have is not an error worth failing the whole pull over. Give it
            // an empty page and let every other table through.
            return $this->emptyPage($table, $cursor);
        }

        $key = (string) $spec['key'];
        $since = (string) $spec['since'];

        if (! Schema::hasColumn($table, $since) || ! Schema::hasColumn($table, $key)) {
            return $this->emptyPage($table, $cursor);
        }

        $sinceAt = $this->parseSince($cursor['since_at'] ?? null);
        $sinceId = max(0, (int) ($cursor['since_id'] ?? 0));
        $ceiling = now()->subSeconds(self::SAFETY_LAG_SECONDS);

        $query = DB::table($table)
            ->where($since, '<=', $ceiling)
            ->orderBy($since)
            ->orderBy($key)
            // One more than asked for, so we can tell the hub whether to come
            // straight back rather than wait for the next tick.
            ->limit($limit + 1);

        $this->applyScope($query, $table, $spec, $gymId);

        if ($sinceAt instanceof Carbon) {
            $query->where(function ($q) use ($since, $key, $sinceAt, $sinceId): void {
                $q->where($since, '>', $sinceAt)
                    ->orWhere(function ($q2) use ($since, $key, $sinceAt, $sinceId): void {
                        $q2->where($since, '=', $sinceAt)->where($key, '>', $sinceId);
                    });
            });
        }

        $rows = $query->get()->map(fn ($row) => (array) $row)->all();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $next = $this->advance($rows, $cursor, $key, $since, now()->subSeconds(self::SETTLE_SECONDS));

        if ($hasMore && $next === $this->normalise($cursor)) {
            // A whole page of rows too recent to step over. Asking again
            // straight away would fetch the same page for ever, so the hub
            // waits for its next pull, by which time the rows have settled.
            $hasMore = false;
        }

        $rows = $this->filterRows($table, $rows);

        $rows = $this->toWire($table, $rows);

        return $this->withEntitlements([
            'table' => $table,
            'rows' => $rows,
            'cursor' => $next,
            'has_more' => $hasMore,
        ], $gymId, $spec);
    }

    /**
     * Send what the gym pays for with the gym's own row.
     *
     * Packages and add-ons are not mirrored, and a package or add-on can
     * change without the gym row changing, so this goes with every pull of
     * the gyms table rather than riding on the cursor. Every pull asks for
     * that table first, so the PC's copy is never older than its last pull.
     *
     * If the answer cannot be worked out it is left off, and the PC keeps the
     * one it has. One failure here must not stop the gym row coming down.
     *
     * @param  array<string, mixed>  $page
     * @return array<string, mixed>
     */
    private function withEntitlements(array $page, int $gymId, array $spec): array
    {
        if ((string) ($spec['scope'] ?? '') !== 'id') {
            return $page;
        }

        try {
            $page['entitlements'] = $this->entitlements->snapshot($gymId);
        } catch (\Throwable $e) {
            Log::warning('Offline pull could not work out what the gym pays for', [
                'gym_id' => $gymId,
                'error' => $e->getMessage(),
            ]);
        }

        return $page;
    }

    /**
     * Turn local rows into rows the other side can read: foreign keys swapped
     * for the uuid of the row they point at, withheld columns stripped.
     *
     * Both directions use this. The cloud calls it to send the mirror down;
     * the hub calls it to put a sale in its outbox. Ids are local to whichever
     * side issued them, so a raw user_id means nothing at the other end — the
     * uuid does.
     *
     * One query per referenced table for the whole batch, not one per row: a
     * page of 500 bookings would otherwise be 2,000 round trips.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    public function toWire(string $table, array $rows): array
    {
        return array_map(
            // A stored PIN only opens with this machine's key, so it is
            // sealed for the trip instead (see OfflinePinWire).
            fn (array $row) => $table === 'users'
                ? $this->pins->toWire($this->redact($table, $row))
                : $this->redact($table, $row),
            $this->projectRelations($table, $rows),
        );
    }

    /**
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>
     */
    private function projectRelations(string $table, array $rows): array
    {
        $relations = (array) config('offline.relations.'.$table, []);

        if ($relations === [] || $rows === []) {
            return $rows;
        }

        // target table => [id => uuid]
        $maps = [];

        foreach ($relations as $column => $target) {
            if (! array_key_exists($column, $rows[0])) {
                continue;
            }

            $ids = array_values(array_unique(array_filter(array_map(
                static fn (array $row) => is_numeric($row[$column] ?? null) ? (int) $row[$column] : null,
                $rows,
            ))));

            if ($ids === [] || ! Schema::hasTable($target) || ! Schema::hasColumn($target, 'uuid')) {
                continue;
            }

            $maps[$target] ??= [];
            $maps[$target] += DB::table($target)
                ->whereIn('id', $ids)
                ->pluck('uuid', 'id')
                ->all();
        }

        foreach ($rows as $index => $row) {
            foreach ($relations as $column => $target) {
                if (! array_key_exists($column, $row)) {
                    continue;
                }

                $id = $row[$column];
                unset($rows[$index][$column]);

                $rows[$index][OfflineWire::uuidField($column)] = is_numeric($id)
                    ? ($maps[$target][(int) $id] ?? null)
                    : null;
            }
        }

        return $rows;
    }

    /** The tables a hub mirrors, in the order they must be pulled. */
    public function tables(): array
    {
        return array_keys((array) config('offline.mirror', []));
    }

    private function spec(string $table): ?array
    {
        $spec = config('offline.mirror.'.$table);

        return is_array($spec) ? $spec : null;
    }

    /**
     * Narrow the feed to one gym.
     *
     * The default is deliberately paranoid: a table whose scope we do not
     * recognise returns nothing rather than everything. Getting this wrong in
     * the other direction sends one gym's members to another gym's PC.
     */
    private function applyScope($query, string $table, array $spec, int $gymId): void
    {
        $scope = (string) ($spec['scope'] ?? 'gym');

        if ($scope === 'none') {
            return;
        }

        if ($scope === 'id') {
            $query->where('id', $gymId);

            return;
        }

        if ($scope === 'gym' && Schema::hasColumn($table, 'gym_id')) {
            $query->where('gym_id', $gymId);

            return;
        }

        $query->whereRaw('1 = 0');
    }

    /**
     * Rows held back whole.
     *
     * Settings are key/value, and 'encrypted' is how this app keeps a
     * credential in that table. A hub cannot use one — they address cloud
     * services — and sending the row with an empty value would read on the hub
     * as "the gym has not set this up" and switch the integration off. So the
     * row does not travel at all.
     */
    private function filterRows(string $table, array $rows): array
    {
        if ($table !== 'settings') {
            return $rows;
        }

        $skip = (array) config('offline.skip_setting_types', ['encrypted']);

        return array_values(array_filter(
            $rows,
            fn (array $row) => ! in_array((string) ($row['type'] ?? ''), $skip, true),
        ));
    }

    /** Strip the columns that would let the PC act as a member or as the gym. */
    private function redact(string $table, array $row): array
    {
        foreach ((array) config('offline.redact.'.$table, []) as $column) {
            unset($row[$column]);
        }

        return $row;
    }

    /**
     * Where the hub should say it got to.
     *
     * An empty page leaves the cursor exactly where it was. Moving it to "now"
     * because nothing came back would skip anything written in the meantime.
     *
     * It moves to the last row stamped at or before $settled, never further:
     * a transaction still open could yet commit a row stamped before a newer
     * one on this page. Rows past that point are sent again next time.
     *
     * Worked out on the page as read, before any rows are held back, so a
     * page made up entirely of held-back settings still moves the cursor.
     */
    private function advance(array $rows, array $cursor, string $key, string $since, Carbon $settled): array
    {
        $next = $this->normalise($cursor);
        // The same string form the query compares against the column.
        $settledAt = $settled->toDateTimeString();

        foreach ($rows as $row) {
            $at = $row[$since] ?? null;

            if ($at === null || (string) $at > $settledAt) {
                // Ordered by $since, so everything after this is newer.
                break;
            }

            $next = [
                'since_at' => (string) $at,
                'since_id' => (int) ($row[$key] ?? 0),
            ];
        }

        return $next;
    }

    /**
     * @return array{since_at: ?string, since_id: int}
     */
    private function normalise(array $cursor): array
    {
        return [
            'since_at' => $cursor['since_at'] ?? null,
            'since_id' => max(0, (int) ($cursor['since_id'] ?? 0)),
        ];
    }

    private function emptyPage(string $table, array $cursor): array
    {
        return [
            'table' => $table,
            'rows' => [],
            'cursor' => [
                'since_at' => $cursor['since_at'] ?? null,
                'since_id' => max(0, (int) ($cursor['since_id'] ?? 0)),
            ],
            'has_more' => false,
        ];
    }

    private function parseSince(mixed $value): ?Carbon
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            // A cursor we cannot read means the hub starts that table again.
            // Slow, but it cannot lose rows, which the alternative can.
            return null;
        }
    }
}
