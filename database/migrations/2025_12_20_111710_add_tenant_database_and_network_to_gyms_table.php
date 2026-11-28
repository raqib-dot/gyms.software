<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->foreignId('gym_network_id')->nullable()->after('uuid')->constrained('gym_networks')->nullOnDelete();
            $table->string('tenant_database')->nullable()->after('gym_network_id');

            $table->index('gym_network_id');
            $table->index('tenant_database');
        });

        // Backfill tenant_database for existing gyms when using MySQL.
        // NOTE: This uses the gym uuid to avoid depending on numeric IDs.
        if (config('database.default') !== 'sqlite') {
            try {
                DB::statement("UPDATE gyms SET tenant_database = CONCAT('gym_', REPLACE(uuid, '-', '')) WHERE tenant_database IS NULL");
            } catch (\Throwable $e) {
                // If the DB engine doesn't support this exact SQL, we keep tenant_database nullable
                // and it will be filled on first save via the Gym model boot logic.
            }
        }
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropIndex(['gym_network_id']);
            $table->dropIndex(['tenant_database']);

            $table->dropConstrainedForeignId('gym_network_id');
            $table->dropColumn('tenant_database');
        });
    }
};
