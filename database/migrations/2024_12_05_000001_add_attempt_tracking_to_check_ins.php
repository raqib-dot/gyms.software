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
        Schema::table('check_ins', function (Blueprint $table) {
            // Make user_id nullable to support failed attempts where user is not identified
            $table->foreignId('user_id')->nullable()->change();
            
            // Add status field to distinguish successful vs failed attempts
            $table->string('status')->default('success')->after('check_in_method')
                ->comment('success, failed'); // success = checked in, failed = attempt failed
            
            // Add failure reason for better tracking
            $table->string('failure_reason')->nullable()->after('status')
                ->comment('rate_limited, invalid_pin, fingerprint_not_recognized, etc.');
            
            // Add IP address for security tracking
            $table->string('ip_address')->nullable()->after('terminal_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['status', 'failure_reason', 'ip_address']);
            
            // Note: Making user_id NOT NULL again would require data cleanup
            // $table->foreignId('user_id')->nullable(false)->change();
        });
    }
};