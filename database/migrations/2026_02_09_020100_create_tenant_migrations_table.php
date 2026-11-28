<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tenant_migrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained('gyms')->cascadeOnDelete();
            $table->foreignId('from_node_id')->nullable()->constrained('server_nodes')->nullOnDelete();
            $table->foreignId('to_node_id')->constrained('server_nodes')->cascadeOnDelete();
            $table->string('status')->default('pending'); // pending, exporting, importing, updating_dns, completed, failed
            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->text('error_message')->nullable();
            $table->json('metadata')->nullable(); // size estimate, pre-flight results, etc.
            $table->timestamps();

            $table->index('status');
            $table->index(['gym_id', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('tenant_migrations');
    }
};
