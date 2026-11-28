<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            if (!Schema::hasColumn('membership_plans', 'linked_gym_access_gym_ids')) {
                $table->json('linked_gym_access_gym_ids')->nullable()->after('allows_linked_gym_access');
            }
        });
    }

    public function down(): void
    {
        Schema::table('membership_plans', function (Blueprint $table) {
            if (Schema::hasColumn('membership_plans', 'linked_gym_access_gym_ids')) {
                $table->dropColumn('linked_gym_access_gym_ids');
            }
        });
    }
};
