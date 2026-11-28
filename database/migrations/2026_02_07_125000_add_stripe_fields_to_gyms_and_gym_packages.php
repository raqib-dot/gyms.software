<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // Add Stripe price ID to gym packages for subscription products
        Schema::table('gym_packages', function (Blueprint $table) {
            $table->string('stripe_price_id')->nullable()->after('billing_period');
        });

        // Add Stripe customer/subscription tracking to gyms
        Schema::table('gyms', function (Blueprint $table) {
            $table->string('stripe_customer_id')->nullable()->after('subscription_ends_at');
            $table->string('stripe_subscription_id')->nullable()->after('stripe_customer_id');
        });
    }

    public function down(): void
    {
        Schema::table('gym_packages', function (Blueprint $table) {
            $table->dropColumn('stripe_price_id');
        });

        Schema::table('gyms', function (Blueprint $table) {
            $table->dropColumn(['stripe_customer_id', 'stripe_subscription_id']);
        });
    }
};
