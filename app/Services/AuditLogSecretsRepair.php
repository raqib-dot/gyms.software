<?php

namespace App\Services;

use App\Models\AuditLog;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\Connection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Take member secrets and unneeded personal details out of audit rows
 * written before AuditLog kept them out.
 *
 * Saving a member copied their whole row into audit_logs twice, including
 * their fingerprint template, password hash and PIN, plus their date of
 * birth, address and medical notes. New rows only keep what changed and
 * never a secret. This does the same to rows already written:
 *
 * - a secret column is removed, or shown as "[hidden]" on both sides when it
 *   changed, so the row still says the password or fingerprint changed;
 * - an "updated" row keeps only the columns that really changed;
 * - on the database that holds users, rows about a user who was since
 *   permanently deleted lose their copied values (forgetPurgedUsers()).
 *
 * What happened, when and by whom stays. Running it again changes nothing.
 *
 * A busy node can hold a very large number of these rows, so the work can be
 * done in slices: repair() stops after a number of rows or seconds and says
 * where to carry on. See RepairAuditLogSecretsJob.
 */
class AuditLogSecretsRepair
{
    /** Models whose whole row was copied into audit_logs on every save. */
    public const COPIED_MODELS = [
        'App\\Models\\User',
        'App\\Models\\ServerNode',
        'App\\Models\\Pass',
        'App\\Models\\Incident',
        'App\\Models\\MembershipPlan',
    ];

    private const CHUNK = 500;

    /** Write a progress line every this many ids worked through. */
    private const PROGRESS_EVERY = 20000;

    /** @var array<int, string>|null gym id => timezone */
    private ?array $gymTimezones = null;

    /** @var array<int, array<int, string>> gym id => the zones timezonesFor() gives */
    private array $zonesByGym = [];

    /**
     * @param  string|null  $connection  null for the default connection (the
     *                                   one a migration is running on)
     */
    public function __construct(private readonly ?string $connection = null) {}

    /**
     * Clean the rows after $afterId, oldest first.
     *
     * Works through the ids in fixed windows, so every query reads a short
     * range of the primary key however the rows are spread. Rows written
     * after it starts are already clean, so it stops at the highest id it
     * saw at the start. $maxRows caps how many ids one call covers.
     *
     * @return array{done: bool, last_id: int, scanned: int, cleaned: int}
     */
    public function repair(int $afterId = 0, ?int $maxRows = null, ?float $maxSeconds = null): array
    {
        $db = $this->db();
        $started = microtime(true);
        $lastId = $afterId;
        $endId = (int) $db->table('audit_logs')->max('id');
        $covered = 0;
        $scanned = 0;
        $cleaned = 0;
        $nextProgress = self::PROGRESS_EVERY;

        while ($lastId < $endId) {
            $window = $maxRows === null ? self::CHUNK : min(self::CHUNK, $maxRows - $covered);
            if ($window <= 0) {
                return ['done' => false, 'last_id' => $lastId, 'scanned' => $scanned, 'cleaned' => $cleaned];
            }

            $upTo = min($lastId + $window, $endId);

            $rows = $db->table('audit_logs')
                ->select(['id', 'gym_id', 'event', 'old_values', 'new_values'])
                ->where('id', '>', $lastId)
                ->where('id', '<=', $upTo)
                ->whereIn('auditable_type', self::COPIED_MODELS)
                ->whereIn('event', ['created', 'updated', 'deleted'])
                ->orderBy('id')
                ->get();

            $updates = [];
            foreach ($rows as $row) {
                $old = $this->decode($row->old_values);
                $new = $this->decode($row->new_values);

                [$keptOld, $keptNew] = $this->clean((string) $row->event, $old, $new, $this->timezonesFor($row->gym_id));

                if ($keptOld !== $old || $keptNew !== $new) {
                    $updates[(int) $row->id] = [
                        'old_values' => $old === null ? null : json_encode($keptOld),
                        'new_values' => $new === null ? null : json_encode($keptNew),
                    ];
                }
            }

            // One transaction per window, not one commit per row.
            if ($updates !== []) {
                $db->transaction(function () use ($db, $updates) {
                    foreach ($updates as $id => $values) {
                        $db->table('audit_logs')->where('id', $id)->update($values);
                    }
                });
            }

            $covered += $upTo - $lastId;
            $scanned += $rows->count();
            $cleaned += count($updates);
            $lastId = $upTo;

            if ($covered >= $nextProgress) {
                $nextProgress += self::PROGRESS_EVERY;
                Log::info('Taking member secrets out of old audit rows', [
                    'database' => $db->getDatabaseName(),
                    'up_to_id' => $lastId,
                    'last_id' => $endId,
                    'rows_looked_at' => $scanned,
                    'rows_cleaned' => $cleaned,
                ]);
            }

            if ($maxSeconds !== null && (microtime(true) - $started) >= $maxSeconds && $lastId < $endId) {
                return ['done' => false, 'last_id' => $lastId, 'scanned' => $scanned, 'cleaned' => $cleaned];
            }
        }

        return ['done' => true, 'last_id' => $lastId, 'scanned' => $scanned, 'cleaned' => $cleaned];
    }

