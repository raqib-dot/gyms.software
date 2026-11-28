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
        // Add trainer linking to users
        Schema::table('users', function (Blueprint $table) {
            $table->foreignId('trainer_id')->nullable()->after('gym_id')
                  ->constrained('users')->nullOnDelete();
            $table->boolean('is_pt_trainee')->default(false)->after('trainer_id');
            
            // 2FA fields
            $table->string('two_factor_secret', 100)->nullable()->after('password');
            $table->text('two_factor_recovery_codes')->nullable()->after('two_factor_secret');
            $table->timestamp('two_factor_confirmed_at')->nullable()->after('two_factor_recovery_codes');
            $table->boolean('two_factor_enabled')->default(false)->after('two_factor_confirmed_at');
            
            // Photo capture
            $table->string('photo_path')->nullable()->after('avatar_path');
            $table->timestamp('photo_captured_at')->nullable()->after('photo_path');
        });

        // Login attempts table for sign-in logging
        Schema::create('login_attempts', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            
            $table->string('type')->default('login'); // login, logout, pin, biometric, failed
            $table->string('method')->default('email'); // email, pin, biometric, qr_code
            $table->string('status')->default('pending'); // success, failed, blocked
            
            $table->string('email')->nullable();
            $table->string('pin_code', 6)->nullable();
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->string('location')->nullable();
            $table->string('device_type')->nullable();
            
            $table->text('failure_reason')->nullable();
            $table->integer('failed_attempts')->default(0);
            $table->timestamp('blocked_until')->nullable();
            
            $table->timestamps();
            
            $table->index('gym_id');
            $table->index('user_id');
            $table->index('type');
            $table->index('status');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
            $table->index(['user_id', 'type', 'created_at']);
        });

        // Audit logs table
        Schema::create('audit_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->foreignId('gym_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            
            $table->string('auditable_type'); // Model class name
            $table->unsignedBigInteger('auditable_id'); // Model ID
            $table->string('event'); // created, updated, deleted, restored
            
            $table->json('old_values')->nullable();
            $table->json('new_values')->nullable();
            
            $table->string('ip_address', 45)->nullable();
            $table->text('user_agent')->nullable();
            $table->text('url')->nullable();
            
            $table->text('notes')->nullable();
            
            $table->timestamps();
            
            $table->index('gym_id');
            $table->index('user_id');
            $table->index(['auditable_type', 'auditable_id']);
            $table->index('event');
            $table->index('created_at');
            $table->index(['gym_id', 'created_at']);
        });

        // Notifications table (for in-app notifications)
        Schema::create('notifications', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('type');
            $table->morphs('notifiable');
            $table->text('data');
            $table->timestamp('read_at')->nullable();
            $table->timestamps();
        });

        // Add two_factor_required to gyms
        Schema::table('gyms', function (Blueprint $table) {
            $table->boolean('require_2fa_for_owners')->default(false)->after('settings');
            $table->boolean('require_2fa_for_staff')->default(false)->after('require_2fa_for_owners');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropColumn(['require_2fa_for_owners', 'require_2fa_for_staff']);
        });

        Schema::dropIfExists('notifications');
        Schema::dropIfExists('audit_logs');
        Schema::dropIfExists('login_attempts');

        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['trainer_id']);
            $table->dropColumn([
                'trainer_id',
                'is_pt_trainee',
                'two_factor_secret',
                'two_factor_recovery_codes',
                'two_factor_confirmed_at',
                'two_factor_enabled',
                'photo_path',
                'photo_captured_at',
            ]);
        });
    }
};