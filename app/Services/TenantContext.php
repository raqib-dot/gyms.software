<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\GymNetwork;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class TenantContext
{
    /**
     * Whether each connection's server accepts each zone name for its
     * session (it needs MySQL's zone tables loaded). Unknown until first
     * asked. Kept per zone: older zone tables lack newer names (Europe/Kyiv),
     * and one refused name must not send every later gym in the same run
     * (the nightly billing loop) back to fixed offsets.
     *
     * @var array<string, bool> "connection|zone" => accepted
     */
    private static array $namedZoneSupport = [];

    /**
     * Boot tenant context for a given gym id.
     *
     * This sets:
     * - app('current_gym') to the active gym id
     * - app('tenant_gym_ids') to the dataset scope gym ids (one gym unless share_dataset=true)
     * - database.connections.tenant.database to the correct MySQL schema name
     */
    public static function setCurrentGym(int $gymId): void
    {
        if (! app()->has('base_app_timezone')) {
            app()->instance('base_app_timezone', (string) config('app.timezone', 'UTC'));
        }

        $gym = Gym::query()->findOrFail($gymId);

        $network = $gym->gymNetwork;
        $networkGymIds = $network
            ? $network->gyms()->pluck('id')->all()
            : [$gym->id];

        $tenantGymIds = ($network && $network->share_dataset)
            ? $networkGymIds
            : [$gym->id];

        $tenantDatabase = self::resolveTenantDatabase($gym, $network);

        app()->instance('current_gym', $gym->id);
        app()->instance('tenant_gym_ids', $tenantGymIds);
        app()->instance('linked_gym_ids', array_values(array_unique($networkGymIds)));

        // Only route models to the tenant connection when tenancy mode is enabled.
        // This avoids breaking environments where tenant schemas aren't provisioned yet.
        if (config('tenancy.mode') === 'multi_db' && $tenantDatabase !== null) {
            $tenantConnection = (string) config('tenancy.tenant_connection', 'tenant');
            self::configureTenantConnectionDatabase($tenantConnection, $tenantDatabase);
            app()->instance('tenant_connection_name', $tenantConnection);
        }

        app()->instance('tenant_database', $tenantDatabase);

        // Keep all date/time operations aligned with the active gym.
        self::applyGymTimezone($gym->timezone);
    }

    /**
     * Clear any active tenant context so subsequent work uses the platform/default dataset.
     */
    public static function clearCurrentGym(): void
    {
        $tenantConnection = app()->has('tenant_connection_name')
            ? app('tenant_connection_name')
            : null;

        foreach ([
            'current_gym',
            'tenant_gym_ids',
            'linked_gym_ids',
            'tenant_connection_name',
            'tenant_database',
            'current_gym_model',
        ] as $binding) {
            if (app()->has($binding)) {
                app()->forgetInstance($binding);
            }
        }

        if (is_string($tenantConnection) && $tenantConnection !== '') {
            try {
                DB::disconnect($tenantConnection);
            } catch (\Throwable) {
                // Best effort only; failing to disconnect must not break request flow.
            }
        }

        $baseTimezone = app()->has('base_app_timezone')
            ? (string) app('base_app_timezone')
            : (string) config('app.timezone', 'UTC');

        self::applyGymTimezone($baseTimezone !== '' ? $baseTimezone : 'UTC');
    }

    /**
     * Whether gyms on this node keep their records in databases of their own
     * (TENANCY_MODE=multi_db).
     */
    public static function gymsHaveOwnDatabases(): bool
    {
        return config('tenancy.mode') === 'multi_db';
    }

    /**
     * Do one gym's part of a scheduled run (nightly billing, the resume and
     * dormancy sweeps, the reminder commands).
     *
     * A scheduled run has no request to set the gym. Where gyms have
     * databases of their own, its queries then went to the central database,
     * which holds none of such a gym's memberships, passes or check-ins:
     * nobody was charged, resumed or reminded, and the run logged a quiet
     * night. So there the gym is set for $work and taken off again after it.
     * A gym whose part fails (its database dropped, or out of reach) is
     * logged and left, so the gyms after it are still done.
     *
     * On a single-database node $work runs with no gym set and anything it
     * throws is thrown on, both as before.
     *
     * @param  string  $run  the run's name, for the log
     * @return bool false when the gym was skipped
     */
    public static function runForGym(Gym $gym, string $run, callable $work): bool
    {
        if (! self::gymsHaveOwnDatabases()) {
            $work();

            return true;
        }

        $previousGymId = app()->has('current_gym') && is_numeric(app('current_gym'))
            ? (int) app('current_gym')
            : null;

        try {
            self::setCurrentGym((int) $gym->id);
            $work();

            return true;
        } catch (\Throwable $e) {
            Log::error($run.': could not finish this gym, so the run went on to the next one', [
                'gym_id' => $gym->id,
                'tenant_database' => $gym->tenant_database,
                'error' => $e->getMessage(),
            ]);

            return false;
        } finally {
            $previousGymId !== null
                ? self::setCurrentGym($previousGymId)
                : self::clearCurrentGym();
        }
    }

    /**
     * Returns the list of gyms that the active gym is linked to (including itself).
     */
    public static function linkedGymIds(): array
    {
        if (app()->has('linked_gym_ids')) {
            return Arr::wrap(app('linked_gym_ids'));
        }

        return [];
    }

    /**
     * Returns the gym ids that make up the dataset scope.
     */
    public static function tenantGymIds(): array
    {
        if (app()->has('tenant_gym_ids')) {
            return Arr::wrap(app('tenant_gym_ids'));
        }

        return [];
    }

    /**
     * Apply runtime timezone settings from a gym timezone string.
     *
     * This updates:
     * - PHP default timezone (used by now()/today()/Carbon in app code)
     * - DB session timezone for active SQL connections
     *
     * The two must always move together. Eloquent writes a Carbon as a plain
     * clock time in PHP's zone, and MySQL reads that time for a TIMESTAMP
     * column (next_run_at, checked_in_at, ...) in the session's offset. Any
     * new code that changes one of them must change the other, or stored
     * times shift by the difference. A reconnect resets the session to the
     * config offset, so GymReportSchedule reads the live session zone
     * before it writes next_run_at.
     *
     * The session gets the zone's name where the server has MySQL's zone
     * tables, and today's offset where it does not. Only the name keeps times
     * from the other side of a clock change right, so load the zone tables
     * on every database server (mysql_tzinfo_to_sql).
     */
    public static function applyGymTimezone(?string $timezone): string
    {
        $resolved = self::resolveTimezone($timezone);

        Config::set('app.timezone', $resolved);
        date_default_timezone_set($resolved);
        self::applyDatabaseSessionTimezone($resolved);

        return $resolved;
    }

    /**
     * Resolve gym timezone and apply it by gym id.
     *
     * Useful in pre-auth flows (e.g. login attempts) where tenant scope isn't set yet.
     */
    public static function applyGymTimezoneByGymId(?int $gymId): string
    {
        if (!$gymId) {
            return self::applyGymTimezone(null);
        }

        $timezone = Gym::query()
            ->withoutGlobalScopes()
            ->whereKey($gymId)
            ->value('timezone');

        return self::applyGymTimezone(is_string($timezone) ? $timezone : null);
    }

    private static function resolveTenantDatabase(Gym $gym, ?GymNetwork $network): ?string
    {
        if ($network && $network->share_dataset) {
            if (!empty($network->tenant_database)) {
                return $network->tenant_database;
            }

            // Defensive fallback: ensure share-dataset networks always have a tenant database.
            // (The GymNetwork model should set this automatically on create.)
            return 'net_' . str_replace('-', '', (string) $network->uuid);
        }

        return $gym->tenant_database;
    }

    private static function configureTenantConnectionDatabase(string $connectionName, string $databaseName): void
    {
        Config::set("database.connections.{$connectionName}.database", $databaseName);

        // Purge + reconnect to ensure the connection uses the new schema name.
        DB::purge($connectionName);
        DB::reconnect($connectionName);
    }

    private static function resolveTimezone(?string $timezone): string
    {
        $fallback = 'UTC';

        $candidate = is_string($timezone) ? trim($timezone) : '';
        if ($candidate === '') {
            return $fallback;
        }

        try {
            new \DateTimeZone($candidate);
            return $candidate;
        } catch (\Throwable) {
            return $fallback;
        }
    }

    private static function applyDatabaseSessionTimezone(string $timezone): void
    {
        foreach (self::connectionNamesForTimezoneUpdate() as $connectionName) {
            try {
                $connection = DB::connection($connectionName);
                $driver = $connection->getDriverName();

                if (in_array($driver, ['mysql', 'mariadb'], true)) {
                    // The zone's name when the server knows it, so MySQL
                    // reads each stored time with the offset it had: a July
                    // visit stays at 18:00 BST when the report is run in
                    // winter. A fixed offset is today's, and moved every time
                    // from the other side of a clock change by an hour.
                    if (self::applyNamedMysqlTimezone($connectionName, $timezone)) {
                        continue;
                    }

                    $offset = Carbon::now($timezone)->format('P');
                    $quotedOffset = self::quoteForConnection($connectionName, $offset);
                    if ($quotedOffset !== null) {
                        $connection->statement("SET time_zone = {$quotedOffset}");
                    }
                    continue;
                }

                if ($driver === 'pgsql') {
                    $quotedTimezone = self::quoteForConnection($connectionName, $timezone);
                    if ($quotedTimezone !== null) {
                        $connection->statement("SET TIME ZONE {$quotedTimezone}");
                    }
                }
            } catch (\Throwable) {
                // Best effort only; timezone sync must never break request flow.
            }
        }
    }

    /**
     * Set the session to a named zone, when the server has its zone tables
     * loaded. Without them MySQL refuses the name, and the caller falls back
     * to today's offset as before. The answer is kept per connection and
     * zone, so a server without the tables is asked once per zone, not on
     * every call.
     */
    private static function applyNamedMysqlTimezone(string $connectionName, string $timezone): bool
    {
        // UTC and zones that never change their clocks read the same either
        // way, and the offset needs no zone tables.
        if (!self::zoneChangesClocks($timezone)) {
            return false;
        }

        // When the clocks go back, 01:00 to 02:00 comes twice, and MySQL
        // cannot tell which one a clock time in that hour means: a 24-hour
        // gym's visits in it could be stored an hour out. Today's offset
        // stores the time being written exactly, so it is used for the few
        // hours around the change.
        if (self::clocksGoBackAroundNow($timezone)) {
            return false;
        }

        $memoKey = $connectionName.'|'.$timezone;
        if ((self::$namedZoneSupport[$memoKey] ?? null) === false) {
            return false;
        }

        $quotedTimezone = self::quoteForConnection($connectionName, $timezone);
        if ($quotedTimezone === null) {
            return false;
        }

        try {
            DB::connection($connectionName)->statement("SET time_zone = {$quotedTimezone}");
            self::$namedZoneSupport[$memoKey] = true;

            return true;
        } catch (\Throwable) {
            self::$namedZoneSupport[$memoKey] = false;

            return false;
        }
    }

    private static function clocksGoBackAroundNow(string $timezone): bool
    {
        try {
            $zone = new \DateTimeZone($timezone);
            $now = Carbon::now()->getTimestamp();
            $transitions = $zone->getTransitions($now - 3 * 3600, $now + 3 * 3600);
            if (!is_array($transitions)) {
                return false;
            }

            for ($i = 1, $count = count($transitions); $i < $count; $i++) {
                if ((int) $transitions[$i]['offset'] < (int) $transitions[$i - 1]['offset']) {
                    return true;
                }
            }

            return false;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function zoneChangesClocks(string $timezone): bool
    {
        try {
            $zone = new \DateTimeZone($timezone);
            $now = time();
            $transitions = $zone->getTransitions($now - 400 * 86400, $now + 400 * 86400);

            // The first entry is the state at the start of the range; any
            // more are clock changes inside it.
            return is_array($transitions) && count($transitions) > 1;
        } catch (\Throwable) {
            return false;
        }
    }

    private static function connectionNamesForTimezoneUpdate(): array
    {
        $names = [(string) config('database.default')];

        if (app()->has('tenant_connection_name')) {
            $tenantConnection = app('tenant_connection_name');
            if (is_string($tenantConnection) && $tenantConnection !== '') {
                $names[] = $tenantConnection;
            }
        }

        return array_values(array_unique(array_filter($names, static fn ($name): bool => is_string($name) && $name !== '')));
    }

    private static function quoteForConnection(string $connectionName, string $value): ?string
    {
        try {
            return DB::connection($connectionName)->getPdo()->quote($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
