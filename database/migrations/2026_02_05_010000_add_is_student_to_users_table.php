<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'is_student')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->boolean('is_student')->default(false)->after('gender');
            $table->index(['gym_id', 'is_student']);
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('users', 'is_student')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            $table->dropIndex(['gym_id', 'is_student']);
            $table->dropColumn('is_student');
        });
    }
};
