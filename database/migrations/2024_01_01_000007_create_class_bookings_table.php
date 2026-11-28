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
        Schema::create('class_bookings', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('class_schedule_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->nullOnDelete();
            
            // Booking details
            $table->string('booking_reference')->unique();
            $table->string('status')->default('confirmed'); // confirmed, waitlisted, cancelled, attended, no_show
            $table->integer('waitlist_position')->nullable();
            
            // Timestamps
            $table->timestamp('booked_at');
            $table->timestamp('confirmed_at')->nullable();
            $table->timestamp('checked_in_at')->nullable();
            $table->timestamp('cancelled_at')->nullable();
            
            // Cancellation
            $table->string('cancellation_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('late_cancellation')->default(false);
            
            // Payment (for drop-in classes)
            $table->boolean('is_paid')->default(false);
            $table->decimal('amount_paid', 8, 2)->nullable();
            $table->string('payment_method')->nullable();
            $table->foreignId('transaction_id')->nullable();
            
            // Notes
            $table->text('notes')->nullable();
            $table->text('staff_notes')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('class_schedule_id');
            $table->index('user_id');
            $table->index('membership_id');
            $table->index('status');
            $table->index('booked_at');
            $table->index(['gym_id', 'status']);
            $table->index(['user_id', 'status']);
            $table->index(['class_schedule_id', 'status']);
            
            // Prevent duplicate bookings
            $table->unique(['class_schedule_id', 'user_id'], 'unique_booking_per_user');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_bookings');
    }
};