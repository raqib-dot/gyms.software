<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table) {
            if (!Schema::hasColumn('support_tickets', 'category')) {
                $table->string('category')->nullable()->after('priority');
                $table->index('category');
            }

            if (!Schema::hasColumn('support_tickets', 'impact_level')) {
                $table->string('impact_level')->nullable()->after('category');
                $table->index('impact_level');
            }

            if (!Schema::hasColumn('support_tickets', 'gym_location_id')) {
                $table->unsignedBigInteger('gym_location_id')->nullable()->after('impact_level');
                $table->index('gym_location_id');
            }
        });

        Schema::table('support_ticket_messages', function (Blueprint $table) {
            if (!Schema::hasColumn('support_ticket_messages', 'attachments')) {
                $table->json('attachments')->nullable()->after('is_admin_reply');
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_ticket_messages', function (Blueprint $table) {
            if (Schema::hasColumn('support_ticket_messages', 'attachments')) {
                $table->dropColumn('attachments');
            }
        });

        Schema::table('support_tickets', function (Blueprint $table) {
            if (Schema::hasColumn('support_tickets', 'gym_location_id')) {
                $table->dropIndex(['gym_location_id']);
                $table->dropColumn('gym_location_id');
            }

            if (Schema::hasColumn('support_tickets', 'impact_level')) {
                $table->dropIndex(['impact_level']);
                $table->dropColumn('impact_level');
            }

            if (Schema::hasColumn('support_tickets', 'category')) {
                $table->dropIndex(['category']);
                $table->dropColumn('category');
            }
        });
    }
};
