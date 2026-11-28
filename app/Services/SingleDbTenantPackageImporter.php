<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\User;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use InvalidArgumentException;
use RuntimeException;

/**
 * Writes a single_db move package (the rows and users one gym owns, as the
 * source node exported them) into this node's database.
 *
 * Two callers: the internal import endpoint on a client node that is the
 * target of a move (ClusterController::importSingleDbPackage), and the admin
 * node itself when a gym moves back onto it (TenantMigrationService), which
 * cannot post a request to itself.
 *
 * Rows arrive with the ids they had on the source. Every table gets an id
 * offset past this node's highest id, columns that reference other tables in
 * the package are shifted the same way, user references are mapped through
 * the users' uuids, and uuids are made new. The gym's rows already here are
 * deleted first, so a retry lands the same package again.
 */
class SingleDbTenantPackageImporter
{
    /**
     * Tables the admin node is the system of record for, whether the gym is
     * hosted there or not. A gym moving back onto the admin node keeps the
     * admin's rows in these: the package carries the hosting node's copies,
     * which are at best mirrors and may be stale.
     *
     * - email_package_assignments: assignments are kept on the admin node and
     *   pushed to the hosting node as an allowance.
     * - server_node_launches: the admin launches and tracks nodes.
     * - shop_orders: the admin holds every hardware order; nodes ask it.
     * - support_tickets: the admin's queue is synced from every node, with
     *   each ticket's messages, and admin replies are written there.
     */
    public const ADMIN_NODE_OWNED_TABLES = [
        'email_package_assignments',
        'server_node_launches',
        'shop_orders',
        'support_tickets',
    ];

    /**
     * Audit events only the admin node writes about a gym: its staff signing
     * in as the owner, changing the gym's Stripe Connect account, or assigning
     * it an email package. The hosting node never has the ones written while
     * the gym was away, so a gym moving back onto the admin node keeps the
     * admin's rows for these events. The package's rows for them are copies
     * the node took when the gym left, and come in only where the admin has
     * no row for that event at that time.
     */
    public const ADMIN_NODE_OWNED_AUDIT_EVENTS = [
        'admin_magic_login',
        'stripe_connect_admin',
        'system.email_package_assigned',
        'system.email_package_assignment_cancelled',
    ];

    private const EXCLUDED_TABLES = ['gyms', 'users', 'tenant_migrations'];

    /**
     * Turn the wire form of a package back into an array.
     *
     * @return array<string,mixed>
     *
     * @throws InvalidArgumentException the data cannot be a package (the endpoint answers 400)
     * @throws RuntimeException this node cannot decode it (the endpoint answers 500)
     */
    public function decode(string $encoding, string $packageData): array
    {
        if ($encoding === 'gzip+base64') {
            if (! function_exists('gzdecode')) {
                throw new RuntimeException('gzdecode is not available on this node; cannot import compressed packages.');
            }

            $binary = base64_decode($packageData, true);
            if ($binary === false) {
                throw new InvalidArgumentException('Invalid base64 package_data.');
            }

            $decoded = gzdecode($binary);
            if ($decoded === false) {
                throw new InvalidArgumentException('Failed to gzdecode package_data.');
            }

            $json = $decoded;
        } elseif ($encoding === 'json') {
            $json = $packageData;
        } else {
            throw new InvalidArgumentException('Unsupported package_encoding: '.$encoding);
        }

        $package = json_decode($json, true, 512, JSON_THROW_ON_ERROR);

        if (! is_array($package)) {
            throw new InvalidArgumentException('Package JSON is malformed.');
        }

        return $package;
    }

