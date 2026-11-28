<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which member brought a guest, in a gym's own database. The same column as
 * the shared schema's 2026_09_27_183500 migration: tenant databases are
 * migrated from this directory alone. Until it runs, the kiosk signs guests
 * in without it and skips the per-member guest limit
 * (CheckIn::supportsHostMember()).
 *
 * Appended to the end of the table rather than placed after is_guest, so
 * MySQL can add it in place instead of rebuilding a large check_ins table.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('check_ins') || Schema::hasColumn('check_ins', 'host_member_id')) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->unsignedBigInteger('host_member_id')->nullable();
            $table->index(['gym_id', 'host_member_id', 'checked_in_at'], 'check_ins_gym_host_checked_in_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('check_ins') || ! Schema::hasColumn('check_ins', 'host_member_id')) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex('check_ins_gym_host_checked_in_index');
            $table->dropColumn('host_member_id');
        });
    }
};
