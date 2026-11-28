<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Per-session overrides captured on the Schedule a Class form. Null means
     * "inherit the class type's booking rules".
     */
    public function up(): void
    {
        Schema::table('class_schedules', function (Blueprint $table) {
            $table->unsignedSmallInteger('checkin_opens_minutes')->nullable()->after('notes');
            $table->unsignedSmallInteger('booking_closes_minutes')->nullable()->after('checkin_opens_minutes');
            $table->boolean('allows_waitlist')->nullable()->after('booking_closes_minutes');
        });
    }

    public function down(): void
    {
        Schema::table('class_schedules', function (Blueprint $table) {
            $table->dropColumn(['checkin_opens_minutes', 'booking_closes_minutes', 'allows_waitlist']);
        });
    }
};