    /**
     * Write the package. The gym row is written first (keyed on uuid), then the
     * users, then every table in the package.
     *
     * @param  array<string,mixed>  $gymData  the gym row as the admin sends it: uuid plus the columns to write
     * @param  array<string,mixed>  $package  a decoded package (see decode)
     * @param  Closure(array<string,mixed>, array<string,mixed>): array<string,mixed>  $prepareGymAttributes
     *         the caller's last word on the gym row before it is written: given the
     *         non-null attributes and the raw gym data, returns the attributes to write
     * @param  list<string>  $skipTables  tables this node keeps as they are; tables in the
     *         package that reference them are kept too, or their rows would point at the
     *         wrong parents
     * @param  bool  $quietGymWrite  write the gym row without firing its model events
     * @param  list<string>  $keptAuditEvents  audit events this node keeps its own rows for
     *         (see ADMIN_NODE_OWNED_AUDIT_EVENTS); the package's rows for them are added
     *         only where this node has no row for the same event at the same time
     * @return array{target_gym_id:int, source_gym_id:int, migrated_users:int, table_counts:array<string,int>, skipped_tables:list<string>}
     *
     * @throws InvalidArgumentException the package does not fit the gym (the endpoint answers 400)
     * @throws RuntimeException a table in the package is missing here
     */
    public function import(
        array $gymData,
        array $package,
        Closure $prepareGymAttributes,
        array $skipTables = [],
        bool $quietGymWrite = false,
        array $keptAuditEvents = [],
    ): array {
        $gymUuid = (string) ($gymData['uuid'] ?? '');

        if (($package['gym_uuid'] ?? null) !== $gymUuid) {
            throw new InvalidArgumentException('Package gym_uuid does not match request gym.uuid.');
        }

        $sourceGymId = isset($package['source_gym_id']) && is_numeric($package['source_gym_id']) ? (int) $package['source_gym_id'] : 0;
        $usersData = $package['users'] ?? [];
        $tables = $package['tables'] ?? [];

        if (! is_array($usersData) || ! is_array($tables)) {
            throw new InvalidArgumentException('Package payload missing users/tables arrays.');
        }

        if (array_keys($tables) === []) {
            throw new InvalidArgumentException('Package contains no tables to import.');
        }

        // Make long-running imports resilient to disconnects/timeouts.
        if (function_exists('ignore_user_abort')) {
            @ignore_user_abort(true);
        }
        if (function_exists('set_time_limit')) {
            @set_time_limit(0);
        }

        $dbName = $this->databaseName();

        $skipped = $this->tablesToSkip($dbName, array_keys($tables), $skipTables);
        foreach ($skipped as $table) {
            unset($tables[$table]);
        }

        $result = DB::transaction(function () use ($gymData, $gymUuid, $tables, $usersData, $sourceGymId, $dbName, $prepareGymAttributes, $quietGymWrite, $keptAuditEvents): array {
            // Upsert gym record keyed on UUID.
            $gymAttributes = collect($gymData)->except(['uuid', 'package_snapshots'])->filter(fn ($v) => $v !== null)->toArray();
            $gymAttributes = $prepareGymAttributes($gymAttributes, $gymData);

            $writeGym = function () use ($gymUuid, $gymAttributes): Gym {
                $gym = Gym::withTrashed()->updateOrCreate(
                    ['uuid' => $gymUuid],
                    $gymAttributes
                );

                if ($gym->trashed()) {
                    $gym->restore();
                }

                return $gym;
            };
            $gym = $quietGymWrite ? Gym::withoutEvents($writeGym) : $writeGym();

            $targetGymId = (int) $gym->id;
            $tableNames = array_keys($tables);

            $columnsByTable = [];
            foreach ($tableNames as $table) {
                if (! Schema::hasTable($table)) {
                    throw new RuntimeException("Target table '{$table}' does not exist.");
                }

                $columnsByTable[$table] = array_fill_keys(Schema::getColumnListing($table), true);
            }

            $hasGymId = [];
            $hasId = [];
            foreach ($tables as $table => $rows) {
                if (! is_array($rows) || $rows === []) {
                    continue;
                }

                $firstRow = null;
                foreach ($rows as $r) {
                    if (is_array($r)) {
                        $firstRow = $r;
                        break;
                    }
                }

                if (! is_array($firstRow)) {
                    continue;
                }

                if (isset($columnsByTable[$table]['gym_id']) && array_key_exists('gym_id', $firstRow)) {
                    $hasGymId[$table] = true;
                }
                if (isset($columnsByTable[$table]['id']) && array_key_exists('id', $firstRow)) {
                    $hasId[$table] = true;
                }
            }

            // Purge dependent rows from child tables that do not carry gym_id
            // (for example support_ticket_messages) before we purge gym_id tables.
            $this->purgeDependentRowsForGym(
                dbName: $dbName,
                packageTables: $tableNames,
                hasGymId: $hasGymId,
                targetGymId: $targetGymId,
            );

            // Now purge all gym_id-scoped tables for this gym, except the audit rows this node keeps.
            $keepsAuditRows = $keptAuditEvents !== [] && ($hasGymId['audit_logs'] ?? false) === true;
            foreach ($tableNames as $table) {
                if (($hasGymId[$table] ?? false) !== true) {
                    continue;
                }

                $purge = DB::table($table)->where('gym_id', $targetGymId);
                if ($table === 'audit_logs' && $keepsAuditRows) {
                    $purge->whereNotIn('event', $keptAuditEvents);
                }
                $purge->delete();
            }

            // The kept audit rows by event and time, so the package's copies of them are left out.
            $keptAuditRows = [];
            if ($keepsAuditRows) {
                DB::table('audit_logs')
                    ->where('gym_id', $targetGymId)
                    ->whereIn('event', $keptAuditEvents)
                    ->get(['event', 'created_at'])
                    ->each(function ($row) use (&$keptAuditRows): void {
                        $keptAuditRows[$row->event.'|'.$row->created_at] = true;
                    });
            }

            // Upsert users and build an old_id -> new_id map.
            $userIdMap = [];
            $pendingUserRefUpdates = [];
            $fillable = (new User)->getFillable();
            $fillableMap = array_fill_keys($fillable, true);

            foreach ($usersData as $row) {
                if (! is_array($row)) {
                    continue;
                }

                $oldId = isset($row['id']) && is_numeric($row['id']) ? (int) $row['id'] : null;
                $uuid = isset($row['uuid']) ? (string) $row['uuid'] : '';
                if ($oldId === null || $uuid === '') {
                    continue;
                }

                $passwordHash = isset($row['password_hash']) ? (string) $row['password_hash'] : null;

                $attrs = TenantMoveSecrets::sealUser($row, array_intersect_key($row, $fillableMap));
                unset($attrs['password']);
                unset($attrs['gym_id']);

                $pendingUserRefUpdates[] = [
                    'uuid' => $uuid,
                    'trainer_id' => $attrs['trainer_id'] ?? null,
                    'approved_by' => $attrs['approved_by'] ?? null,
                ];

                $attrs['trainer_id'] = null;
                $attrs['approved_by'] = null;
                $attrs['gym_id'] = $targetGymId;
                $attrs['password'] = 'temporary-'.Str::random(32);

                $attrs = collect($attrs)->filter(fn ($v) => $v !== null)->toArray();
                $attrs['trainer_id'] = null;
                $attrs['approved_by'] = null;

                $user = User::withTrashed()->updateOrCreate(['uuid' => $uuid], $attrs);
                if ($user->trashed()) {
                    $user->restore();
                }

                if (! empty($passwordHash)) {
                    DB::table('users')->where('id', $user->id)->update(['password' => $passwordHash]);
                }

                $userIdMap[$oldId] = $user->id;
            }

            foreach ($pendingUserRefUpdates as $row) {
                $uuid = (string) ($row['uuid'] ?? '');
                if ($uuid === '') {
                    continue;
                }

                $updates = [];

                $trainerOld = $row['trainer_id'] ?? null;
                if (is_numeric($trainerOld) && isset($userIdMap[(int) $trainerOld])) {
                    $updates['trainer_id'] = $userIdMap[(int) $trainerOld];
                }

                $approvedOld = $row['approved_by'] ?? null;
                if (is_numeric($approvedOld) && isset($userIdMap[(int) $approvedOld])) {
                    $updates['approved_by'] = $userIdMap[(int) $approvedOld];
                }

                if ($updates !== []) {
                    User::query()->where('uuid', $uuid)->update($updates);
                }
            }

            // Prepare per-table ID offsets (to avoid PK collisions).
            $offsetByTable = [];
            foreach ($tableNames as $table) {
                if (($hasId[$table] ?? false) !== true) {
                    continue;
                }

                $maxId = DB::table($table)->max('id');
                $offsetByTable[$table] = is_numeric($maxId) ? (int) $maxId : 0;
            }

            $tablesWithOffsets = array_keys($offsetByTable);

            $lastWordToTable = [];
            $lastWordAmbiguous = [];
            foreach ($tablesWithOffsets as $table) {
                $singular = Str::singular($table);
                $lastWord = Str::contains($singular, '_') ? Str::afterLast($singular, '_') : $singular;
                if (isset($lastWordToTable[$lastWord])) {
                    $lastWordAmbiguous[$lastWord] = true;
                } else {
                    $lastWordToTable[$lastWord] = $table;
                }
            }

            $resolveReferencedTable = function (string $column) use ($tablesWithOffsets, $lastWordToTable, $lastWordAmbiguous): ?string {
                if (! Str::endsWith($column, '_id')) {
                    return null;
                }

                $base = substr($column, 0, -3);

                if (in_array($base, $tablesWithOffsets, true)) {
                    return $base;
                }

                $plural = Str::plural($base);
                if (in_array($plural, $tablesWithOffsets, true)) {
                    return $plural;
                }

                $last = Str::contains($base, '_') ? Str::afterLast($base, '_') : $base;
                if (! isset($lastWordAmbiguous[$last]) && isset($lastWordToTable[$last])) {
                    return $lastWordToTable[$last];
                }

                return null;
            };

            $isUserIdLikeColumn = function (string $column): bool {
                return $column === 'user_id'
                    || Str::endsWith($column, '_user_id')
                    || Str::endsWith($column, '_by')
                    || in_array($column, ['trainer_id', 'staff_id', 'substitute_trainer_id', 'related_member_id', 'approved_by'], true);
            };

            $migratedCounts = [];
            DB::statement('SET FOREIGN_KEY_CHECKS=0');

            try {
                foreach ($tables as $table => $rows) {
                    if (! is_array($rows) || $rows === []) {
                        $migratedCounts[$table] = 0;

                        continue;
                    }

                    $offset = $offsetByTable[$table] ?? 0;
                    $newRows = [];
                    $alreadyHere = 0;

                    foreach ($rows as $row) {
                        if (! is_array($row)) {
                            continue;
                        }

                        if ($table === 'audit_logs'
                            && isset($keptAuditRows[($row['event'] ?? '').'|'.($row['created_at'] ?? '')])) {
                            $alreadyHere++;

                            continue;
                        }

                        $new = array_intersect_key($row, $columnsByTable[$table] ?? []);
                        $new = TenantMoveSecrets::sealRow($table, $row, $new);

                        if (array_key_exists('gym_id', $new)) {
                            $new['gym_id'] = $targetGymId;
                        }

                        if (($hasId[$table] ?? false) === true && isset($new['id']) && is_numeric($new['id'])) {
                            $new['id'] = (int) $new['id'] + $offset;
                        }

                        // Regenerate UUIDs to avoid unique constraint violations from
                        // orphaned rows left by incomplete deletes or previous migrations.
                        if (array_key_exists('uuid', $new)) {
                            $new['uuid'] = (string) Str::uuid();
                        }

                        foreach ($new as $col => $val) {
                            if ($val === null || ! is_string($col)) {
                                continue;
                            }

                            if ($col === 'gym_id' || $col === 'id') {
                                continue;
                            }

                            if ($isUserIdLikeColumn($col)) {
                                if (is_numeric($val) && isset($userIdMap[(int) $val])) {
                                    $new[$col] = $userIdMap[(int) $val];
                                }

                                continue;
                            }

                            if (Str::endsWith($col, '_id') && is_numeric($val) && $col !== 'user_id') {
                                $refTable = $resolveReferencedTable($col);
                                if ($refTable !== null && isset($offsetByTable[$refTable])) {
                                    $new[$col] = (int) $val + (int) $offsetByTable[$refTable];
                                }
                            }
                        }

                        $newRows[] = $new;
                    }

                    // Use REPLACE INTO instead of INSERT to handle duplicate key
                    // conflicts from orphaned rows left by incomplete deletes.
                    // REPLACE deletes the conflicting old row and inserts the new one.
                    $safeTable = str_replace('`', '``', $table);
                    foreach (array_chunk($newRows, 500) as $chunk) {
                        if ($chunk === []) {
                            continue;
                        }

                        $columns = array_keys($chunk[0]);
                        if ($columns === []) {
                            continue;
                        }

                        $colList = implode(', ', array_map(fn ($c) => '`'.str_replace('`', '``', $c).'`', $columns));
                        $placeholders = '('.implode(', ', array_fill(0, count($columns), '?')).')';
                        $valuesList = implode(', ', array_fill(0, count($chunk), $placeholders));

                        $params = [];
                        foreach ($chunk as $row) {
                            foreach ($columns as $col) {
                                $params[] = $row[$col] ?? null;
                            }
                        }

                        DB::statement("REPLACE INTO `{$safeTable}` ({$colList}) VALUES {$valuesList}", $params);
                    }

                    // Rows already here count as arrived, or the move's parity check fails.
                    $migratedCounts[$table] = count($newRows) + $alreadyHere;
                }
            } finally {
                DB::statement('SET FOREIGN_KEY_CHECKS=1');
            }

            return [
                'target_gym_id' => $targetGymId,
                'source_gym_id' => $sourceGymId,
                'migrated_users' => count($userIdMap),
                'table_counts' => $migratedCounts,
            ];
        });

        $result['skipped_tables'] = $skipped;

        return $result;
    }

