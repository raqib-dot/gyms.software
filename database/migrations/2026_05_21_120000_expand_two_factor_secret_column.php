<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'two_factor_secret')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `users` MODIFY `two_factor_secret` TEXT NULL');

            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->text('two_factor_secret')->nullable()->change();
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('users') || ! Schema::hasColumn('users', 'two_factor_secret')) {
            return;
        }

        if (Schema::getConnection()->getDriverName() === 'mysql') {
            DB::statement('ALTER TABLE `users` MODIFY `two_factor_secret` VARCHAR(100) NULL');

            return;
        }

        Schema::table('users', function (Blueprint $table): void {
            $table->string('two_factor_secret', 100)->nullable()->change();
        });
    }
};
