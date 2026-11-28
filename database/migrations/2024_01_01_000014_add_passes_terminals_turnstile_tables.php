<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     * 
     * Adds missing tables from spec:
     * - passes: Day passes, trainer bundles, class passes
     * - pass_usages: Track pass deductions
     * - terminals: Kiosk/turnstile device management
     * - turnstile_events: Hardware interaction logging
     * - webcam_captures: Photos on failed signin attempts
     * - incidents: Safety and issue reporting
     * - feedback_internal_notes: Owner responses to feedback
     */
    public function up(): void
    {
        // Passes table - temporary access credentials
        Schema::create('passes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // Member
            $table->uuid('uuid')->unique();
            
            $table->enum('type', ['day', 'multi_day', 'trainer_bundle', 'class', 'trial']);
            $table->string('label')->nullable(); // e.g., "10-Session Trainer Pack"
            $table->integer('total_quantity');
            $table->integer('remaining');
            $table->decimal('price', 10, 2)->nullable();
            $table->timestamp('purchased_at')->nullable();
            $table->timestamp('activated_at')->nullable();
            $table->timestamp('expires_at')->nullable();
            $table->boolean('is_active')->default(true);
            $table->text('notes')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->index(['gym_id', 'user_id']);
            $table->index(['gym_id', 'is_active', 'expires_at']);
        });

        // Pass usages - track when passes are used
        Schema::create('pass_usages', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('pass_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete();
            $table->foreignId('check_in_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('class_booking_id')->nullable()->constrained()->nullOnDelete();
            
            $table->integer('quantity_used')->default(1);
            $table->string('reason')->nullable(); // 'gym_entry', 'class_attendance', 'trainer_session'
            $table->timestamp('used_at');
            
            $table->timestamps();
            
            $table->index(['gym_id', 'pass_id']);
            $table->index(['used_at']);
        });

        // Terminals - kiosk and turnstile device management
        Schema::create('terminals', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            
            $table->string('name');
            $table->string('location')->nullable();
            $table->enum('device_type', ['kiosk', 'turnstile_controller', 'card_reader', 'biometric_scanner']);
            $table->enum('status', ['online', 'offline', 'error', 'maintenance'])->default('offline');
            $table->string('ip_address')->nullable();
            $table->string('mac_address')->nullable();
            $table->string('firmware_version')->nullable();
            $table->json('capabilities')->nullable(); // ['pin', 'fingerprint', 'qr', 'nfc']
            $table->json('settings')->nullable();
            $table->timestamp('last_seen_at')->nullable();
            $table->timestamp('last_heartbeat_at')->nullable();
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->index(['gym_id', 'status']);
        });

        // Turnstile events - hardware interaction logging
        Schema::create('turnstile_events', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('terminal_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('check_in_id')->nullable()->constrained()->nullOnDelete();
            
            $table->enum('event_type', [
                'unlock_request',
                'unlock_success', 
                'unlock_failure',
                'door_open',
                'door_closed',
                'emergency_unlock',
                'tailgate_detected',
                'timeout',
                'manual_override'
            ]);
            $table->boolean('success')->default(false);
            $table->json('details')->nullable();
            $table->string('error_message')->nullable();
            
            $table->timestamp('event_at');
            $table->timestamps();
            
            $table->index(['gym_id', 'terminal_id', 'event_at']);
            $table->index(['event_type', 'event_at']);
        });

        // Webcam captures - photos on failed signin attempts
        Schema::create('webcam_captures', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->foreignId('terminal_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $table->foreignId('check_in_id')->nullable()->constrained()->nullOnDelete();
            
            $table->string('s3_key');
            $table->string('local_path')->nullable();
            $table->enum('reason', [
                'failed_pin',
                'failed_fingerprint', 
                'expired_membership',
                'no_pass_remaining',
                'unknown_member',
                'manual_capture',
                'security_check'
            ]);
            $table->timestamp('captured_at');
            $table->boolean('reviewed')->default(false);
            $table->foreignId('reviewed_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('reviewed_at')->nullable();
            $table->text('notes')->nullable();
            
            $table->timestamps();
            
            $table->index(['gym_id', 'captured_at']);
            $table->index(['gym_id', 'reviewed']);
        });

        // Incidents - safety and issue reporting
        Schema::create('incidents', function (Blueprint $table) {
            $table->id();
            $table->foreignId('gym_id')->constrained()->cascadeOnDelete();
            $table->uuid('uuid')->unique();
            
            $table->foreignId('reported_by_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('related_member_id')->nullable()->constrained('users')->nullOnDelete();
            
            $table->enum('type', [
                'injury',
                'harassment',
                'equipment_failure',
                'theft',
                'security_breach',
                'health_emergency',
                'property_damage',
                'policy_violation',
                'other'
            ]);
            $table->enum('severity', ['low', 'medium', 'high', 'critical']);
            $table->string('title');
            $table->text('description');
            $table->string('location')->nullable();
            $table->timestamp('occurred_at');
            $table->json('witnesses')->nullable(); // Array of user_ids or names
            $table->enum('status', ['reported', 'investigating', 'resolved', 'closed'])->default('reported');
            $table->text('resolution')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->foreignId('resolved_by')->nullable()->constrained('users')->nullOnDelete();
            
            $table->timestamps();
            $table->softDeletes();
            
            $table->index(['gym_id', 'type', 'status']);
            $table->index(['gym_id', 'severity']);
            $table->index(['occurred_at']);
        });

        // Feedback internal notes - owner responses
        Schema::create('feedback_internal_notes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('feedback_id')->constrained()->cascadeOnDelete();
            $table->foreignId('user_id')->constrained()->cascadeOnDelete(); // Staff who wrote note
            
            $table->text('message');
            $table->boolean('is_visible_to_member')->default(false);
            
            $table->timestamps();
            
            $table->index(['feedback_id', 'created_at']);
        });

        // Add dormant status to memberships
        Schema::table('memberships', function (Blueprint $table) {
            // Add dormant_at column if it doesn't exist
            if (!Schema::hasColumn('memberships', 'dormant_at')) {
                $table->timestamp('dormant_at')->nullable()->after('cancelled_at');
            }
            if (!Schema::hasColumn('memberships', 'dormant_reason')) {
                $table->string('dormant_reason')->nullable()->after('dormant_at');
            }
        });

        // Add webcam_capture_id to check_ins (terminal_id already exists as string)
        Schema::table('check_ins', function (Blueprint $table) {
            if (!Schema::hasColumn('check_ins', 'webcam_capture_id')) {
                $table->foreignId('webcam_capture_id')->nullable()->after('override_reason');
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            if (Schema::hasColumn('check_ins', 'webcam_capture_id')) {
                $table->dropColumn('webcam_capture_id');
            }
        });

        Schema::table('memberships', function (Blueprint $table) {
            if (Schema::hasColumn('memberships', 'dormant_at')) {
                $table->dropColumn('dormant_at');
            }
            if (Schema::hasColumn('memberships', 'dormant_reason')) {
                $table->dropColumn('dormant_reason');
            }
        });

        Schema::dropIfExists('feedback_internal_notes');
        Schema::dropIfExists('incidents');
        Schema::dropIfExists('webcam_captures');
        Schema::dropIfExists('turnstile_events');
        Schema::dropIfExists('terminals');
        Schema::dropIfExists('pass_usages');
        Schema::dropIfExists('passes');
    }
};