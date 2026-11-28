<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('sms_destination_rates')) {
            Schema::create('sms_destination_rates', function (Blueprint $table): void {
                $table->id();
                $table->char('iso_code', 2)->unique();
                $table->string('country_name');
                $table->unsignedInteger('rate_pence_per_segment');
                $table->decimal('source_price_gbp', 10, 6);
                $table->boolean('is_active')->default(true);
                $table->timestamp('imported_at')->nullable();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('sms_number_charge_configs')) {
            Schema::create('sms_number_charge_configs', function (Blueprint $table): void {
                $table->id();
                $table->char('country_iso', 2);
                $table->enum('number_type', ['local', 'mobile', 'toll_free']);
                $table->unsignedInteger('monthly_charge_pence');
                $table->string('stripe_price_id')->nullable();
                $table->boolean('is_visible')->default(true);
                $table->timestamps();

                $table->unique(['country_iso', 'number_type'], 'sms_number_charge_country_type_unique');
                $table->index(['is_visible', 'country_iso'], 'sms_number_charge_visible_country_idx');
            });
        }

        if (!Schema::hasTable('sms_topup_products')) {
            Schema::create('sms_topup_products', function (Blueprint $table): void {
                $table->id();
                $table->string('name');
                $table->unsignedInteger('credit_amount_pence');
                $table->unsignedInteger('price_pence');
                $table->string('stripe_price_id')->nullable();
                $table->boolean('is_active')->default(true);
                $table->unsignedSmallInteger('display_order')->default(0);
                $table->timestamps();

                $table->index(['is_active', 'display_order'], 'sms_topup_products_active_order_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_topup_products');
        Schema::dropIfExists('sms_number_charge_configs');
        Schema::dropIfExists('sms_destination_rates');
    }
};
