<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Marks an enquiry as waiting on us.
 *
 * `status` cannot express this on its own: once someone replies to one of our
 * emails the enquiry is neither new nor answered, it is answered-and-then-
 * replied-to. This column is set whenever the enquirer writes and cleared when
 * staff reply, which is what the sidebar badge counts.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('enquiries') || Schema::hasColumn('enquiries', 'awaiting_reply_at')) {
            return;
        }

        Schema::table('enquiries', function (Blueprint $table): void {
            $table->timestamp('awaiting_reply_at')->nullable()->after('first_replied_at');
            $table->index(['awaiting_reply_at', 'created_at']);
        });

        // Anything not already answered or closed is still waiting on us.
        DB::table('enquiries')
            ->whereIn('status', ['new', 'open'])
            ->update(['awaiting_reply_at' => DB::raw('created_at')]);
    }

    public function down(): void
    {
        if (! Schema::hasTable('enquiries') || ! Schema::hasColumn('enquiries', 'awaiting_reply_at')) {
            return;
        }

        Schema::table('enquiries', function (Blueprint $table): void {
            $table->dropIndex(['awaiting_reply_at', 'created_at']);
            $table->dropColumn('awaiting_reply_at');
        });
    }
};
