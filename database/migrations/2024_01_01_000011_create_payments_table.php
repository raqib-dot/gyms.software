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
        Schema::create('payments', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('transaction_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->nullOnDelete();
            
            // Payment reference
            $table->string('payment_reference')->unique();
            
            // Amount
            $table->decimal('amount', 10, 2);
            $table->string('currency', 3)->default('GBP');
            
            // Payment method
            $table->string('payment_method'); // cash, card, gocardless, bank_transfer, tide
            $table->string('payment_type')->default('one_time'); // one_time, recurring, refund
            
            // Status
            $table->string('status')->default('pending'); // pending, processing, completed, failed, refunded, cancelled
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->string('failure_reason')->nullable();
            $table->string('failure_code')->nullable();
            
            // Card payment details (if applicable)
            $table->string('card_brand')->nullable();
            $table->string('card_last_four', 4)->nullable();
            $table->string('card_exp_month', 2)->nullable();
            $table->string('card_exp_year', 4)->nullable();
            
            // GoCardless integration
            $table->string('gocardless_payment_id')->nullable();
            $table->string('gocardless_mandate_id')->nullable();
            $table->string('gocardless_customer_id')->nullable();
            $table->string('gocardless_status')->nullable();
            $table->timestamp('gocardless_charge_date')->nullable();
            
            // Tide integration
            $table->string('tide_payment_id')->nullable();
            $table->string('tide_status')->nullable();
            
            // Cash details
            $table->decimal('cash_received', 10, 2)->nullable();
            $table->decimal('cash_change', 10, 2)->nullable();
            
            // Refund tracking
            $table->foreignId('original_payment_id')->nullable()->constrained('payments')->nullOnDelete();
            $table->decimal('refunded_amount', 10, 2)->default(0);
            $table->boolean('is_fully_refunded')->default(false);
            
            // Processing
            $table->foreignId('processed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('terminal_id')->nullable();
            
            // Notes
            $table->text('notes')->nullable();
            $table->json('metadata')->nullable();
            
            // Webhook data
            $table->json('webhook_data')->nullable();
            $table->timestamp('webhook_received_at')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('transaction_id');
            $table->index('membership_id');
            $table->index('payment_reference');
            $table->index('payment_method');
            $table->index('status');
            $table->index('gocardless_payment_id');
            $table->index('gocardless_mandate_id');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'created_at']);
            $table->index(['user_id', 'status']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('payments');
    }
};