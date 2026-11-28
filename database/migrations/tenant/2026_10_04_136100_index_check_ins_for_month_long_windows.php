<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The two check-in indexes for month-long windows, in a gym's own database.
 * The same indexes as the shared schema's 2026_10_04_136000 migration: tenant
 * databases are migrated from this directory alone.
 *
 * Secondary indexes only, so MySQL builds them in place and check-ins carry
 * on while it does.
 */
return new class extends Migration
{
    private const INDEXES = [
        'check_ins_gym_status_checked_in_index' => ['gym_id', 'status', 'checked_in_at'],
        'check_ins_gym_location_checked_in_index' => ['gym_id', 'location', 'checked_in_at'],
    ];

    public function up(): void
    {
        if (! Schema::hasTable('check_ins')) {
            return;
        }

        foreach (self::INDEXES as $name => $columns) {
            if (Schema::hasIndex('check_ins', $name) || ! Schema::hasColumns('check_ins', $columns)) {
                continue;
            }

            Schema::table('check_ins', function (Blueprint $table) use ($name, $columns): void {
                $table->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        if (! Schema::hasTable('check_ins')) {
            return;
        }

        foreach (array_keys(self::INDEXES) as $name) {
            if (! Schema::hasIndex('check_ins', $name)) {
                continue;
            }

            Schema::table('check_ins', function (Blueprint $table) use ($name): void {
                $table->dropIndex($name);
            });
        }
    }
};
