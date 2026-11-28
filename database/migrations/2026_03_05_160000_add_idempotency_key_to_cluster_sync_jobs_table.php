<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('cluster_sync_jobs')) {
            return;
        }

        Schema::table('cluster_sync_jobs', function (Blueprint $table): void {
            if (!Schema::hasColumn('cluster_sync_jobs', 'idempotency_key')) {
                $table->uuid('idempotency_key')->nullable()->after('event_type');
                $table->index('idempotency_key');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('cluster_sync_jobs')) {
            return;
        }

        Schema::table('cluster_sync_jobs', function (Blueprint $table): void {
            if (Schema::hasColumn('cluster_sync_jobs', 'idempotency_key')) {
                $table->dropIndex(['idempotency_key']);
                $table->dropColumn('idempotency_key');
            }
        });
    }
};
