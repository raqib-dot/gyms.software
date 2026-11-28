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
        Schema::create('email_logs', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->string('recipient_email');
            $table->string('recipient_name')->nullable();
            $table->string('email_type', 100); // e.g., 'gym_welcome', 'signup_form', etc.
            $table->string('subject');
            $table->enum('status', ['pending', 'sent', 'failed', 'delivered', 'bounced', 'opened']);
            $table->string('status_code')->nullable(); // HTTP status code or mail provider response
            $table->text('error_message')->nullable();
            $table->text('metadata')->nullable(); // JSON for any additional data
            $table->timestamp('sent_at')->nullable();
            $table->timestamps();
            
            $table->index(['gym_id', 'email_type']);
            $table->index(['status', 'created_at']);
            $table->index('recipient_email');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('email_logs');
    }
};
