<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('gym_payment_connections', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('gym_id');
            $table->string('provider');
            $table->string('environment')->default('sandbox');
            $table->string('status')->default('disconnected');
            $table->string('provider_account_id')->nullable();
            $table->string('provider_organisation_id')->nullable();
            $table->string('provider_creditor_id')->nullable();
            $table->text('access_token')->nullable();
            $table->text('refresh_token')->nullable();
            $table->timestamp('token_expires_at')->nullable();
            $table->timestamp('connected_at')->nullable();
            $table->timestamp('last_verified_at')->nullable();
            $table->timestamp('last_sync_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['gym_id', 'provider']);
            $table->index(['provider', 'status']);
            $table->index('gym_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_payment_connections');
    }
};
