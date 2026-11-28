<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The same column on a gym running its own database.
 *
 * Tenant databases are migrated from this directory alone, so the copy under
 * database/migrations never reaches them. End of day writes this column on
 * every visit it closes, and a gym without it would fail on the write.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('check_ins')) {
            return;
        }

        if (Schema::hasColumn('check_ins', 'checkout_source')) {
            return;
        }

        Schema::table('check_ins', function (Blueprint $table): void {
            $table->string('checkout_source', 32)->nullable()->after('duration_minutes');
        });
    }

    public function down(): void
    {
        // Dropping it would lose which departures the member never made.
    }
};
