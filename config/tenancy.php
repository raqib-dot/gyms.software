<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Tenancy Mode
    |--------------------------------------------------------------------------
    |
    | - single_db: all tenant data lives in the main DB and is scoped by gym_id
    | - multi_db:  tenant-scoped models route to a per-gym/per-network MySQL schema
    |
    */

    'mode' => env('TENANCY_MODE', 'single_db'),

    /*
    |--------------------------------------------------------------------------
    | Tenant Connection Name
    |--------------------------------------------------------------------------
    */

    'tenant_connection' => env('TENANT_CONNECTION', 'tenant'),

    /*
    |--------------------------------------------------------------------------
    | Migration Source Cleanup
    |--------------------------------------------------------------------------
    |
    | When enabled, a successful tenant migration will automatically purge
    | the source data after the import is confirmed on the target node.
    |
    | This applies to all tenancy modes:
    | - single_db: deletes gym-scoped rows, users, and photos from the source.
    | - multi_db:  drops the old tenant database and deletes users from the source.
    | - admin (local) source: deletes all local gym data, users, and photo files.
    |
    | When disabled, source data is left intact and can be cleaned up later
    | via `php artisan tenant:purge-source-copy {migration_id} --force`.
    |
    */

    'purge_source_after_migration' => env('TENANT_MIGRATION_PURGE_SOURCE', false),
];
