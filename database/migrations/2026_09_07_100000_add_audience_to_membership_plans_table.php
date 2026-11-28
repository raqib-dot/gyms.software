<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Who a membership plan is for.
 *
 * A gym that charges women and men differently sells two plans instead of
 * one, and each plan says who it is for. Plans left as "anyone" behave
 * exactly as they did before, so a gym that does not split its prices sees
 * no change until it sets the field.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('membership_plans')) {
            return;
        }

        Schema::table('membership_plans', function (Blueprint $table): void {
            if (! Schema::hasColumn('membership_plans', 'audience')) {
                $table->string('audience', 20)->default('anyone')->after('is_visible');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('membership_plans') || ! Schema::hasColumn('membership_plans', 'audience')) {
            return;
        }

        Schema::table('membership_plans', function (Blueprint $table): void {
            $table->dropColumn('audience');
        });
    }
};
