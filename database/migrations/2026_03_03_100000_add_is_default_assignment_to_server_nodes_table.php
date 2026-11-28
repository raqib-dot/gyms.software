<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            $table->boolean('is_default_assignment')
                ->default(false)
                ->after('is_admin_node');

            $table->index('is_default_assignment');
        });
    }

    public function down(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            $table->dropIndex(['is_default_assignment']);
            $table->dropColumn('is_default_assignment');
        });
    }
};
