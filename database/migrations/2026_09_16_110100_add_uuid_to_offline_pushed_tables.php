<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Give the last three offline tables something to be recognised by.
 *
 * Nearly every table in this app already carries a unique uuid, and offline
 * mode leans on it entirely: ids are local to whichever side issued them, so
 * uuid is the only thing that means the same row on a gym's PC and on its
 * cloud node.
 *
 * These three missed out. A hub can write all of them — every check-in is
 * photographed, day passes get used, the turnstile fires — but without a uuid
 * there is nothing to match on, so the rows would be skipped on arrival and a
 * gym that spent a day offline would find its check-in photos never turned up.
 *
 * Existing rows are backfilled so the unique index can go on. Nullable,
 * because rows written by code that does not set one are still perfectly
 * valid; they simply do not travel.
 */
return new class extends Migration
{
    private const TABLES = ['webcam_captures', 'pass_usages', 'turnstile_events'];

    public function up(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || Schema::hasColumn($table, 'uuid')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint): void {
                $blueprint->uuid('uuid')->nullable()->after('id');
            });

            $this->backfill($table);

            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->unique('uuid', $table.'_uuid_unq');
            });
        }
    }

    /**
     * One uuid per existing row.
     *
     * In chunks, because these are the busiest tables a long-running gym has —
     * one row per visit, per photo, per door pulse — and a single UPDATE over
     * years of them would hold a lock for the length of the deploy.
     */
    private function backfill(string $table): void
    {
        DB::table($table)
            ->select('id')
            ->whereNull('uuid')
            ->orderBy('id')
            ->chunk(1000, function ($rows) use ($table): void {
                foreach ($rows as $row) {
                    DB::table($table)
                        ->where('id', $row->id)
                        ->update(['uuid' => (string) Str::uuid()]);
                }
            });
    }

    public function down(): void
    {
        foreach (self::TABLES as $table) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'uuid')) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($table): void {
                $blueprint->dropUnique($table.'_uuid_unq');
                $blueprint->dropColumn('uuid');
            });
        }
    }
};
