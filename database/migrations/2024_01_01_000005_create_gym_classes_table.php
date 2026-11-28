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
        Schema::create('gym_classes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->text('short_description')->nullable();
            
            // Class details
            $table->string('category')->nullable(); // yoga, hiit, spinning, etc.
            $table->string('difficulty_level')->default('all'); // beginner, intermediate, advanced, all
            $table->integer('duration_minutes')->default(60);
            $table->integer('max_capacity')->default(20);
            $table->integer('min_capacity')->default(1);
            
            // Booking settings
            $table->boolean('requires_booking')->default(true);
            $table->integer('booking_opens_hours')->default(168); // 7 days before
            $table->integer('booking_closes_hours')->default(1); // 1 hour before
            $table->integer('cancellation_hours')->default(12); // 12 hours before for free cancellation
            $table->boolean('allows_waitlist')->default(true);
            $table->integer('waitlist_max')->default(5);
            
            // Requirements
            $table->boolean('requires_membership')->default(true);
            $table->json('allowed_membership_plans')->nullable(); // null = all plans with class access
            $table->boolean('requires_equipment')->default(false);
            $table->json('required_equipment')->nullable();
            
            // Pricing (for non-members or pay-per-class)
            $table->boolean('allow_drop_in')->default(false);
            $table->decimal('drop_in_price', 8, 2)->nullable();
            $table->string('currency', 3)->default('GBP');
            
            // Media
            $table->string('image_path')->nullable();
            $table->string('thumbnail_path')->nullable();
            $table->string('video_url')->nullable();
            
            // Display
            $table->string('color')->default('#3b82f6'); // For calendar display
            $table->boolean('is_featured')->default(false);
            $table->integer('display_order')->default(0);
            
            // Status
            $table->boolean('is_active')->default(true);
            $table->boolean('is_visible')->default(true);
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('category');
            $table->index(['gym_id', 'is_active']);
            $table->index(['gym_id', 'is_visible']);
            $table->unique(['gym_id', 'slug']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('gym_classes');
    }
};