    /**
     * The package tables to leave alone: the ones asked for, and every package
     * table that references one of them (directly or through another skipped
     * table). Those rows would otherwise point at parents that were never
     * imported, or at the wrong rows here once their ids were shifted.
     *
     * @param  list<string>  $packageTables
     * @param  list<string>  $skipTables
     * @return list<string>
     */
    private function tablesToSkip(string $dbName, array $packageTables, array $skipTables): array
    {
        $skipped = array_values(array_intersect($packageTables, $skipTables));
        if ($skipped === []) {
            return [];
        }

        $inPackage = array_fill_keys($packageTables, true);
        $relations = $this->foreignKeyRelations($dbName, self::EXCLUDED_TABLES);

        do {
            $added = false;
            foreach ($relations as $relation) {
                $child = (string) ($relation['child_table'] ?? '');
                $parent = (string) ($relation['parent_table'] ?? '');
                if ($child === '' || ! isset($inPackage[$child]) || in_array($child, $skipped, true)) {
                    continue;
                }

                if (in_array($parent, $skipped, true)) {
                    $skipped[] = $child;
                    $added = true;
                }
            }
        } while ($added);

        return $skipped;
    }

    private function databaseName(): string
    {
        $dbRow = DB::selectOne('SELECT DATABASE() as db');

        return (string) (($dbRow->db ?? null) ?: DB::connection()->getDatabaseName());
    }

