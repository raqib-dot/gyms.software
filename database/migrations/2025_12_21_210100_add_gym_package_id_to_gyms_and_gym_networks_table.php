<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->foreignId('gym_package_id')
                ->nullable()
                ->after('gym_network_id')
                ->constrained('gym_packages')
                ->nullOnDelete();

            $table->index('gym_package_id');
        });

        Schema::table('gym_networks', function (Blueprint $table) {
            $table->foreignId('gym_package_id')
                ->nullable()
                ->after('tenant_database')
                ->constrained('gym_packages')
                ->nullOnDelete();

            $table->index('gym_package_id');
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropIndex(['gym_package_id']);
            $table->dropConstrainedForeignId('gym_package_id');
        });

        Schema::table('gym_networks', function (Blueprint $table) {
            $table->dropIndex(['gym_package_id']);
            $table->dropConstrainedForeignId('gym_package_id');
        });
    }
};
