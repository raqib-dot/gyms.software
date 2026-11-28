<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Packages sold monthly can also carry an annual price with its own Stripe
     * price, so the plan picker's Monthly/Yearly switch charges the amount the
     * admin configured instead of only ever selling the base billing period.
     * Per-currency annual amounts live inside the existing `prices` JSON.
     */
    public function up(): void
    {
        Schema::table('gym_packages', function (Blueprint $table): void {
            $table->decimal('annual_price', 10, 2)->nullable()->after('stripe_price_id');
            $table->string('annual_stripe_price_id')->nullable()->after('annual_price');
        });
    }

    public function down(): void
    {
        Schema::table('gym_packages', function (Blueprint $table): void {
            $table->dropColumn(['annual_price', 'annual_stripe_price_id']);
        });
    }
};