    /**
     * Purge dependent rows for a gym from single_db child tables without gym_id.
     *
     * This makes import retries idempotent even when non-gym_id child tables are present
     * in the package (for example support_ticket_messages).
     *
     * @param  array<int,string>  $packageTables
     * @param  array<string,bool>  $hasGymId
     */
    public function purgeDependentRowsForGym(
        string $dbName,
        array $packageTables,
        array $hasGymId,
        int $targetGymId,
    ): void {
        if ($packageTables === []) {
            return;
        }

        $packageLookup = array_fill_keys($packageTables, true);
        $relations = array_values(array_filter(
            $this->foreignKeyRelations($dbName, self::EXCLUDED_TABLES),
            static fn (array $relation): bool => isset($packageLookup[(string) ($relation['child_table'] ?? '')])
                && isset($packageLookup[(string) ($relation['parent_table'] ?? '')])
        ));

        if ($relations === []) {
            return;
        }

        $requiredParentColumnsByTable = [];
        foreach ($relations as $relation) {
            $parentTable = (string) ($relation['parent_table'] ?? '');
            $parentColumn = (string) ($relation['parent_column'] ?? '');
            if ($parentTable === '' || $parentColumn === '') {
                continue;
            }
            $requiredParentColumnsByTable[$parentTable][$parentColumn] = true;
        }

        $knownValues = [];

        // Seed parent values from gym_id-scoped tables currently on the target node.
        foreach ($packageTables as $table) {
            if (($hasGymId[$table] ?? false) !== true) {
                continue;
            }

            $requiredColumns = array_keys($requiredParentColumnsByTable[$table] ?? []);
            if ($requiredColumns === []) {
                continue;
            }

            $rows = DB::table($table)
                ->select($requiredColumns)
                ->where('gym_id', $targetGymId)
                ->get();

            foreach ($rows as $record) {
                foreach ($requiredColumns as $column) {
                    $this->addKnownValue($knownValues, $table, $column, $record->{$column} ?? null);
                }
            }
        }

        if ($knownValues === []) {
            return;
        }

        $processedRelationValues = [];
        $maxPasses = max(1, count($relations) * 4);

        for ($pass = 0; $pass < $maxPasses; $pass++) {
            $workDone = false;

            foreach ($relations as $relation) {
                $childTable = (string) ($relation['child_table'] ?? '');
                $childColumn = (string) ($relation['child_column'] ?? '');
                $parentTable = (string) ($relation['parent_table'] ?? '');
                $parentColumn = (string) ($relation['parent_column'] ?? '');

                if ($childTable === '' || $childColumn === '' || $parentTable === '' || $parentColumn === '') {
                    continue;
                }

                // gym_id tables are purged in a dedicated step.
                if (($hasGymId[$childTable] ?? false) === true) {
                    continue;
                }

                $parentValues = $this->knownValues($knownValues, $parentTable, $parentColumn);
                if ($parentValues === []) {
                    continue;
                }

                $relationKey = $childTable.':'.$childColumn.':'.$parentTable.':'.$parentColumn;
                $seenValues = $processedRelationValues[$relationKey] ?? [];
                $unprocessedValues = [];

                foreach ($parentValues as $value) {
                    $valueKey = $this->valueKey($value);
                    if ($valueKey === null || isset($seenValues[$valueKey])) {
                        continue;
                    }

                    $unprocessedValues[$valueKey] = $value;
                }

                if ($unprocessedValues === []) {
                    continue;
                }

                $childRequiredColumns = array_keys($requiredParentColumnsByTable[$childTable] ?? []);

                foreach (array_chunk(array_values($unprocessedValues), 1000) as $chunk) {
                    if ($childRequiredColumns !== []) {
                        $rows = DB::table($childTable)
                            ->select($childRequiredColumns)
                            ->whereIn($childColumn, $chunk)
                            ->get();

                        foreach ($rows as $record) {
                            foreach ($childRequiredColumns as $column) {
                                if ($this->addKnownValue($knownValues, $childTable, $column, $record->{$column} ?? null)) {
                                    $workDone = true;
                                }
                            }
                        }
                    }

                    $deleted = DB::table($childTable)->whereIn($childColumn, $chunk)->delete();
                    if ($deleted > 0) {
                        $workDone = true;
                    }
                }

                foreach (array_keys($unprocessedValues) as $valueKey) {
                    $processedRelationValues[$relationKey][$valueKey] = true;
                }
            }

            if (! $workDone) {
                break;
            }
        }
    }

