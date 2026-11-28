<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            // Which server node hosts this gym's tenant data.
            // null = hosted on the admin node itself.
            $table->foreignId('server_node_id')
                ->nullable()
                ->after('gym_package_id')
                ->constrained('server_nodes')
                ->nullOnDelete();

            // Subdomain for Cloudflare SaaS routing (e.g. "mygym" → mygym.gyms.software).
            // Defaults to the gym slug but can be customised.
            $table->string('subdomain')->nullable()->unique()->after('slug');

            $table->index('server_node_id');
        });

        // Backfill subdomain from slug for existing gyms.
        if (Schema::hasColumn('gyms', 'subdomain') && Schema::hasColumn('gyms', 'slug')) {
            \Illuminate\Support\Facades\DB::statement(
                'UPDATE gyms SET subdomain = slug WHERE subdomain IS NULL'
            );
        }
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table) {
            $table->dropIndex(['server_node_id']);
            $table->dropConstrainedForeignId('server_node_id');
            $table->dropColumn('subdomain');
        });
    }
};
