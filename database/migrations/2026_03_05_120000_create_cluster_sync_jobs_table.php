<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('cluster_sync_jobs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('direction', 64)->index(); // admin_to_client | client_to_admin
            $table->string('event_type', 128)->index(); // user_upsert | user_delete | etc
            $table->string('status', 32)->default('pending')->index(); // pending | retrying | delivered | failed
            $table->string('target_kind', 32)->default('node')->index(); // node | admin
            $table->uuid('source_node_uuid')->nullable()->index();
            $table->uuid('target_node_uuid')->nullable()->index();
            $table->string('target_url')->nullable();
            $table->string('method', 16)->default('POST');
            $table->string('endpoint', 255);
            $table->json('payload');
            $table->unsignedInteger('attempts')->default(0);
            $table->unsignedInteger('max_attempts')->default(25);
            $table->timestamp('next_attempt_at')->nullable()->index();
            $table->timestamp('last_attempt_at')->nullable();
            $table->unsignedSmallInteger('last_http_status')->nullable();
            $table->text('last_error')->nullable();
            $table->timestamp('delivered_at')->nullable();
            $table->timestamps();

            $table->index(['status', 'next_attempt_at']);
            $table->index(['direction', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('cluster_sync_jobs');
    }
};

