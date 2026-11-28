<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index on when a visit was signed out, in a gym's own database. The same
 * index as the shared schema's 2026_10_03_223100 migration: tenant databases
 * are migrated from this directory alone.
 *
 * Adding a secondary index does not rebuild the table or block writes.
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
