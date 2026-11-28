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
        if (Schema::hasColumn('payments', 'idempotency_key')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            // Used to prevent duplicate charges / retries.
            // MySQL UNIQUE allows multiple NULLs, so this is safe for existing rows.
            $table->uuid('idempotency_key')->nullable()->unique();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (!Schema::hasColumn('payments', 'idempotency_key')) {
            return;
        }

        Schema::table('payments', function (Blueprint $table) {
            $table->dropUnique(['idempotency_key']);
            $table->dropColumn('idempotency_key');
        });
    }
};
