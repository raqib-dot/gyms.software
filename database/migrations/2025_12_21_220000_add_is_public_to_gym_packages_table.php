<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_packages', function (Blueprint $table) {
            // When false, the package is still assignable by admins but hidden from customer-facing plan selection.
            $table->boolean('is_public')->default(true)->after('is_active');
            $table->index('is_public');
        });
    }

    public function down(): void
    {
        Schema::table('gym_packages', function (Blueprint $table) {
            $table->dropIndex(['is_public']);
            $table->dropColumn('is_public');
        });
    }
};
