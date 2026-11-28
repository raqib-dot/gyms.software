<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index on when a visit was signed out.
 *
 * The monitoring station and the dashboard ask for today's sign-outs every
 * 15 seconds. Nothing indexed checked_out_at, so each poll read every
 * check-in the gym has ever had and sorted them.
 *
 * Adding a secondary index does not rebuild the table or block writes.
 * Gyms on their own database get it from the tenant copy (223200).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('check_ins') || Schema::hasIndex('check_ins', 'check_ins_gym_checked_out_index')) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->index(['gym_id', 'checked_out_at'], 'check_ins_gym_checked_out_index');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('check_ins') || ! Schema::hasIndex('check_ins', 'check_ins_gym_checked_out_index')) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex('check_ins_gym_checked_out_index');
        });
    }
};
