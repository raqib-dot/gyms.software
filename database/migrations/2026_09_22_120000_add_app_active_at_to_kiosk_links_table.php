<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * When the kiosk app last said it was open, on screen and showing its
     * options. last_used_at cannot answer that: it is written by any request
     * the token makes, only every five minutes, and a tablet that has fallen
     * back to its home screen still makes none.
     */
    public function up(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->timestamp('app_active_at')->nullable()->after('last_used_at');
        });
    }

    public function down(): void
    {
        Schema::table('kiosk_links', function (Blueprint $table) {
            $table->dropColumn('app_active_at');
        });
    }
};
