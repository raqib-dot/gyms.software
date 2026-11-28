<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('login_attempts', 'context')) {
            Schema::table('login_attempts', function (Blueprint $table) {
                $table->json('context')->nullable()->after('blocked_until');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('login_attempts', 'context')) {
            Schema::table('login_attempts', function (Blueprint $table) {
                $table->dropColumn('context');
            });
        }
    }
};
