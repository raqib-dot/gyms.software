<?php

declare(strict_types=1);

namespace App\Services\Offline;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * The hub half of the mirror: landing what the cloud sent.
 *
 * Rows arrive identified by uuid, with their foreign keys already turned into
 * uuids. This resolves those back to local ids and upserts by uuid.
 *
 * `id` is never written. The hub's tables issue their own, the cloud's tables
 * issue their own, and neither side ever sees the other's — which is the only
 * arrangement two MySQL AUTO_INCREMENT columns can share safely.
 *
 * The one exception is the gym's own row (the table mirrored with scope 'id').
 * gym_id is not remapped anywhere, so every member, membership and class
 * arrives pointing at the cloud's gym id, and the hub's gyms row has to sit at
 * that same id for those rows to get past their gym_id foreign keys. A hub
 * only ever holds that one gym and never creates one, so taking the cloud's id
 * there cannot collide with anything the hub hands out itself.
 *
 * An unresolvable reference is stored as null rather than guessed. A booking
 * whose transaction only exists in the cloud is a booking with no local
 * transaction, which is true; inventing an id to fill the column would make it
 * point at somebody else's row.
 */
class OfflineMirrorApplier
{
    public function __construct(
        private readonly OfflinePinWire $pins,
    ) {}

    /**
     * Land one page.
     *
     * $pushedByGymId is set when the rows come UP from a gym's hub rather than
     * down from the cloud. The cloud is the trusted side of the mirror; a hub
     * is a PC in somebody's gym, so what it may change is confined to its own
     * gym, it may never send the columns the mirror withholds from it, and on
     * users it may only write member accounts.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array{inserted: int, updated: int, skipped: int}
     */
    public function apply(string $table, array $rows, ?int $pushedByGymId = null): array
    {
        $result = ['inserted' => 0, 'updated' => 0, 'skipped' => 0];

        if ($rows === [] || ! Schema::hasTable($table)) {
            $result['skipped'] = count($rows);

            return $result;
        }

        $match = $this->matchColumn($table);
        $columns = Schema::getColumnListing($table);

        if (! in_array($match, $columns, true)) {
            $result['skipped'] = count($rows);

            return $result;
        }

        $gymScoped = $pushedByGymId !== null && in_array('gym_id', $columns, true);

        if ($pushedByGymId !== null) {
            $columns = array_values(array_diff($columns, $this->columnsAHubMayNotWrite($table)));
        }

        $lookups = $this->buildLookups($table, $rows, $pushedByGymId);

        // Only on the way down. A hub never gets to choose an id on the cloud.
        $keepsId = $pushedByGymId === null && $this->keepsSendersId($table);

        foreach ($rows as $row) {
            if ($table === 'users' && is_array($row)) {
                // The PIN arrives sealed for the trip and is stored under
                // this machine's key (see OfflinePinWire).
                $row = $this->pins->fromWire($row, $pushedByGymId);
            }

            $prepared = $this->prepare($table, $row, $columns, $lookups, $keepsId);
            $identity = $prepared[$match] ?? null;

            if ($identity === null || $identity === '') {
                $result['skipped']++;

                continue;
            }

            if ($keepsId) {
                $prepared = $this->withoutDanglingReferences($table, $prepared);
            }

            if ($pushedByGymId !== null && $table === 'users'
                && array_key_exists('role', $prepared) && $prepared['role'] !== 'member') {
                unset($prepared['role']);
            }

            // Freeing a member number and writing the row that takes it go in
            // one transaction. If the write is refused for any other reason,
            // the local member gets their number back instead of being left
            // with none until their renumbered copy arrives.
            $releasesNumber = $pushedByGymId === null && $table === 'users';

            $land = function () use ($table, $match, $identity, $prepared, $gymScoped, $pushedByGymId, $keepsId, $releasesNumber): string {
                if ($releasesNumber) {
                    $this->releaseMemberNumber($prepared);
                }

                return $this->land($table, $match, $identity, $prepared, $gymScoped, $pushedByGymId, $keepsId);
            };

            try {
                $outcome = $releasesNumber ? DB::transaction($land) : $land();
                $result[$outcome]++;
            } catch (QueryException $e) {
                // One row we cannot land must not take the page with it.
                //
                // The case this exists for is a required foreign key pointing
                // at something that was never mirrored — a booking whose sale
                // only lives in the cloud. That row can never land here,
                // however many times it is sent, so failing the page would
                // stop the cursor and wedge every later row behind it
                // permanently. It is dropped, counted and written down.
                $result['skipped']++;

                Log::warning('Offline mirror row skipped', [
                    'table' => $table,
                    'match' => $match,
                    'identity' => $identity,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $result;
    }

    /**
     * Write one prepared row: update it where it is, or insert it.
     *
     * @param  array<string, mixed>  $prepared
     * @return 'inserted'|'updated'|'skipped'
     */
    private function land(
        string $table,
        string $match,
        mixed $identity,
        array $prepared,
        bool $gymScoped,
        ?int $pushedByGymId,
        bool $keepsId,
    ): string {
        $find = fn () => DB::table($table)
            ->where($match, $identity)
            ->when($gymScoped, fn ($query) => $query->where('gym_id', $pushedByGymId));

        $existing = $find()->first();

        if ($existing === null && $gymScoped && DB::table($table)->where($match, $identity)->exists()) {
            // The row exists, but in another gym. A hub has no say
            // over it, and inserting would only collide on the uuid.
            Log::warning('Offline push refused a row that belongs to another gym', [
                'table' => $table,
                'identity' => $identity,
                'hub_gym_id' => $pushedByGymId,
            ]);

            return 'skipped';
        }

        if ($existing !== null && $pushedByGymId !== null && $table === 'users'
            && ($existing->role ?? 'member') !== 'member') {
            // Staff and owner accounts are managed in the cloud, never
            // from the front desk PC.
            Log::warning('Offline push refused a change to a staff account', [
                'identity' => $identity,
                'hub_gym_id' => $pushedByGymId,
            ]);

            return 'skipped';
        }

        if ($existing !== null) {
            if ($keepsId) {
                $this->moveToSendersId($table, $existing, $prepared);
            }

            // Never touch the local primary key.
            $update = $prepared;
            unset($update['id']);

            $find()->update($update);

            return 'updated';
        }

        DB::table($table)->insert($this->withDefaults($table, $prepared));

        if ($keepsId && is_numeric($prepared['id'] ?? null)) {
            // The gym's row was missing until now. On a hub that pulled
            // before it could land, every member, membership and class sent
            // since was refused for want of it, and each table's cursor moved
            // past them anyway. On a fresh hub the gym comes first and the
            // other tables have not started, so this changes nothing there.
            $this->startOtherTablesAgain($table, (int) $prepared['id']);
        }

        return 'inserted';
    }

    /**
     * Send the hub back to the start of every mirrored table but this one,
     * so rows the cloud already sent and this hub refused are asked for
     * again. Landing a row that is already here is an update by uuid, so
     * nothing is doubled; it costs one full fetch.
     */
    private function startOtherTablesAgain(string $table, int $gymId): void
    {
        if (! Schema::hasTable('offline_cursors')) {
            return;
        }

        $restarted = DB::table('offline_cursors')
            ->where('gym_id', $gymId)
            ->where('table_name', '!=', $table)
            ->where(fn ($query) => $query->whereNotNull('since_at')->orWhere('since_id', '>', 0))
            ->update(['since_at' => null, 'since_id' => 0]);

        if ($restarted > 0) {
            Log::warning('Offline mirror is fetching every table again because the gym row has only just landed', [
                'gym_id' => $gymId,
                'tables' => $restarted,
            ]);
        }
    }

    /**
     * Fill the columns the mirror deliberately withheld.
     *
     * A user row arrives with no password, because sending password hashes to
     * a PC in a gym is exactly what the redaction list exists to prevent. But
     * users.password is NOT NULL with no default, so the insert would fail and
     * the gym would have a hub with no members in it.
     *
     * The value written is random and is never a hash of anything, so it
     * cannot be used to sign in as that member. Nothing is lost by this: a
     * kiosk recognises people by PIN, QR, RFID or finger, and the member
     * portal is not served from the hub.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withDefaults(string $table, array $row): array
    {
        foreach ((array) config('offline.defaults.'.$table, []) as $column => $default) {
            if (array_key_exists($column, $row) && $row[$column] !== null) {
                continue;
            }

            $row[$column] = $default === '@random'
                ? Str::random(60)
                : $default;
        }

        return $row;
    }

    /**
     * What identifies a row on both sides.
     *
     * uuid everywhere it exists. settings is the exception — key/value with no
     * uuid — and says so in its mirror spec.
     */
    /**
     * Columns a hub is never allowed to set on the cloud.
     *
     * Everything the mirror withholds from a hub. A hub only ever holds a
     * random stand-in for these, so an honest one never sends them, and one
     * that does is trying to set a member's password from a front desk PC.
     * Who owns a row and what an account may do are handled in apply().
     *
     * @return array<int, string>
     */
    private function columnsAHubMayNotWrite(string $table): array
    {
        return array_values(array_unique(array_merge((array) config('offline.redact.'.$table, []), ['id'])));
    }

    /**
     * Whether this table's rows land at the sender's id: only the gym's own
     * row, which everything else points at by the cloud's gym id.
     */
    private function keepsSendersId(string $table): bool
    {
        return (string) config('offline.mirror.'.$table.'.scope') === 'id';
    }

    /**
     * Null any foreign key on the gym's row that points at a row this hub does
     * not have.
     *
     * The cloud's gym row points into tables that are never mirrored: its
     * server node, its package, its network. On a fresh hub those rows do not
     * exist, so the foreign keys would refuse the insert and the hub would have
     * no gym, and so no members either. Stored as null for the same reason as
     * an unresolvable uuid: the hub has no such row.
     *
     * @param  array<string, mixed>  $row
     * @return array<string, mixed>
     */
    private function withoutDanglingReferences(string $table, array $row): array
    {
        try {
            $foreignKeys = Schema::getForeignKeys($table);
        } catch (\Throwable) {
            return $row;
        }

        foreach ($foreignKeys as $foreignKey) {
            $columns = (array) ($foreignKey['columns'] ?? []);
            $targets = (array) ($foreignKey['foreign_columns'] ?? []);
            $target = (string) ($foreignKey['foreign_table'] ?? '');

            if (count($columns) !== 1 || count($targets) !== 1 || $target === '') {
                continue;
            }

            $column = (string) $columns[0];

            if ($column === 'id' || ($row[$column] ?? null) === null) {
                continue;
            }

            $present = Schema::hasTable($target)
                && DB::table($target)->where((string) $targets[0], $row[$column])->exists();

            if (! $present) {
                $row[$column] = null;
            }
        }

        return $row;
    }

    /**
     * Put a gym row that landed at the wrong id back at the cloud's id.
     *
     * A hub that pulled before this was fixed holds the gym at whatever id its
     * own table handed out, and none of its members could land against it.
     * The row is only moved when nothing else holds the cloud's id. If the
     * database refuses the move, the row stays where it is and the ordinary
     * update still goes ahead.
     *
     * @param  array<string, mixed>  $prepared
     */
    private function moveToSendersId(string $table, object $existing, array $prepared): void
    {
        $wanted = $prepared['id'] ?? null;
        $current = $existing->id ?? null;

        if (! is_numeric($wanted) || ! is_numeric($current) || (int) $wanted === (int) $current) {
            return;
        }

        try {
            if (DB::table($table)->where('id', (int) $wanted)->exists()) {
                return;
            }

            DB::table($table)->where('id', (int) $current)->update(['id' => (int) $wanted]);

            // Everything pulled while the gym sat at the wrong id was refused,
            // and the cursors moved past it anyway.
            $this->startOtherTablesAgain($table, (int) $wanted);
        } catch (QueryException $e) {
            Log::warning('Offline mirror could not move a row to the cloud id', [
                'table' => $table,
                'from' => (int) $current,
                'to' => (int) $wanted,
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Let the cloud's member number land when a local row still holds it.
     *
     * users.member_number is unique. While the line is down the hub and the
     * cloud both hand out the gym's next number, so a member who registered
     * at a kiosk here can hold the same number as somebody who joined on the
     * cloud. The cloud decides numbers and renumbers the hub's member when
     * that registration arrives. Until the renumbered copy comes back down,
     * the local row gives the number up. Otherwise the cloud's member would
     * be refused here, and the cursor would move past them for good.
     *
     * @param  array<string, mixed>  $prepared
     */
    private function releaseMemberNumber(array $prepared): void
    {
        $number = $prepared['member_number'] ?? null;
        $uuid = $prepared['uuid'] ?? null;

        if (! is_string($number) || trim($number) === '' || ! is_string($uuid) || $uuid === '') {
            return;
        }

        try {
            DB::table('users')
                ->where('member_number', $number)
                ->where('uuid', '!=', $uuid)
                ->update(['member_number' => null]);
        } catch (QueryException $e) {
            Log::warning('Offline mirror could not free a member number', [
                'member_number' => $number,
                'error' => $e->getMessage(),
            ]);
        }
    }

    public function matchColumn(string $table): string
    {
        $configured = config('offline.mirror.'.$table.'.match');

        return is_string($configured) && $configured !== '' ? $configured : 'uuid';
    }

    /**
     * Build uuid => local id for every table this one points at, in one query
     * each rather than one per row.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<string, array<string, int>>
     */
    private function buildLookups(string $table, array $rows, ?int $pushedByGymId = null): array
    {
        $relations = (array) config('offline.relations.'.$table, []);
        $lookups = [];

        foreach ($relations as $column => $target) {
            $field = OfflineWire::uuidField($column);

            $uuids = array_values(array_unique(array_filter(array_map(
                static function (array $row) use ($field) {
                    $value = $row[$field] ?? null;

                    return is_string($value) && $value !== '' ? $value : null;
                },
                $rows,
            ))));

            if ($uuids === [] || ! Schema::hasTable($target) || ! Schema::hasColumn($target, 'uuid')) {
                continue;
            }

            // A pushed row may only point at rows in the hub's own gym.
            $scopeToGym = $pushedByGymId !== null && Schema::hasColumn($target, 'gym_id');

            $lookups[$target] ??= [];
            $lookups[$target] += DB::table($target)
                ->whereIn('uuid', $uuids)
                ->when($scopeToGym, fn ($query) => $query->where('gym_id', $pushedByGymId))
                ->pluck('id', 'uuid')
                ->map(static fn ($id) => (int) $id)
                ->all();
        }

        return $lookups;
    }

    /**
     * Turn a wire row into something this table will accept: foreign keys
     * resolved, unknown columns dropped, primary key left alone.
     *
     * Dropping unknown columns is what lets a hub survive a cloud that has
     * added a column it has not migrated yet. The row lands without it rather
     * than the whole pull failing on one unknown field.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int, string>  $columns
     * @param  array<string, array<string, int>>  $lookups
     * @return array<string, mixed>
     */
    private function prepare(string $table, array $row, array $columns, array $lookups, bool $keepsId = false): array
    {
        $relations = (array) config('offline.relations.'.$table, []);

        foreach ($relations as $column => $target) {
            $field = OfflineWire::uuidField($column);

            if (! array_key_exists($field, $row)) {
                continue;
            }

            $uuid = $row[$field];
            unset($row[$field]);

            $row[$column] = is_string($uuid) && $uuid !== ''
                ? ($lookups[$target][$uuid] ?? null)
                : null;
        }

        if ($keepsId && is_numeric($row['id'] ?? null) && (int) $row['id'] > 0) {
            $row['id'] = (int) $row['id'];
        } else {
            unset($row['id']);
        }

        return array_intersect_key($row, array_flip($columns));
    }
}
