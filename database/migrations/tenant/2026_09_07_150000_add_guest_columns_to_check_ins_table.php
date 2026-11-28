<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Bring a gym's own database up to the shared check_ins schema.
 *
 * Tenant databases are migrated from this directory alone, so a column added
 * under database/migrations never reaches them. guest_category was added there
 * and the kiosk started writing it, which broke visitor sign-in on every gym
 * running its own database. The other two guest columns are in the same
 * position — present in the shared schema, absent from the tenant one — so
 * they are repaired here too.
 *
 * Every column is guarded: these databases were not all built the same way,
 * and some already carry one or more of them.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('check_ins')) {
            return;
        }

        if (! Schema::hasColumn('check_ins', 'guest_company')) {
            Schema::table('check_ins', function (Blueprint $table): void {
                $table->string('guest_company')->nullable()->after('guest_phone');
            });
        }

        if (! Schema::hasColumn('check_ins', 'guest_category')) {
            Schema::table('check_ins', function (Blueprint $table): void {
                $table->string('guest_category', 20)->nullable()->after('guest_company');
            });
        }

        if (! Schema::hasColumn('check_ins', 'guest_reason_for_visit')) {
            Schema::table('check_ins', function (Blueprint $table): void {
                $table->string('guest_reason_for_visit', 100)->nullable()->after('guest_category');
            });
        }
    }

    public function down(): void
    {
        // Dropping these would take the visitor's own record with them.
    }
};
