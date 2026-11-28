<?php

namespace App\Models\Concerns;

use Illuminate\Support\Facades\Schema;

trait ResolvesTenantStorageConnection
{
    protected static ?string $resolvedStorageConnection = null;

    public function getConnectionName()
    {
        if (app()->has('tenant_connection_name')) {
            $tenantConnection = app('tenant_connection_name');
            if (is_string($tenantConnection) && trim($tenantConnection) !== '') {
                return $tenantConnection;
            }
        }

        $connection = parent::getConnectionName();
        if (is_string($connection) && trim($connection) !== '') {
            return $connection;
        }

        return static::resolveStorageConnectionName();
    }

    protected static function resolveStorageConnectionName(): string
    {
        if (is_string(static::$resolvedStorageConnection) && static::$resolvedStorageConnection !== '') {
            return static::$resolvedStorageConnection;
        }

        $instance = new static();
        $configuredConnections = (array) config('database.connections', []);
        $candidates = [];

        $defaultConnection = trim((string) config('database.default', ''));
        if ($defaultConnection !== '') {
            $candidates[] = $defaultConnection;
        }

        $tenantConnection = trim((string) config('tenancy.tenant_connection', 'tenant'));
        if ($tenantConnection !== '') {
            $candidates[] = $tenantConnection;
        }

        if (array_key_exists('mysql', $configuredConnections)) {
            $candidates[] = 'mysql';
        }

        foreach (array_values(array_unique($candidates)) as $candidate) {
            try {
                if (Schema::connection($candidate)->hasTable($instance->getTable())) {
                    static::$resolvedStorageConnection = $candidate;

                    return $candidate;
                }
            } catch (\Throwable) {
                // Try the next configured connection.
            }
        }

        static::$resolvedStorageConnection = $candidates[0] ?? (string) config('database.default', 'mysql');

        return static::$resolvedStorageConnection;
    }
}
