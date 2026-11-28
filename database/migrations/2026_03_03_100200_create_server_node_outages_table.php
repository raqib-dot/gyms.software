<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_node_outages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('server_node_id')
                ->nullable()
                ->constrained('server_nodes')
                ->nullOnDelete();
            $table->timestamp('started_at');
            $table->timestamp('last_alert_sent_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->boolean('active')->default(true);
            $table->json('context')->nullable();
            $table->timestamps();

            $table->index(['server_node_id', 'active']);
            $table->index('active');
            $table->index('started_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_node_outages');
    }
};