    /**
     * Every foreign key in the database, except those touching the excluded tables.
     *
     * @param  array<int,string>  $excludedTables
     * @return array<int,array{child_table:string,child_column:string,parent_table:string,parent_column:string}>
     */
    public function foreignKeyRelations(string $dbName, array $excludedTables): array
    {
        $excludedLookup = array_fill_keys($excludedTables, true);
        $relations = [];

        try {
            $rows = DB::select(
                'SELECT table_name AS child_table, column_name AS child_column, referenced_table_name AS parent_table, referenced_column_name AS parent_column
                 FROM information_schema.key_column_usage
                 WHERE table_schema = ? AND referenced_table_name IS NOT NULL',
                [$dbName]
            );

            foreach ($rows as $row) {
                $childTable = (string) ($row->child_table ?? '');
                $childColumn = (string) ($row->child_column ?? '');
                $parentTable = (string) ($row->parent_table ?? '');
                $parentColumn = (string) ($row->parent_column ?? '');

                if ($childTable === '' || $childColumn === '' || $parentTable === '' || $parentColumn === '') {
                    continue;
                }

                if (isset($excludedLookup[$childTable]) || isset($excludedLookup[$parentTable])) {
                    continue;
                }

                $key = $childTable.':'.$childColumn.':'.$parentTable.':'.$parentColumn;
                $relations[$key] = [
                    'child_table' => $childTable,
                    'child_column' => $childColumn,
                    'parent_table' => $parentTable,
                    'parent_column' => $parentColumn,
                ];
            }
        } catch (\Throwable) {
            // Ignore and fall back to SHOW CREATE TABLE parsing below.
        }

        if ($relations !== []) {
            return array_values($relations);
        }

        return $this->foreignKeyRelationsFromShowCreate($excludedLookup);
    }

