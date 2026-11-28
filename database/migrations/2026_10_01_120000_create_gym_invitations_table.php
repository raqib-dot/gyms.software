<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Gyms a software admin has invited to sign up (Admin → Gyms → Invite gym).
 *
 * The link in the email carries a random token; only its SHA-256 hash is
 * kept here. A live invitation lets that one address through /register
 * while public signups are closed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('gym_invitations')) {
            return;
        }

        Schema::create('gym_invitations', function (Blueprint $table): void {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->string('email');
            $table->string('contact_name')->nullable();
            $table->string('gym_name')->nullable();
            $table->char('token_hash', 64)->unique();
            $table->foreignId('reach_email_template_id')->nullable()->constrained('reach_email_templates')->nullOnDelete();
            $table->foreignId('invited_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('expires_at');
            $table->timestamp('accepted_at')->nullable();
            $table->foreignId('accepted_gym_id')->nullable()->constrained('gyms')->nullOnDelete();
            $table->timestamps();

            $table->index('email');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('gym_invitations');
    }
};
