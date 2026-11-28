<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->string('account_status', 32)
                ->default('active')
                ->after('role')
                ->index();

            $table->timestamp('registration_email_otp_verified_at')
                ->nullable()
                ->after('email_verified_at')
                ->index();

            $table->timestamp('onboarding_checkout_completed_at')
                ->nullable()
                ->after('registration_email_otp_verified_at');

            $table->timestamp('onboarding_completed_at')
                ->nullable()
                ->after('onboarding_checkout_completed_at');

            $table->string('stripe_setup_intent_id', 255)
                ->nullable()
                ->after('onboarding_completed_at');

            $table->string('stripe_payment_method_id', 255)
                ->nullable()
                ->after('stripe_setup_intent_id');
        });

        // Existing non-owner accounts are treated as active.
        DB::table('users')
            ->whereIn('role', ['software_admin', 'gym_trainer', 'member'])
            ->update(['account_status' => 'active']);

        // Existing gym owners awaiting admin approval map to pre-onboarding.
        DB::table('users')
            ->where('role', 'gym_owner')
            ->whereNull('approved_at')
            ->update(['account_status' => 'pre_onboarding']);

        // Existing approved gym owners remain active.
        DB::table('users')
            ->where('role', 'gym_owner')
            ->whereNotNull('approved_at')
            ->update(['account_status' => 'active']);
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropIndex(['account_status']);
            $table->dropIndex(['registration_email_otp_verified_at']);

            $table->dropColumn([
                'account_status',
                'registration_email_otp_verified_at',
                'onboarding_checkout_completed_at',
                'onboarding_completed_at',
                'stripe_setup_intent_id',
                'stripe_payment_method_id',
            ]);
        });
    }
};