    /**
     * Fallback FK discovery when information_schema access is restricted.
     *
     * @param  array<string,bool>  $excludedLookup
     * @return array<int,array{child_table:string,child_column:string,parent_table:string,parent_column:string}>
     */
    private function foreignKeyRelationsFromShowCreate(array $excludedLookup): array
    {
        $relations = [];

        try {
            $showTables = DB::select('SHOW TABLES');
        } catch (\Throwable) {
            return [];
        }

        foreach ($showTables as $tableRow) {
            $values = array_values((array) $tableRow);
            $childTable = isset($values[0]) ? (string) $values[0] : '';
            if ($childTable === '' || isset($excludedLookup[$childTable])) {
                continue;
            }

            $safeTable = str_replace('`', '``', $childTable);

            try {
                $createRow = DB::selectOne("SHOW CREATE TABLE `{$safeTable}`");
            } catch (\Throwable) {
                continue;
            }

            if (! $createRow) {
                continue;
            }

            $rowValues = array_values((array) $createRow);
            $createSql = isset($rowValues[1]) ? (string) $rowValues[1] : '';
            if ($createSql === '') {
                continue;
            }

            if (! preg_match_all(
                '/FOREIGN KEY \(`([^`]+)`\) REFERENCES (?:`[^`]+`\.)?`([^`]+)` \(`([^`]+)`\)/i',
                $createSql,
                $matches,
                PREG_SET_ORDER
            )) {
                continue;
            }

            foreach ($matches as $match) {
                $childColumn = (string) ($match[1] ?? '');
                $parentTable = (string) ($match[2] ?? '');
                $parentColumn = (string) ($match[3] ?? '');

                if ($childColumn === '' || $parentTable === '' || $parentColumn === '') {
                    continue;
                }

                if (isset($excludedLookup[$parentTable])) {
                    continue;
                }

                $key = $childTable.':'.$childColumn.':'.$parentTable.':'.$parentColumn;
                $relations[$key] = [
                    'child_table' => $childTable,
                    'child_column' => $childColumn,
                    'parent_table' => $parentTable,
                    'parent_column' => $parentColumn,
                ];
            }
        }

        return array_values($relations);
    }

