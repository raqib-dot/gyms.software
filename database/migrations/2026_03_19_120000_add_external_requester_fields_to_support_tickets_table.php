<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            if (!Schema::hasColumn('support_tickets', 'requester_name')) {
                $table->string('requester_name')->nullable()->after('requester_user_id');
            }

            if (!Schema::hasColumn('support_tickets', 'requester_email')) {
                $table->string('requester_email')->nullable()->after('requester_name');
            }

            if (!Schema::hasColumn('support_tickets', 'requester_phone')) {
                $table->string('requester_phone')->nullable()->after('requester_email');
            }

            if (
                Schema::hasColumn('support_tickets', 'gym_id')
                && Schema::hasColumn('support_tickets', 'requester_email')
            ) {
                $table->index(['gym_id', 'requester_email'], 'support_tickets_gym_requester_email_idx');
            }
        });
    }

    public function down(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            if (Schema::hasColumn('support_tickets', 'requester_email')) {
                $table->dropIndex('support_tickets_gym_requester_email_idx');
            }

            if (Schema::hasColumn('support_tickets', 'requester_phone')) {
                $table->dropColumn('requester_phone');
            }

            if (Schema::hasColumn('support_tickets', 'requester_email')) {
                $table->dropColumn('requester_email');
            }

            if (Schema::hasColumn('support_tickets', 'requester_name')) {
                $table->dropColumn('requester_name');
            }
        });
    }
};
