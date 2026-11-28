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
        Schema::table('users', function (Blueprint $table): void {
            // External biometric service enrollment identifier and timestamp
            $table->string('fingerprint_id')->nullable()->after('biometric_template');
            $table->timestamp('fingerprint_enrolled_at')->nullable()->after('fingerprint_id');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('users', function (Blueprint $table): void {
            $table->dropColumn(['fingerprint_id', 'fingerprint_enrolled_at']);
        });
    }
};
