<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Two indexes for check-in queries that cover a month or more.
 *
 * Reports counts a gym's successful check-ins over the chosen range four
 * times per load, and the check-in history page lists the locations used in
 * the last 90 days. For windows that long MySQL passed over
 * (gym_id, checked_in_at), because every match also meant a trip to the row,
 * and read every check-in the gym has ever had through the gym_id index
 * instead. A gym with 900,000 check-ins waited about two seconds per query.
 *
 * (gym_id, status, checked_in_at) holds everything the Reports counts filter
 * and group on, so they are answered from the index without touching a row.
 * (gym_id, location, checked_in_at) lets the history page ask for each
 * location's latest check-in, which is a handful of index reads however much
 * history there is.
 *
 * Secondary indexes only, so MySQL builds them in place and check-ins carry
 * on while it does. Gyms on their own database get them from the tenant copy
 * (136100).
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
