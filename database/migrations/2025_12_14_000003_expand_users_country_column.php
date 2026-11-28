<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasColumn('users', 'country')) {
            // Avoid requiring doctrine/dbal by issuing raw SQL.
            DB::statement('ALTER TABLE `users` MODIFY `country` VARCHAR(100) NULL');
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('users', 'country')) {
            // Best-effort revert (may truncate existing values).
            DB::statement('ALTER TABLE `users` MODIFY `country` VARCHAR(2) NULL');
        }
    }
};