    /**
     * Drop the copied values from rows about users who were permanently
     * deleted. Only the database that holds users can tell who is gone, so
     * this does nothing anywhere else.
     */
    public function forgetPurgedUsers(): int
    {
        $db = $this->db();
        if (! $db->getSchemaBuilder()->hasTable('users')) {
            return 0;
        }

        $forgotten = 0;
        $lastId = 0;
        $endId = (int) $db->table('audit_logs')->max('id');

        // In windows of ids, so no single statement runs for minutes.
        while ($lastId < $endId) {
            $upTo = min($lastId + 5000, $endId);

            $forgotten += $db->table('audit_logs')
                ->where('id', '>', $lastId)
                ->where('id', '<=', $upTo)
                ->where('auditable_type', 'App\\Models\\User')
                ->where(fn ($query) => $query->whereNotNull('old_values')->orWhereNotNull('new_values'))
                ->whereNotExists(fn ($query) => $query
                    ->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'audit_logs.auditable_id'))
                ->update(['old_values' => null, 'new_values' => null]);

            $lastId = $upTo;
        }

        return $forgotten;
    }

    private function db(): Connection
    {
        return DB::connection($this->connection);
    }

    /**
     * @return array<string, mixed>|null
     */
    private function decode(mixed $value): ?array
    {
        if ($value === null) {
            return null;
        }

        $decoded = is_array($value) ? $value : json_decode((string) $value, true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, mixed>|null  $old
     * @param  array<string, mixed>|null  $new
     * @param  array<int, string>  $timezones
     * @return array{0: array<string, mixed>|null, 1: array<string, mixed>|null}
     */
    private function clean(string $event, ?array $old, ?array $new, array $timezones): array
    {
        if ($event !== 'updated') {
            return [$this->withoutSecrets($old), $this->withoutSecrets($new)];
        }

        $old ??= [];
        $new ??= [];
        $keptOld = [];
        $keptNew = [];

        foreach (array_unique(array_merge(array_keys($old), array_keys($new))) as $key) {
            $key = (string) $key;
            $before = $old[$key] ?? null;
            $after = $new[$key] ?? null;

            // Already cleaned: a secret that changed.
            if ($before === AuditLog::HIDDEN_VALUE && $after === AuditLog::HIDDEN_VALUE) {
                $keptOld[$key] = $before;
                $keptNew[$key] = $after;

                continue;
            }

            if ($this->same($before, $after, $timezones)) {
                continue;
            }

            if (AuditLog::isAlwaysSecret($key)) {
                $before = AuditLog::HIDDEN_VALUE;
                $after = AuditLog::HIDDEN_VALUE;
            }

            $keptOld[$key] = $before;
            $keptNew[$key] = $after;
        }

        return [$keptOld, $keptNew];
    }

    /**
     * @param  array<string, mixed>|null  $values
     * @return array<string, mixed>|null
     */
    private function withoutSecrets(?array $values): ?array
    {
        if ($values === null) {
            return null;
        }

        return array_filter($values, fn ($key): bool => ! AuditLog::isAlwaysSecret((string) $key), ARRAY_FILTER_USE_KEY);
    }

    /**
     * The old rows stored the "before" side cast and the "after" side raw, so
     * true and 1, or a date written two ways, must not read as a change.
     *
     * A cast date carries its zone ("1990-05-01T00:00:00.000000Z"), and it
     * was written under the gym's timezone. The raw side has no zone. So when
     * exactly one side has a zone, the raw side counts as the same moment if
     * it is in UTC, the app's timezone or the gym's. Two raw values are
     * compared as written, so a real change of an hour is never lost.
     *
     * @param  array<int, string>  $timezones
     */
    private function same(mixed $before, mixed $after, array $timezones): bool
    {
        $a = $this->comparable($before);
        $b = $this->comparable($after);

        if ($a === $b) {
            return true;
        }

        $aMoment = $this->moment($a);
        $bMoment = $this->moment($b);
        if ($aMoment === null || $bMoment === null) {
            return false;
        }

        [$aZoned, $bZoned] = [$aMoment['zoned'], $bMoment['zoned']];

        // Both with a zone, or both without: the same moment read one way.
        if ($aZoned === $bZoned) {
            $aUtc = $this->utc($a, 'UTC');

            return $aUtc !== null && $aUtc === $this->utc($b, 'UTC');
        }

        [$zoned, $naive] = $aZoned ? [$a, $b] : [$b, $a];
        $instant = $this->utc($zoned, 'UTC');
        if ($instant === null) {
            return false;
        }

        foreach ($timezones as $timezone) {
            if ($this->utc($naive, $timezone) === $instant) {
                return true;
            }
        }

        return false;
    }

    private function comparable(mixed $value): string
    {
        if ($value === null) {
            return '';
        }

        if (is_bool($value)) {
            return $value ? '1' : '0';
        }

        if (is_array($value)) {
            return (string) json_encode($value);
        }

        $value = trim((string) $value);

        // An array column arrives as JSON text on the raw side.
        if ($value !== '' && ($value[0] === '[' || $value[0] === '{')) {
            $decoded = json_decode($value, true);
            if (is_array($decoded)) {
                return (string) json_encode($decoded);
            }
        }

        return $value;
    }

    /**
     * @return array{zoned: bool}|null null when the value is not a date or time
     */
    private function moment(string $value): ?array
    {
        if (preg_match('/^\d{4}-\d{2}-\d{2}([T ]\d{2}:\d{2}(:\d{2}(\.\d+)?)?)?(Z|[+-]\d{2}:?\d{2})?$/', $value, $matches) !== 1) {
            return null;
        }

        return ['zoned' => ($matches[4] ?? '') !== ''];
    }

    private function utc(string $value, string $timezone): ?string
    {
        try {
            return (new DateTimeImmutable($value, new DateTimeZone($timezone)))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d H:i:s');
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * The timezones a raw value in this gym's rows may have been written in.
     *
     * @return array<int, string>
     */
    private function timezonesFor(mixed $gymId): array
    {
        $gymId = (int) $gymId;
        if (isset($this->zonesByGym[$gymId])) {
            return $this->zonesByGym[$gymId];
        }

        $zones = ['UTC', (string) config('app.timezone', 'UTC')];

        $gymZone = $this->gymTimezones()[$gymId] ?? null;
        if ($gymZone !== null) {
            $zones[] = $gymZone;
        }

        return $this->zonesByGym[$gymId] = array_values(array_unique(array_filter($zones, fn (string $zone): bool => $this->validZone($zone))));
    }

    /**
     * @return array<int, string>
     */
    private function gymTimezones(): array
    {
        if ($this->gymTimezones !== null) {
            return $this->gymTimezones;
        }

        $this->gymTimezones = [];

        try {
            $schema = $this->db()->getSchemaBuilder();
            if ($schema->hasTable('gyms') && $schema->hasColumn('gyms', 'timezone')) {
                $this->gymTimezones = $this->db()->table('gyms')
                    ->whereNotNull('timezone')
                    ->pluck('timezone', 'id')
                    ->map(fn ($zone) => (string) $zone)
                    ->all();
            }
        } catch (\Throwable) {
            // Without gym timezones, UTC and the app's timezone still apply.
        }

        return $this->gymTimezones;
    }

    private function validZone(string $zone): bool
    {
        try {
            new DateTimeZone($zone);

            return $zone !== '';
        } catch (\Throwable) {
            return false;
        }
    }
}
