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
        Schema::table('users', function (Blueprint $table) {
            // Foreign key to gym (nullable for software_admin)
            $table->foreignId('gym_id')->nullable()->after('id')->constrained()->nullOnDelete();
            $table->uuid('uuid')->unique()->after('gym_id');
            
            // Role - enum-like string for flexibility
            $table->string('role')->default('member')->after('name');
            // Possible roles: software_admin, gym_owner, gym_trainer, member
            
            // Personal Information
            $table->string('first_name')->nullable()->after('name');
            $table->string('last_name')->nullable()->after('first_name');
            $table->string('phone')->nullable()->after('email');
            $table->date('date_of_birth')->nullable();
            $table->string('gender', 20)->nullable();
            $table->string('avatar_path')->nullable();
            
            // Address
            $table->string('address_line_1')->nullable();
            $table->string('address_line_2')->nullable();
            $table->string('city')->nullable();
            $table->string('county')->nullable();
            $table->string('postcode')->nullable();
            $table->string('country', 2)->default('GB');
            
            // Emergency Contact
            $table->string('emergency_contact_name')->nullable();
            $table->string('emergency_contact_phone')->nullable();
            $table->string('emergency_contact_relationship')->nullable();
            
            // Member-specific fields
            $table->string('member_number')->nullable()->unique();
            // Store full bcrypt hashes for PINs rather than the raw 4‑6 digit value
            $table->string('pin_code', 100)->nullable();
            $table->text('biometric_template')->nullable();
            $table->boolean('has_biometric_enrolled')->default(false);
            $table->json('medical_conditions')->nullable();
            $table->text('notes')->nullable();
            
            // Trainer-specific fields
            $table->text('trainer_bio')->nullable();
            $table->json('trainer_specializations')->nullable();
            $table->decimal('trainer_hourly_rate', 8, 2)->nullable();
            
            // Preferences & Settings
            $table->json('notification_preferences')->nullable();
            $table->string('preferred_language', 5)->default('en');
            $table->string('timezone')->default('Europe/London');
            
            // Status
            $table->boolean('is_active')->default(true);
            $table->timestamp('last_login_at')->nullable();
            $table->timestamp('last_check_in_at')->nullable();
            $table->string('last_login_ip')->nullable();
            
            $table->softDeletes();
            
            // Indexes
            $table->index('gym_id');
            $table->index('role');
            $table->index('member_number');
            $table->index('pin_code');
            $table->index('is_active');
            $table->index(['gym_id', 'role']);
            $table->index(['gym_id', 'is_active']);
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropForeign(['gym_id']);
            
            $table->dropColumn([
                'gym_id',
                'uuid',
                'role',
                'first_name',
                'last_name',
                'phone',
                'date_of_birth',
                'gender',
                'avatar_path',
                'address_line_1',
                'address_line_2',
                'city',
                'county',
                'postcode',
                'country',
                'emergency_contact_name',
                'emergency_contact_phone',
                'emergency_contact_relationship',
                'member_number',
                'pin_code',
                'biometric_template',
                'has_biometric_enrolled',
                'medical_conditions',
                'notes',
                'trainer_bio',
                'trainer_specializations',
                'trainer_hourly_rate',
                'notification_preferences',
                'preferred_language',
                'timezone',
                'is_active',
                'last_login_at',
                'last_check_in_at',
                'last_login_ip',
                'deleted_at',
            ]);
        });
    }
};