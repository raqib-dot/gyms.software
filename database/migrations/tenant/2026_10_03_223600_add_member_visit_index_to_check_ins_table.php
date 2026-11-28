<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The Members list's per-member visit index, in a gym's own database. The same
 * index as the shared schema's 2026_10_03_223500 migration: tenant databases
 * are migrated from this directory alone.
 *
 * A secondary index only, so MySQL builds it in place and check-ins carry on
 * while it does.
 */
return new class extends Migration
{
    private const INDEX = 'check_ins_user_gym_valid_checked_in_index';

    public function up(): void
    {
        if (! Schema::hasTable('check_ins') || Schema::hasIndex('check_ins', self::INDEX)) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->index(['user_id', 'gym_id', 'is_valid', 'checked_in_at'], self::INDEX);
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('check_ins') || ! Schema::hasIndex('check_ins', self::INDEX)) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->dropIndex(self::INDEX);
        });
    }
};
