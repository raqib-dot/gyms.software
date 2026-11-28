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
        // Transactions (EPOS sales)
        Schema::create('transactions', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete(); // Customer (member)
            $table->foreignId('staff_id')->nullable()->constrained('users')->nullOnDelete(); // Staff who processed
            $table->foreignId('membership_id')->nullable()->constrained()->nullOnDelete();
            
            // Transaction reference
            $table->string('transaction_number')->unique();
            $table->string('receipt_number')->nullable();
            
            // Type
            $table->string('type')->default('sale'); // sale, refund, exchange, void
            $table->string('source')->default('pos'); // pos, online, membership, class_booking
            
            // Amounts
            $table->decimal('subtotal', 10, 2);
            $table->decimal('tax_amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('total_amount', 10, 2);
            $table->string('currency', 3)->default('GBP');
            
            // Discount details
            $table->string('discount_type')->nullable(); // percentage, fixed, member
            $table->decimal('discount_value', 10, 2)->nullable();
            $table->string('discount_reason')->nullable();
            $table->string('discount_code')->nullable();
            
            // Payment
            $table->string('payment_status')->default('pending'); // pending, paid, partial, refunded, failed
            $table->decimal('amount_paid', 10, 2)->default(0);
            $table->decimal('amount_due', 10, 2)->default(0);
            $table->decimal('change_given', 10, 2)->default(0);
            
            // Status
            $table->string('status')->default('completed'); // pending, completed, voided, refunded
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('voided_at')->nullable();
            $table->foreignId('voided_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('void_reason')->nullable();
            
            // Refund reference
            $table->foreignId('original_transaction_id')->nullable()->constrained('transactions')->nullOnDelete();
            
            // Terminal/Location
            $table->string('terminal_id')->nullable();
            $table->string('location')->nullable();
            
            // Notes
            $table->text('notes')->nullable();
            $table->text('staff_notes')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('staff_id');
            $table->index('transaction_number');
            $table->index('type');
            $table->index('status');
            $table->index('payment_status');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
            $table->index(['gym_id', 'status']);
        });

        // Transaction Items
        Schema::create('transaction_items', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('transaction_id')->constrained()->cascadeOnDelete();
            $table->foreignId('product_id')->nullable()->constrained()->nullOnDelete();
            
            // Item details
            $table->string('name');
            $table->string('sku')->nullable();
            $table->text('description')->nullable();
            $table->string('item_type')->default('product'); // product, membership, class, service
            
            // Pricing
            $table->integer('quantity')->default(1);
            $table->decimal('unit_price', 10, 2);
            $table->decimal('tax_rate', 5, 2)->default(20.00);
            $table->decimal('tax_amount', 10, 2)->default(0);
            $table->decimal('discount_amount', 10, 2)->default(0);
            $table->decimal('line_total', 10, 2);
            
            // Reference to related entities
            $table->foreignId('membership_plan_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('class_booking_id')->nullable()->constrained()->nullOnDelete();
            
            // Notes
            $table->text('notes')->nullable();
            
            $table->timestamps();
            
            // Indexes
            $table->index('transaction_id');
            $table->index('product_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('transaction_items');
        Schema::dropIfExists('transactions');
    }
};