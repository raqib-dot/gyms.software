<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * An index for the Members list's per-member visit lookups.
 *
 * The list sorts by each member's last valid visit by default, and by their
 * 30-day visit count on request, so both are worked out for every member of
 * the gym before the first 20 can be shown. They filter on user_id, gym_id and
 * is_valid, and the only index that fitted was (user_id, checked_in_at): every
 * check-in a member ever made was fetched to test the other two columns. With
 * all four columns in one index the last visit is a single index read and the
 * count never touches the table.
 *
 * A secondary index only, so MySQL builds it in place and check-ins carry on
 * while it does. Gyms on their own database get it from the tenant copy
 * (223600).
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
