<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gym_sms_addons')) {
            Schema::table('gym_sms_addons', function (Blueprint $table): void {
                if (!Schema::hasColumn('gym_sms_addons', 'alpha_sender_id')) {
                    $table->string('alpha_sender_id', 11)->nullable()->after('twilio_messaging_service_sid');
                }

                if (!Schema::hasColumn('gym_sms_addons', 'alpha_sender_status')) {
                    $table->enum('alpha_sender_status', ['not_configured', 'ready', 'pending_review', 'partially_ready', 'blocked'])
                        ->default('not_configured')
                        ->after('alpha_sender_id');
                }

                if (!Schema::hasColumn('gym_sms_addons', 'twilio_alpha_sender_sid')) {
                    $table->string('twilio_alpha_sender_sid')->nullable()->after('alpha_sender_status');
                }

                if (!Schema::hasColumn('gym_sms_addons', 'alpha_sender_last_synced_at')) {
                    $table->timestamp('alpha_sender_last_synced_at')->nullable()->after('twilio_alpha_sender_sid');
                }

                if (!Schema::hasColumn('gym_sms_addons', 'alpha_sender_last_error')) {
                    $table->text('alpha_sender_last_error')->nullable()->after('alpha_sender_last_synced_at');
                }
            });
        }

        if (!Schema::hasTable('gym_sms_alpha_sender_registrations')) {
            Schema::create('gym_sms_alpha_sender_registrations', function (Blueprint $table): void {
                $table->id();
                $table->unsignedBigInteger('gym_sms_addon_id');
                $table->char('country_iso', 2);
                $table->string('sender_id', 11);
                $table->enum('status', ['requested', 'pending', 'approved', 'rejected', 'paused'])->default('requested');
                $table->string('twilio_destination_alpha_sender_sid')->nullable();
                $table->text('admin_notes')->nullable();
                $table->timestamp('submitted_at')->nullable();
                $table->timestamp('reviewed_at')->nullable();
                $table->timestamp('approved_at')->nullable();
                $table->timestamps();

                $table->foreign('gym_sms_addon_id', 'tenant_sms_alpha_sender_registrations_addon_fk')
                    ->references('id')
                    ->on('gym_sms_addons')
                    ->cascadeOnDelete();

                $table->unique(['gym_sms_addon_id', 'country_iso'], 'tenant_sms_alpha_sender_registrations_addon_country_unique');
                $table->index(['status', 'country_iso'], 'tenant_sms_alpha_sender_registrations_status_country_idx');
            });
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_sms_alpha_sender_registrations');

        if (Schema::hasTable('gym_sms_addons')) {
            Schema::table('gym_sms_addons', function (Blueprint $table): void {
                foreach ([
                    'alpha_sender_last_error',
                    'alpha_sender_last_synced_at',
                    'twilio_alpha_sender_sid',
                    'alpha_sender_status',
                    'alpha_sender_id',
                ] as $column) {
                    if (Schema::hasColumn('gym_sms_addons', $column)) {
                        $table->dropColumn($column);
                    }
                }
            });
        }
    }
};
