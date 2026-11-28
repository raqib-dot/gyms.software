<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('support_tickets', function (Blueprint $table): void {
            if (!Schema::hasColumn('support_tickets', 'scope')) {
                $table->string('scope')->default('platform_support')->after('gym_id');
                $table->index(['scope', 'status']);
            }

            if (!Schema::hasColumn('support_tickets', 'requester_user_id')) {
                $table->foreignId('requester_user_id')
                    ->nullable()
                    ->after('created_by')
                    ->constrained('users')
                    ->nullOnDelete();
                $table->index(['requester_user_id', 'status']);
            }

            if (!Schema::hasColumn('support_tickets', 'assigned_user_id')) {
                $table->foreignId('assigned_user_id')
                    ->nullable()
                    ->after('requester_user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            }
        });

        Schema::table('support_ticket_messages', function (Blueprint $table): void {
            if (!Schema::hasColumn('support_ticket_messages', 'is_staff_reply')) {
                $table->boolean('is_staff_reply')->default(false)->after('is_admin_reply');
                $table->index(['is_staff_reply', 'created_at']);
            }
        });

        DB::table('support_tickets')
            ->whereNull('scope')
            ->update(['scope' => 'platform_support']);

        DB::table('support_tickets')
            ->whereNull('requester_user_id')
            ->whereNotNull('created_by')
            ->update(['requester_user_id' => DB::raw('created_by')]);

        DB::table('support_tickets')
            ->where('status', 'owner_replied')
            ->update(['status' => 'waiting_on_staff']);

        DB::table('support_tickets')
            ->where('status', 'answered')
            ->update(['status' => 'waiting_on_requester']);

        DB::table('support_ticket_messages')
            ->whereNull('is_staff_reply')
            ->update(['is_staff_reply' => DB::raw('is_admin_reply')]);

        DB::table('support_ticket_messages')
            ->where('is_staff_reply', false)
            ->where('is_admin_reply', true)
            ->update(['is_staff_reply' => true]);
    }

    public function down(): void
    {
        DB::table('support_tickets')
            ->where('status', 'waiting_on_staff')
            ->update(['status' => 'owner_replied']);

        DB::table('support_tickets')
            ->where('status', 'waiting_on_requester')
            ->update(['status' => 'answered']);

        Schema::table('support_ticket_messages', function (Blueprint $table): void {
            if (Schema::hasColumn('support_ticket_messages', 'is_staff_reply')) {
                $table->dropIndex(['is_staff_reply', 'created_at']);
                $table->dropColumn('is_staff_reply');
            }
        });

        Schema::table('support_tickets', function (Blueprint $table): void {
            if (Schema::hasColumn('support_tickets', 'assigned_user_id')) {
                $table->dropConstrainedForeignId('assigned_user_id');
            }

            if (Schema::hasColumn('support_tickets', 'requester_user_id')) {
                $table->dropIndex(['requester_user_id', 'status']);
                $table->dropConstrainedForeignId('requester_user_id');
            }

            if (Schema::hasColumn('support_tickets', 'scope')) {
                $table->dropIndex(['scope', 'status']);
                $table->dropColumn('scope');
            }
        });
    }
};
