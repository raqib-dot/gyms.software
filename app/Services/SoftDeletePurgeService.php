<?php

namespace App\Services;

use App\Models\User;
use App\Support\PublicAvatarFile;
use Illuminate\Database\Connection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;

class SoftDeletePurgeService
{
    /**
     * Permanently delete all rows with deleted_at IS NOT NULL across all tables in the
     * current database/schema.
     *
     * Returns per-table delete counts (only tables where count > 0).
     *
     * @return array<string, int>
     */
    public function purgeAllSoftDeletedRows(?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        $tables = $this->tablesWithDeletedAtColumn($connectionName);
        if (!$tables) {
            return [];
        }

        sort($tables);

        $counts = [];

        // Profile pictures sit on the public disk, open to anyone with the
        // link. Once the account row is gone nothing points at the file any
        // more, so it would stay online for good. Read before the users are
        // purged below.
        $avatarPaths = in_array('users', $tables, true)
            ? $this->deletedUserAvatarPaths($connection)
            : [];

        // Deleted users go through the member purge, so their photos, ID and
        // medical documents and check-in photos go with them, and audit rows
        // about them lose the copies of their details. A plain delete left
        // all of those behind with nothing pointing at them. That purge works
        // on the app's own database, so users anywhere else stay deleted but
        // are not removed here.
        if (in_array('users', $tables, true)) {
            $tables = array_values(array_diff($tables, ['users']));

            if ($this->isAppDatabase($connectionName)) {
                // Before the transaction below: the purge deletes the files
                // only once its own rows are saved.
                $users = app(DatabaseCleanupService::class)->purgeUsers(
                    fn () => User::query()->withoutGlobalScope('gym')->onlyTrashed()
                );
                if ($users > 0) {
                    $counts['users'] = $users;
                }
            }
        }

        // Purge deleted memberships before deleted plans, so a plan whose memberships were
        // all deleted can go in the same run (see planReferenceColumns below).
        if (in_array('memberships', $tables, true)) {
            $tables = array_values(array_diff($tables, ['memberships']));
            array_unshift($tables, 'memberships');
        }

        // Deleted sessions go before deleted class types for the same reason.
        if (in_array('class_schedules', $tables, true)) {
            $tables = array_values(array_diff($tables, ['class_schedules']));
            array_unshift($tables, 'class_schedules');
        }

        $planReferenceColumns = in_array('membership_plans', $tables, true)
            ? $this->planReferenceColumns($connectionName)
            : [];

        $sessionsPointAtClassTypes = in_array('gym_classes', $tables, true)
            && $this->sessionsPointAtClassTypes($connectionName);

        $counts = $connection->transaction(function () use ($tables, $connection, $planReferenceColumns, $sessionsPointAtClassTypes, $counts) {
            foreach ($tables as $table) {
                $query = $connection->table($table)->whereNotNull('deleted_at');

                // Deleting a plan row cascades to every membership on it through
                // memberships.membership_plan_id, including live, paused and pending ones,
                // and nulls pending_plan_id, which silently cancels a booked plan change.
                // A deleted plan only means "no longer sold", so keep any plan a remaining
                // membership still points at.
                if ($table === 'membership_plans') {
                    $this->keepPlansStillInUse($query, $planReferenceColumns, false);
                }

                // Deleting a class type cascades to every session of it through
                // class_schedules.gym_class_id, and each session takes its bookings
                // with it. Deleting a class type only removes its upcoming sessions,
                // so this also wiped every past session, with the attendance and
                // paid drop-in bookings on it. Keep any class type a session still
                // points at.
                if ($table === 'gym_classes' && $sessionsPointAtClassTypes) {
                    $this->keepClassTypesStillInUse($query, false);
                }

                $deleted = $query->delete();
                if ($deleted > 0) {
                    $counts[$table] = (int) $deleted;
                }
            }

            return $counts;
        });

        foreach ($avatarPaths as $path) {
            PublicAvatarFile::deleteUnlessShared($path, $connectionName);
        }

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    private function deletedUserAvatarPaths(Connection $connection): array
    {
        try {
            return $connection->table('users')
                ->whereNotNull('deleted_at')
                ->whereNotNull('avatar_path')
                ->where('avatar_path', '!=', '')
                ->pluck('avatar_path')
                ->filter(fn ($path) => is_string($path))
                ->unique()
                ->values()
                ->all();
        } catch (\Throwable) {
            // A users table without the column has no pictures to clear.
            return [];
        }
    }

    /**
     * Leave out class types a session still points at.
     *
     * @param bool $ignoreDeletedSessions true when soft-deleted sessions are gone
     *                                    before the class types are deleted
     */
    private function keepClassTypesStillInUse(Builder $query, bool $ignoreDeletedSessions): void
    {
        $query->whereNotExists(function ($exists) use ($ignoreDeletedSessions) {
            $exists->selectRaw('1')
                ->from('class_schedules')
                ->whereColumn('class_schedules.gym_class_id', 'gym_classes.id');

            if ($ignoreDeletedSessions) {
                $exists->whereNull('class_schedules.deleted_at');
            }
        });
    }

    private function sessionsPointAtClassTypes(?string $connectionName): bool
    {
        $schema = DB::connection($connectionName)->getSchemaBuilder();

        return $schema->hasTable('class_schedules') && $schema->hasColumn('class_schedules', 'gym_class_id');
    }

    /**
     * Whether this connection is the app's own database, the one the User
     * model and the member purge work on.
     */
    private function isAppDatabase(?string $connectionName): bool
    {
        if ($connectionName === null || $connectionName === DB::getDefaultConnection()) {
            return true;
        }

        $connection = DB::connection($connectionName);
        $default = DB::connection();

        return $connection->getDriverName() === $default->getDriverName()
            && (string) $connection->getDatabaseName() === (string) $default->getDatabaseName();
    }

    /**
     * Leave out plans a membership still points at.
     *
     * @param array<int, string> $planReferenceColumns
     * @param bool $ignoreDeletedMemberships true when soft-deleted memberships are gone
     *                                       before the plans are deleted
     */
    private function keepPlansStillInUse(Builder $query, array $planReferenceColumns, bool $ignoreDeletedMemberships): void
    {
        if ($planReferenceColumns === []) {
            return;
        }

        $query->whereNotExists(function ($exists) use ($planReferenceColumns, $ignoreDeletedMemberships) {
            $exists->selectRaw('1')
                ->from('memberships')
                ->where(function ($references) use ($planReferenceColumns) {
                    foreach ($planReferenceColumns as $column) {
                        $references->orWhereColumn('memberships.' . $column, 'membership_plans.id');
                    }
                });

            if ($ignoreDeletedMemberships) {
                $exists->whereNull('memberships.deleted_at');
            }
        });
    }

    /**
     * The memberships columns that point at membership_plans on this connection.
     *
     * @return array<int, string>
     */
    private function planReferenceColumns(?string $connectionName): array
    {
        $schema = DB::connection($connectionName)->getSchemaBuilder();
        if (!$schema->hasTable('memberships')) {
            return [];
        }

        return array_values(array_filter(
            ['membership_plan_id', 'pending_plan_id', 'previous_plan_id'],
            fn (string $column): bool => $schema->hasColumn('memberships', $column)
        ));
    }

    /**
     * Detect soft-deleted rows without deleting them.
     *
     * Returns per-table row counts (only tables where count > 0).
     *
     * @return array<string, int>
     */
    public function countAllSoftDeletedRows(?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        $tables = $this->tablesWithDeletedAtColumn($connectionName);
        if (!$tables) {
            return [];
        }

        sort($tables);

        // Count what the purge will really delete. It keeps plans a membership still uses,
        // and counting those would leave the preview above zero after every purge, so it
        // would look as if the purge had failed.
        $planReferenceColumns = in_array('membership_plans', $tables, true)
            ? $this->planReferenceColumns($connectionName)
            : [];
        // The purge deletes soft-deleted memberships before plans, so those do not keep a plan.
        $membershipsArePurged = in_array('memberships', $tables, true);
        // And soft-deleted sessions before class types.
        $sessionsArePurged = in_array('class_schedules', $tables, true);
        $sessionsPointAtClassTypes = in_array('gym_classes', $tables, true)
            && $this->sessionsPointAtClassTypes($connectionName);

        $counts = [];
        foreach ($tables as $table) {
            // Users only go from the app's own database, see purgeAllSoftDeletedRows().
            if ($table === 'users' && ! $this->isAppDatabase($connectionName)) {
                continue;
            }

            $query = $connection->table($table)->whereNotNull('deleted_at');
            if ($table === 'membership_plans') {
                $this->keepPlansStillInUse($query, $planReferenceColumns, $membershipsArePurged);
            }
            if ($table === 'gym_classes' && $sessionsPointAtClassTypes) {
                $this->keepClassTypesStillInUse($query, $sessionsArePurged);
            }

            $count = (int) $query->count();
            if ($count > 0) {
                $counts[$table] = $count;
            }
        }

        return $counts;
    }

    /**
     * @return array<int, string>
     */
    private function tablesWithDeletedAtColumn(?string $connectionName = null): array
    {
        $connection = DB::connection($connectionName);
        $driver = $connection->getDriverName();

        if ($driver === 'mysql') {
            $dbName = $connection->getDatabaseName();

            // MySQL 8 returns information_schema column keys in uppercase, so alias
            // explicitly and fall back to the uppercase key for older drivers.
            $rows = $connection->select(
                'SELECT table_name AS table_name FROM information_schema.columns WHERE table_schema = ? AND column_name = ?',
                [$dbName, 'deleted_at']
            );

            $tables = [];
            foreach ($rows as $row) {
                $table = $row->table_name ?? $row->TABLE_NAME ?? null;
                if (is_string($table) && $table !== '') {
                    $tables[] = $table;
                }
            }

            return array_values(array_unique($tables));
        }

        if ($driver === 'sqlite') {
            $tables = [];

            $tableRows = $connection->select("SELECT name FROM sqlite_master WHERE type='table' AND name NOT LIKE 'sqlite_%'");
            foreach ($tableRows as $row) {
                $table = $row->name ?? null;
                if (!is_string($table) || $table === '') {
                    continue;
                }

                $escaped = str_replace("'", "''", $table);
                $cols = $connection->select("PRAGMA table_info('{$escaped}')");

                foreach ($cols as $col) {
                    if (($col->name ?? null) === 'deleted_at') {
                        $tables[] = $table;
                        break;
                    }
                }
            }

            return array_values(array_unique($tables));
        }

        throw new \RuntimeException("SoftDeletePurgeService does not support DB driver: {$driver}");
    }
}
