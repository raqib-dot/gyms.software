<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('gyms', 'subdomain')) {
            Schema::table('gyms', function (Blueprint $table): void {
                $table->string('subdomain', 63)->nullable()->after('slug');
                $table->unique('subdomain');
            });
        }

        if (!Schema::hasColumn('gyms', 'cloudflare_hostname_id')) {
            Schema::table('gyms', function (Blueprint $table): void {
                $table->string('cloudflare_hostname_id')->nullable()->after('subdomain');
                $table->index('cloudflare_hostname_id');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('gyms', 'cloudflare_hostname_id')) {
            Schema::table('gyms', function (Blueprint $table): void {
                $table->dropIndex(['cloudflare_hostname_id']);
                $table->dropColumn('cloudflare_hostname_id');
            });
        }

        if (Schema::hasColumn('gyms', 'subdomain')) {
            Schema::table('gyms', function (Blueprint $table): void {
                $table->dropUnique(['subdomain']);
                $table->dropColumn('subdomain');
            });
        }
    }
};