    /**
     * @param  array<string,array<string,array<string,mixed>>>  $knownValues
     */
    public function addKnownValue(array &$knownValues, string $table, string $column, mixed $value): bool
    {
        $valueKey = $this->valueKey($value);
        if ($valueKey === null) {
            return false;
        }

        if (isset($knownValues[$table][$column][$valueKey])) {
            return false;
        }

        $knownValues[$table][$column][$valueKey] = $value;

        return true;
    }

    /**
     * @param  array<string,array<string,array<string,mixed>>>  $knownValues
     * @return array<int,mixed>
     */
    public function knownValues(array $knownValues, string $table, string $column): array
    {
        if (! isset($knownValues[$table][$column])) {
            return [];
        }

        return array_values($knownValues[$table][$column]);
    }

    public function valueKey(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }

        if (is_bool($value)) {
            return 'b:'.($value ? '1' : '0');
        }

        if (is_int($value)) {
            return 'i:'.(string) $value;
        }

        if (is_float($value)) {
            return 'f:'.sprintf('%.12F', $value);
        }

        if (is_string($value)) {
            return 's:'.$value;
        }

        if ($value instanceof \Stringable) {
            return 's:'.(string) $value;
        }

        if (is_numeric($value)) {
            return 'n:'.(string) $value;
        }

        return null;
    }
}
