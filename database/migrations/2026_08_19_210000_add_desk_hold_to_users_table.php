<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * "Hold at desk" on the monitoring station stops a member at the kiosks until
 * the front desk has spoken to them, so the hold has to outlive the entry it
 * was placed on and live on the member.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->timestamp('desk_hold_at')->nullable();
            $table->unsignedBigInteger('desk_hold_by')->nullable();
            $table->string('desk_hold_reason', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['desk_hold_at', 'desk_hold_by', 'desk_hold_reason']);
        });
    }
};
