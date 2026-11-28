<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Packages and add-ons are billed in USD to American gyms, GBP to British
     * gyms and EUR to European gyms. The existing price/currency/stripe_price_id
     * columns stay the base (GBP) price; `prices` carries the other currencies:
     *
     *   gym_packages.prices   {"USD": {"price": "149.00", "stripe_price_id": "price_…"}, "EUR": {…}}
     *   package_addons.prices {"USD": {"unit_amount_minor": 2900, "stripe_price_id": "price_…"}, "EUR": {…}}
     */
    public function up(): void
    {
        if (Schema::hasTable('gym_packages') && ! Schema::hasColumn('gym_packages', 'prices')) {
            Schema::table('gym_packages', function (Blueprint $table): void {
                $table->json('prices')->nullable()->after('stripe_price_id');
            });
        }

        if (Schema::hasTable('package_addons') && ! Schema::hasColumn('package_addons', 'prices')) {
            Schema::table('package_addons', function (Blueprint $table): void {
                $table->json('prices')->nullable()->after('price_suffix');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('gym_packages') && Schema::hasColumn('gym_packages', 'prices')) {
            Schema::table('gym_packages', function (Blueprint $table): void {
                $table->dropColumn('prices');
            });
        }

        if (Schema::hasTable('package_addons') && Schema::hasColumn('package_addons', 'prices')) {
            Schema::table('package_addons', function (Blueprint $table): void {
                $table->dropColumn('prices');
            });
        }
    }
};
