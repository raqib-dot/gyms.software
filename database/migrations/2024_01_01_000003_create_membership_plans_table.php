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
        Schema::create('membership_plans', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            
            $table->string('name');
            $table->string('slug');
            $table->text('description')->nullable();
            $table->json('features')->nullable();
            
            // Pricing
            $table->decimal('price', 10, 2);
            $table->string('currency', 3)->default('GBP');
            $table->string('billing_period')->default('monthly'); // monthly, quarterly, yearly, one-time
            $table->integer('billing_interval')->default(1); // number of periods
            
            // Duration
            $table->integer('duration_days')->nullable(); // null = unlimited
            $table->boolean('auto_renew')->default(true);
            
            // Features
            $table->boolean('has_class_access')->default(true);
            $table->integer('class_bookings_per_period')->nullable(); // null = unlimited
            $table->integer('visit_limit_per_period')->nullable(); // null = unlimited
            $table->boolean('has_trainer_access')->default(false);
            $table->integer('trainer_sessions_per_period')->nullable();
            $table->boolean('has_epos_discount')->default(false);
            $table->decimal('epos_discount_percentage', 5, 2)->default(0);
            
            // Access hours (JSON for flexible scheduling)
            $table->json('access_hours')->nullable();
            $table->boolean('has_24_7_access')->default(false);
            
            // Limits
            $table->integer('max_members')->nullable(); // null = unlimited
            $table->integer('current_member_count')->default(0);
            $table->integer('max_access_per_day')->nullable(); // optional per-day visit cap
            
            // Display
            $table->boolean('is_featured')->default(false);
            $table->integer('display_order')->default(0);
            $table->string('badge_text')->nullable();
            $table->string('badge_color')->nullable();
            
            // Status
            $table->boolean('is_active')->default(true);
            $table->boolean('is_visible')->default(true);
            $table->timestamp('available_from')->nullable();
            $table->timestamp('available_until')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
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
        Schema::dropIfExists('membership_plans');
    }
};