<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gym_payment_connections', function (Blueprint $table): void {
            $table->unique(['provider', 'provider_account_id'], 'gym_payment_connections_provider_account_unique');
        });
    }

    public function down(): void
    {
        Schema::table('gym_payment_connections', function (Blueprint $table): void {
            $table->dropUnique('gym_payment_connections_provider_account_unique');
        });
    }
};