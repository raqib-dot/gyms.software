<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Staff-only notes on member support cases. Internal notes live in the
     * same thread table but are never shown to the member.
     */
    public function up(): void
    {
        if (Schema::hasColumn('support_ticket_messages', 'is_internal_note')) {
            return;
        }

        Schema::table('support_ticket_messages', function (Blueprint $table) {
            $table->boolean('is_internal_note')->default(false)->after('is_staff_reply');
        });
    }

    public function down(): void
    {
        if (!Schema::hasColumn('support_ticket_messages', 'is_internal_note')) {
            return;
        }

        Schema::table('support_ticket_messages', function (Blueprint $table) {
            $table->dropColumn('is_internal_note');
        });
    }
};
