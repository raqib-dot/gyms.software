<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            if (!Schema::hasColumn('gyms', 'custom_domain')) {
                $table->string('custom_domain', 253)->nullable()->after('cloudflare_hostname_id');
                $table->unique('custom_domain');
            }

            if (!Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
                $table->string('custom_domain_hostname_id', 255)->nullable()->after('custom_domain');
                $table->index('custom_domain_hostname_id');
            }
        });
    }

    public function down(): void
    {
        Schema::table('gyms', function (Blueprint $table): void {
            if (Schema::hasColumn('gyms', 'custom_domain_hostname_id')) {
                $table->dropIndex(['custom_domain_hostname_id']);
                $table->dropColumn('custom_domain_hostname_id');
            }

            if (Schema::hasColumn('gyms', 'custom_domain')) {
                $table->dropUnique(['custom_domain']);
                $table->dropColumn('custom_domain');
            }
        });
    }
};

