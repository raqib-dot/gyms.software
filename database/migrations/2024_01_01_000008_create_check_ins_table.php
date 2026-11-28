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
        Schema::create('check_ins', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('membership_id')->nullable()->constrained()->nullOnDelete();
            
            // Check-in method
            // Note: we use `check_in_method` consistently across models, events, and views
            $table->string('check_in_method')->default('pin'); // pin, biometric, qr_code, manual, card
            
            // Timestamps
            $table->timestamp('checked_in_at');
            $table->timestamp('checked_out_at')->nullable();
            
            // Duration (calculated on checkout)
            $table->integer('duration_minutes')->nullable();
            
            // Location/Terminal
            $table->string('terminal_id')->nullable();
            $table->string('location')->nullable();
            
            // Validation
            $table->boolean('is_valid')->default(true);
            $table->string('validation_status')->default('valid'); // valid, expired_membership, no_membership, blocked
            $table->text('validation_message')->nullable();
            
            // Staff override
            $table->boolean('is_manual_override')->default(false);
            $table->foreignId('override_by')->nullable()->constrained('users')->nullOnDelete();
            $table->text('override_reason')->nullable();
            
            // Guest check-in
            $table->boolean('is_guest')->default(false);
            $table->string('guest_name')->nullable();
            $table->string('guest_phone')->nullable();
            
            $table->timestamps();
            
            // Indexes
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('membership_id');
            $table->index('checked_in_at');
            $table->index('check_in_method');
            $table->index(['gym_id', 'checked_in_at']);
            $table->index(['user_id', 'checked_in_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('check_ins');
    }
};