<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('tenant_migrations', function (Blueprint $table) {
            $table->json('migration_log')->nullable()->after('metadata');
        });
    }

    public function down(): void
    {
        Schema::table('tenant_migrations', function (Blueprint $table) {
            $table->dropColumn('migration_log');
        });
    }
};
