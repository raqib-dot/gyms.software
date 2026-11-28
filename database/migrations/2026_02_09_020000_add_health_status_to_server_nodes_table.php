<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            $table->string('health_status')->default('healthy')->after('status'); // healthy, degraded, unreachable, draining
            $table->index('health_status');
        });
    }

    public function down(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            $table->dropIndex(['health_status']);
            $table->dropColumn('health_status');
        });
    }
};
