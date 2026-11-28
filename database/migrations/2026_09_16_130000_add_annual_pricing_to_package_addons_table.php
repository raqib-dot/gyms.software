<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Yearly add-on pricing: a catalogue row can now carry an annual variant of
 * its price (total per year, billed annually) alongside the monthly one, so
 * gyms on yearly plans can carry yearly add-on subscription items. Stripe
 * requires every item on a subscription to share the same interval, which is
 * why add-ons were previously monthly-only.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        Schema::table('package_addons', function (Blueprint $table): void {
            if (! Schema::hasColumn('package_addons', 'annual_unit_amount_pence')) {
                // Minor units (pence/cents); null means "no annual price".
                $table->unsignedInteger('annual_unit_amount_pence')->nullable()->after('unit_amount_pence');
            }

            if (! Schema::hasColumn('package_addons', 'annual_stripe_price_id')) {
                $table->string('annual_stripe_price_id')->nullable()->after('stripe_price_id');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('package_addons')) {
            return;
        }

        Schema::table('package_addons', function (Blueprint $table): void {
            if (Schema::hasColumn('package_addons', 'annual_stripe_price_id')) {
                $table->dropColumn('annual_stripe_price_id');
            }

            if (Schema::hasColumn('package_addons', 'annual_unit_amount_pence')) {
                $table->dropColumn('annual_unit_amount_pence');
            }
        });
    }
};
