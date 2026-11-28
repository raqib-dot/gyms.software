<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            if (!Schema::hasColumn('membership_plans', 'allows_linked_gym_access')) {
                $table->boolean('allows_linked_gym_access')
                    ->default(false)
                    ->after('auto_renew');
            }
        });
    }

    public function down(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            if (Schema::hasColumn('membership_plans', 'allows_linked_gym_access')) {
                $table->dropColumn('allows_linked_gym_access');
            }
        });
    }
};
