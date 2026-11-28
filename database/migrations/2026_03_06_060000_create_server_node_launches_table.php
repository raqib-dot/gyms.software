<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('server_node_launches', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->foreignId('server_node_id')
                ->nullable()
                ->constrained('server_nodes')
                ->nullOnDelete();
            $table->foreignId('requested_by_user_id')
                ->nullable()
                ->constrained('users')
                ->nullOnDelete();

            $table->string('status', 32)->default('pending')->index();
            $table->string('current_step', 120)->nullable()->index();
            $table->unsignedTinyInteger('progress_percent')->default(0);
            $table->string('message', 500)->nullable();

            $table->json('request_payload')->nullable();
            $table->json('state_payload')->nullable();
            $table->text('error_message')->nullable();
            $table->json('error_context')->nullable();

            $table->string('vultr_account_id', 120)->nullable()->index();
            $table->string('vultr_instance_id', 120)->nullable()->index();
            $table->string('vultr_instance_ip', 120)->nullable();

            $table->unsignedBigInteger('runcloud_server_id')->nullable()->index();
            $table->unsignedBigInteger('runcloud_system_user_id')->nullable()->index();
            $table->unsignedBigInteger('runcloud_database_id')->nullable()->index();
            $table->unsignedBigInteger('runcloud_database_user_id')->nullable()->index();
            $table->unsignedBigInteger('runcloud_webapp_id')->nullable()->index();
            $table->unsignedBigInteger('runcloud_git_id')->nullable()->index();

            $table->unsignedBigInteger('github_deploy_key_id')->nullable()->index();
            $table->string('cloudflare_hostname_id', 120)->nullable()->index();

            $table->timestamp('started_at')->nullable();
            $table->timestamp('finished_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('server_node_launches');
    }
};

