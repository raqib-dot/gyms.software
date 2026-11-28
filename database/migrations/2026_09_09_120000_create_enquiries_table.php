<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enquiries from the public gyms.software contact form.
 *
 * These are deliberately NOT support_tickets rows: a support ticket belongs to
 * a gym (gym_id is not nullable and everything downstream assumes it), while an
 * enquiry comes from someone who has no gym on the platform yet. The table
 * copies the support ticket shape so the admin queue can behave the same way.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('enquiries')) {
            return;
        }

        Schema::create('enquiries', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();

            $table->string('full_name');
            $table->string('email');
            $table->string('gym_name')->nullable();
            $table->string('phone', 40)->nullable();

            $table->string('topic')->default('other');
            $table->string('subject');

            $table->string('status')->default('new');
            $table->string('priority')->default('normal');
            $table->foreignId('assigned_user_id')->nullable()->constrained('users')->nullOnDelete();

            $table->boolean('transactional_consent')->default(true);
            $table->boolean('marketing_consent')->default(false);

            $table->string('locale', 12)->nullable();
            $table->text('source_url')->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();

            $table->timestamp('first_replied_at')->nullable();
            $table->timestamp('last_reply_at')->nullable();
            $table->timestamp('closed_at')->nullable();
            $table->foreignId('closed_by')->nullable()->constrained('users')->nullOnDelete();

            $table->timestamps();

            $table->index(['status', 'created_at']);
            $table->index(['topic', 'status']);
            $table->index(['priority', 'status']);
            $table->index(['assigned_user_id', 'status']);
            $table->index('email');
            $table->index('updated_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enquiries');
    }
};
