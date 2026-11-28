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
        Schema::create('feedback', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            
            // Feedback type and subject
            $table->string('type')->default('general'); // general, complaint, suggestion, praise, bug_report
            $table->string('subject');
            $table->text('message');
            
            // Rating (optional)
            $table->tinyInteger('rating')->nullable(); // 1-5 stars
            
            // Category
            $table->string('category')->nullable(); // facilities, classes, staff, equipment, cleanliness, etc.
            
            // Related entities
            $table->foreignId('class_booking_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('trainer_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('class_schedule_id')->nullable()->constrained()->nullOnDelete();
            
            // Contact preference (for anonymous or non-member feedback)
            $table->boolean('is_anonymous')->default(false);
            $table->string('contact_email')->nullable();
            $table->string('contact_phone')->nullable();
            $table->string('contact_name')->nullable();
            $table->boolean('wants_response')->default(true);
            
            // Status
            $table->string('status')->default('new'); // new, read, in_progress, resolved, closed
            $table->string('priority')->default('normal'); // low, normal, high, urgent
            
            // Response
            $table->text('response')->nullable();
            $table->foreignId('responded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('responded_at')->nullable();
            
            // Resolution
            $table->text('resolution_notes')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('resolved_at')->nullable();
            
            // Internal notes
            $table->text('internal_notes')->nullable();
            
            // Visibility
            $table->boolean('is_public')->default(false); // For testimonials
            $table->boolean('is_featured')->default(false);
            
            // Attachments (JSON array of file paths)
            $table->json('attachments')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('type');
            $table->index('category');
            $table->index('status');
            $table->index('priority');
            $table->index('rating');
            $table->index(['gym_id', 'status']);
            $table->index(['gym_id', 'type']);
            $table->index(['gym_id', 'rating']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('feedback');
    }
};