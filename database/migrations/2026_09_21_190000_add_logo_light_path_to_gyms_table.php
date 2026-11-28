<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Give a gym a second logo for dark backgrounds.
 *
 * `logo_path` stays the gym's main logo — dark ink, shown on light
 * backgrounds, which is most of the app. `logo_light_path` is a light
 * version for dark backgrounds such as the Strength website header. It is
 * optional: a gym without one keeps showing its main logo everywhere, which
 * is what every gym did before this column existed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('gyms') || Schema::hasColumn('gyms', 'logo_light_path')) {
            return;
        }

        Schema::table('gyms', function (Blueprint $table): void {
            $table->string('logo_light_path')->nullable()->after('logo_path');
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('gyms') || ! Schema::hasColumn('gyms', 'logo_light_path')) {
            return;
        }

        Schema::table('gyms', function (Blueprint $table): void {
            $table->dropColumn('logo_light_path');
        });
    }
};
