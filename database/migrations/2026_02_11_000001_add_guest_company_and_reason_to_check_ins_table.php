<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->string('guest_company', 255)->nullable()->after('guest_phone');
            $table->string('guest_reason_for_visit', 100)->nullable()->after('guest_company');
        });
    }

    public function down(): void
    {
        Schema::table('check_ins', function (Blueprint $table) {
            $table->dropColumn(['guest_company', 'guest_reason_for_visit']);
        });
    }
};
