<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('billing_intents', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id')->nullable();
            $table->unsignedBigInteger('membership_id')->nullable();
            $table->unsignedBigInteger('membership_plan_id')->nullable();
            $table->string('provider');
            $table->string('flow_type');
            $table->string('status')->default('pending');
            $table->decimal('amount', 10, 2)->default(0);
            $table->string('currency', 3)->default('GBP');
            $table->string('provider_billing_request_id')->nullable();
            $table->string('provider_flow_id')->nullable();
            $table->string('return_host')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['gym_id', 'provider', 'status']);
            $table->index(['provider', 'flow_type']);
            $table->index('membership_id');
            $table->index('membership_plan_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('billing_intents');
    }
};
