<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Finish Reach campaigns stuck on "queued".
     *
     * A campaign only moved to "sent" after a successful send, so when the
     * last email still waiting failed, the campaign stayed "queued" for good:
     * the owner saw it as still sending and could never edit it again. Here a
     * queued campaign that has recipients, none of them still waiting, is
     * marked sent and dated by its last recipient update.
     *
     * Only campaigns queued more than a day ago are touched, so one being
     * queued while this deploy runs is left alone. No email is sent or sent
     * again. Running it twice changes nothing.
     */
    public function up(): void
    {
        // A repair that fails must not stop the deploy half way.
        try {
            if (! Schema::hasTable('reach_email_campaigns') || ! Schema::hasTable('reach_email_campaign_recipients')) {
                return;
            }

            $stuckIds = DB::table('reach_email_campaigns')
                ->where('status', 'queued')
                ->whereNull('sent_at')
                ->whereNull('deleted_at')
                ->where(fn ($query) => $query
                    ->whereNull('queued_at')
                    ->orWhere('queued_at', '<', now()->subDay()))
                ->whereExists(fn ($query) => $query
                    ->selectRaw('1')
                    ->from('reach_email_campaign_recipients')
                    ->whereColumn('reach_email_campaign_recipients.reach_email_campaign_id', 'reach_email_campaigns.id'))
                ->whereNotExists(fn ($query) => $query
                    ->selectRaw('1')
                    ->from('reach_email_campaign_recipients')
                    ->whereColumn('reach_email_campaign_recipients.reach_email_campaign_id', 'reach_email_campaigns.id')
                    ->where('reach_email_campaign_recipients.status', 'pending'))
                ->pluck('id');

            foreach ($stuckIds as $campaignId) {
                $lastRecipientUpdate = DB::table('reach_email_campaign_recipients')
                    ->where('reach_email_campaign_id', $campaignId)
                    ->max('updated_at');

                $updated = DB::table('reach_email_campaigns')
                    ->where('id', $campaignId)
                    ->where('status', 'queued')
                    ->whereNull('sent_at')
                    ->update([
                        'status' => 'sent',
                        'sent_at' => $lastRecipientUpdate ?? now(),
                        'updated_at' => now(),
                    ]);

                if ($updated > 0) {
                    Log::info('Reach campaign stuck on queued was marked sent.', [
                        'campaign_id' => (int) $campaignId,
                        'sent_at' => $lastRecipientUpdate,
                    ]);
                }
            }
        } catch (\Throwable $e) {
            Log::error('Could not finish Reach campaigns stuck on queued during migrate.', [
                'error' => $e->getMessage(),
            ]);
        }
    }

    /**
     * Nothing to undo: those campaigns had finished sending.
     */
    public function down(): void
    {
    }
};
