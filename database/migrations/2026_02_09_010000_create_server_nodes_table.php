<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_nodes', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('name');
            $table->string('url');                         // Base URL of the node (e.g. https://eu1.gyms.software)
            $table->string('region')->nullable();           // e.g. "eu-west", "us-east"
            $table->string('api_token_hash');               // bcrypt hash of the node's API token
            $table->boolean('is_admin_node')->default(false);
            $table->string('status')->default('active');    // active, maintenance, offline
            $table->unsignedInteger('max_tenants')->nullable(); // null = unlimited
            $table->timestamp('last_heartbeat_at')->nullable();
            $table->json('stats')->nullable();              // { cpu, memory, disk, tenant_count, uptime, error_count }
            $table->text('notes')->nullable();
            $table->timestamps();

            $table->index('status');
            $table->index('region');
            $table->index('is_admin_node');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_nodes');
    }
};
