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
        Schema::create('class_schedules', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('gym_class_id')->constrained()->cascadeOnDelete();
            $table->foreignId('trainer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->uuid('uuid')->unique();
            
            // When
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->integer('duration_minutes');
            
            // Override class defaults
            $table->integer('max_capacity')->nullable(); // null = use class default
            $table->string('location')->nullable(); // Room/studio name
            $table->text('notes')->nullable(); // Special notes for this session
            
            // Recurring schedule (for generating future instances)
            $table->boolean('is_recurring')->default(false);
            $table->string('recurrence_rule')->nullable(); // RRULE format
            $table->foreignId('parent_schedule_id')->nullable()->constrained('class_schedules')->nullOnDelete();
            
            // Booking counts (denormalized for performance)
            $table->integer('booked_count')->default(0);
            $table->integer('waitlist_count')->default(0);
            $table->integer('attended_count')->default(0);
            
            // Status
            $table->string('status')->default('scheduled'); // scheduled, in_progress, completed, cancelled
            $table->timestamp('cancelled_at')->nullable();
            $table->string('cancellation_reason')->nullable();
            $table->foreignId('cancelled_by')->nullable()->constrained('users')->nullOnDelete();
            
            // Substitute trainer
            $table->foreignId('substitute_trainer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->boolean('is_substitute')->default(false);
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('gym_class_id');
            $table->index('trainer_id');
            $table->index('starts_at');
            $table->index('ends_at');
            $table->index('status');
            $table->index(['gym_id', 'starts_at']);
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'gym_class_id', 'starts_at']);
            $table->index(['trainer_id', 'starts_at']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('class_schedules');
    }
};