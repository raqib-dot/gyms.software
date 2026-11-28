<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('member_billing_profiles', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('gym_id');
            $table->unsignedBigInteger('user_id');
            $table->string('provider');
            $table->string('payment_mode')->default('direct_debit');
            $table->string('provider_customer_id')->nullable();
            $table->string('provider_mandate_id')->nullable();
            $table->string('provider_subscription_id')->nullable();
            $table->string('mandate_status')->nullable();
            $table->string('subscription_status')->nullable();
            $table->date('next_billing_date')->nullable();
            $table->timestamp('last_successful_payment_at')->nullable();
            $table->timestamp('last_failed_payment_at')->nullable();
            $table->boolean('action_required')->default(false);
            $table->text('action_reason')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->unique(['gym_id', 'user_id', 'provider']);
            $table->index(['gym_id', 'provider']);
            $table->index(['provider', 'mandate_status']);
            $table->index(['provider', 'subscription_status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('member_billing_profiles');
    }
};
