<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The live entry feed tags the entry a hold was placed on, and keeps that tag
 * after the hold is lifted ("on hold" → "hold released"), so the desk can see
 * what happened without opening anything. The note staff left rides along.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->string('desk_hold_state', 20)->nullable();
            $table->string('desk_hold_note', 500)->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['desk_hold_state', 'desk_hold_note']);
        });
    }
};
