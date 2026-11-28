<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            // Operational settings the admin node uses when it calls this node.
            $table->unsignedSmallInteger('request_timeout_seconds')->nullable()->after('max_tenants');
            $table->unsignedTinyInteger('retry_attempts')->nullable()->after('request_timeout_seconds');
            $table->unsignedInteger('rate_limit_per_minute')->nullable()->after('retry_attempts');

            // Advanced (informational) configuration.
            $table->string('data_center', 100)->nullable()->after('rate_limit_per_minute');
            $table->string('availability_zone', 100)->nullable()->after('data_center');
            $table->string('internal_ip', 45)->nullable()->after('availability_zone');
            $table->json('tags')->nullable()->after('internal_ip');

            // Who created / last edited the record from the admin panel.
            $table->foreignId('created_by')->nullable()->after('notes')->constrained('users')->nullOnDelete();
            $table->foreignId('updated_by')->nullable()->after('created_by')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('server_nodes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('created_by');
            $table->dropConstrainedForeignId('updated_by');
            $table->dropColumn([
                'request_timeout_seconds',
                'retry_attempts',
                'rate_limit_per_minute',
                'data_center',
                'availability_zone',
                'internal_ip',
                'tags',
            ]);
        });
    }
};
