<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('memberships', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_plan_id')->constrained()->cascadeOnDelete();
            
            // Membership details
            $table->string('membership_number')->unique();
            $table->string('status')->default('pending'); // pending, active, paused, cancelled, expired
            
            // Dates
            $table->date('start_date');
            $table->date('end_date')->nullable();
            $table->date('next_billing_date')->nullable();
            $table->unsignedTinyInteger('billing_day')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('paused_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            $table->timestamp('expired_at')->nullable();
            $table->timestamp('renewed_at')->nullable();
            $table->timestamp('expiry_reminder_sent_at')->nullable();
            
            // Pause tracking
            $table->integer('pause_days_used')->default(0);
            $table->integer('pause_days_allowed')->default(30);
            $table->date('pause_resume_date')->nullable();
            
            // Usage tracking
            $table->integer('classes_booked_this_period')->default(0);
            $table->integer('trainer_sessions_this_period')->default(0);
            $table->integer('check_ins_this_period')->default(0);
            $table->timestamp('last_check_in_at')->nullable();
            
            // Billing
            $table->decimal('price_paid', 10, 2)->default(0);
            $table->decimal('price_at_signup', 10, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            $table->string('payment_method')->nullable(); // gocardless, card, cash
            $table->boolean('auto_renew')->default(true);
            $table->integer('renewal_count')->default(0);
            $table->date('last_billing_date')->nullable();
            $table->timestamp('last_payment_date')->nullable();
            $table->string('gocardless_subscription_id')->nullable();
            $table->string('gocardless_mandate_id')->nullable();
            $table->string('mandate_setup_url')->nullable();
            $table->string('mandate_setup_id')->nullable();
            
            // Cancellation
            $table->string('cancellation_reason')->nullable();
            $table->text('cancellation_notes')->nullable();
            $table->timestamp('cancellation_requested_at')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            
            // Plan change metadata
            $table->foreignId('previous_plan_id')->nullable()->constrained('membership_plans')->nullOnDelete();
            $table->foreignId('pending_plan_id')->nullable()->constrained('membership_plans')->nullOnDelete();
            $table->date('plan_change_effective_date')->nullable();
            $table->timestamp('plan_changed_at')->nullable();
            
            // Suspension / dormancy helpers
            $table->timestamp('suspended_at')->nullable();
            $table->string('suspended_reason')->nullable();
            
            // Notes
            $table->text('notes')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('membership_plan_id');
            $table->index('status');
            $table->index('start_date');
            $table->index('end_date');
            $table->index('next_billing_date');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'user_id']);
            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('memberships');
    }
};