<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->foreignId('pending_server_node_id')
                ->nullable()
                ->after('server_node_id')
                ->constrained('server_nodes')
                ->nullOnDelete();

            $table->index('pending_server_node_id');
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropIndex(['pending_server_node_id']);
            $table->dropConstrainedForeignId('pending_server_node_id');
        });
    }
};
