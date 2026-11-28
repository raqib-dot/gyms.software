<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Which member brought a guest.
 *
 * The kiosk guest sign-in takes the host member and has a per-member daily
 * guest limit, but the host was never saved: the limit counted rows that
 * could not exist and never stopped anybody. The guest's row now carries the
 * host, and the limit counts those.
 *
 * No foreign key: a guest row outlives the member who brought them, and the
 * offline hub copies check_ins without the users they point at.
 *
 * Appended to the end of the table rather than placed after is_guest, so
 * MySQL can add it in place instead of rebuilding a large check_ins table.
 * Gyms on their own database get it from the tenant copy (183600).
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
