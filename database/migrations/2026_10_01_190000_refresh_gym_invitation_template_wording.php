<?php

use App\Services\ReachEmailTemplateLibrary;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The first "Gym Invitation" starter opened with "{{invited_by_name}} has
 * invited you…", which put the admin's own name in the email. Swap in the
 * current wording, but only on a copy nobody has edited: its HTML must
 * still be byte-for-byte the old default.
 */
return new class extends Migration
{
    private const OLD_DEFAULT_HTML_SHA256 = '276b4bbaf6d6bebf6314097ca29d4200fce6ba9646f95e078cf6156ef6bcca34';

    public function up(): void
    {
        if (! Schema::hasTable('reach_email_templates')) {
            return;
        }

        $definition = ReachEmailTemplateLibrary::gymInvitationTemplate();

        DB::table('reach_email_templates')
            ->whereNull('gym_id')
            ->whereNull('editor_state_json')
            ->get(['id', 'html'])
            ->filter(fn (object $row): bool => hash('sha256', (string) $row->html) === self::OLD_DEFAULT_HTML_SHA256)
            ->each(fn (object $row) => DB::table('reach_email_templates')
                ->where('id', $row->id)
                ->update(['html' => $definition['html'], 'updated_at' => now()]));
    }

    public function down(): void
    {
        // The old wording is not restored.
    }
};
