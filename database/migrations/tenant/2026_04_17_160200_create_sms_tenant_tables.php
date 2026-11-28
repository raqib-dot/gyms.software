<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('gym_sms_addons')) {
            Schema::create('gym_sms_addons', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_id')->unique();
                $table->enum('status', ['inactive', 'active', 'suspended'])->default('inactive');
                $table->enum('provisioning_status', ['none', 'stripe_paid_twilio_pending', 'complete', 'failed'])->default('none');
                $table->string('twilio_phone_number')->nullable();
                $table->string('twilio_phone_number_sid')->nullable();
                $table->string('twilio_messaging_service_sid')->nullable();
                $table->char('number_country_iso', 2)->nullable();
                $table->enum('number_type', ['local', 'mobile', 'toll_free'])->nullable();
                $table->string('stripe_subscription_item_id')->nullable();
                $table->unsignedInteger('monthly_charge_amount_pence')->nullable();
                $table->unsignedInteger('credit_balance_pence')->default(0);
                $table->timestamps();

                $table->index(['status', 'provisioning_status'], 'tenant_sms_addons_status_provisioning_idx');
                $table->index(['number_country_iso', 'number_type'], 'tenant_sms_addons_country_type_idx');
            });
        }

        if (!Schema::hasTable('sms_credit_ledger')) {
            Schema::create('sms_credit_ledger', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_sms_addon_id');
                $table->enum('type', ['topup', 'deduction', 'admin_adjustment']);
                $table->integer('amount_pence');
                $table->unsignedInteger('balance_after_pence');
                $table->string('description');
                $table->string('reference')->nullable();
                $table->unsignedBigInteger('performed_by_user_id')->nullable();
                $table->timestamps();

                $table->foreign('gym_sms_addon_id', 'tenant_sms_credit_ledger_addon_fk')
                    ->references('id')
                    ->on('gym_sms_addons')
                    ->cascadeOnDelete();

                $table->index(['gym_sms_addon_id', 'type'], 'tenant_sms_credit_ledger_addon_type_idx');
                $table->index(['reference'], 'tenant_sms_credit_ledger_reference_idx');
            });
        }

        if (!Schema::hasTable('sms_messages')) {
            Schema::create('sms_messages', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_sms_addon_id');
                $table->unsignedBigInteger('member_user_id');
                $table->enum('direction', ['outbound', 'inbound']);
                $table->text('body');
                $table->string('from_number');
                $table->string('to_number');
                $table->string('twilio_message_sid')->nullable();
                $table->string('twilio_status')->nullable();
                $table->char('country_iso', 2)->nullable();
                $table->unsignedInteger('rate_pence_per_segment')->nullable();
                $table->unsignedSmallInteger('segments')->default(1);
                $table->unsignedInteger('amount_deducted_pence')->default(0);
                $table->timestamps();

                $table->foreign('gym_sms_addon_id', 'tenant_sms_messages_addon_fk')
                    ->references('id')
                    ->on('gym_sms_addons')
                    ->cascadeOnDelete();

                $table->index(['gym_sms_addon_id', 'member_user_id'], 'tenant_sms_messages_addon_member_idx');
                $table->index(['twilio_message_sid'], 'tenant_sms_messages_twilio_sid_idx');
                $table->index(['direction', 'created_at'], 'tenant_sms_messages_direction_created_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('sms_messages');
        Schema::dropIfExists('sms_credit_ledger');
        Schema::dropIfExists('gym_sms_addons');
    }
};
