<?php

namespace App\Console\Commands;

use App\Models\Gym;
use App\Models\GymSmsAddon;
use App\Services\TwilioConfigService;
use App\Services\TwilioService;
use App\Support\TwilioWebhookUrls;
use Illuminate\Console\Command;

/**
 * Gyms that bought an SMS number on a client node had it pointed at the
 * platform's shared Webhook Base URL, which is the admin node. The admin
 * node has none of their SMS records, so member replies (STOP included)
 * were dropped and failed texts were never refunded. Run this on each node
 * after deploying, and after a gym moves node, to point the numbers of the
 * gyms this node hosts back at this node. Running it again changes nothing.
 *
 * Twilio signs each call with the full address it called, and this node
 * checks that signature against the address it sees. Before the first run on
 * a node, send one signed test POST to https://<node host>/webhooks/twilio/status
 * and check it gets 204, not 403: behind Cloudflare the check only passes when
 * the leg from Cloudflare to this node is https too.
 */
class PointTwilioWebhooksHere extends Command
{
    protected $signature = 'sms:point-twilio-webhooks-here
        {--dry-run : List the numbers that would be changed without changing them}';

    protected $description = 'Point the Twilio numbers of the gyms this node hosts at this node for replies and delivery reports';

    public function handle(TwilioService $twilio, TwilioConfigService $twilioConfig): int
    {
        try {
            $urls = TwilioWebhookUrls::forThisNode($twilioConfig);
        } catch (\Throwable $e) {
            $this->error('Could not work out this node\'s address: ' . $e->getMessage());

            return self::SUCCESS;
        }

        // Twilio can only call a public https address. Pointing numbers at
        // anything else would lose every reply.
        if (!str_starts_with($urls['sms_url'], 'https://') || !str_starts_with($urls['status_callback'], 'https://')) {
            $this->error('This node\'s address is not a public https address (' . $urls['sms_url'] . '). Nothing was changed.');

            return self::SUCCESS;
        }

        // Only gyms this node hosts: a gym that moved away leaves its rows
        // here, and pointing its number back would lose its replies again.
        $gymIds = Gym::query()->hostedOnThisNode()->pluck('id')->all();
        if ($gymIds === []) {
            $this->info('This node hosts no gyms. Nothing to do.');

            return self::SUCCESS;
        }

        // Every add-on that still has a number or Messaging Service, whatever
        // its status: a paused gym keeps its number, and a STOP sent to it
        // must still reach this node.
        $addons = GymSmsAddon::query()
            ->withoutGlobalScopes()
            ->whereIn('gym_id', $gymIds)
            ->orderBy('id')
            ->get();

        $this->line('Replies: ' . $urls['sms_url']);
        $this->line('Delivery reports: ' . $urls['status_callback']);

        $changed = 0;
        $failed = 0;
        foreach ($addons as $addon) {
            $numberSid = trim((string) $addon->twilio_phone_number_sid);
            $serviceSid = trim((string) $addon->twilio_messaging_service_sid);
            if ($numberSid === '' && $serviceSid === '') {
                continue;
            }

            $label = 'gym ' . $addon->gym_id . ' (' . ($addon->twilio_phone_number ?: $serviceSid) . ')';

            if ($this->option('dry-run')) {
                $this->line('would point  ' . $label);
                $changed++;

                continue;
            }

            try {
                $twilio->updateWebhooks($numberSid, $serviceSid, $urls);
                $this->info('pointed  ' . $label);
                $changed++;
            } catch (\Throwable $e) {
                // One gym's Twilio error must not stop the rest.
                report($e);
                $this->error('FAILED  ' . $label . ': ' . $e->getMessage());
                $failed++;
            }
        }

        $this->line(($this->option('dry-run') ? 'Would point ' : 'Pointed ') . $changed . ' number(s).');

        if ($failed > 0) {
            $this->warn($failed . ' number(s) could not be changed. Run this again to retry them.');
        }

        // Never fails a deploy: every problem is listed above.
        return self::SUCCESS;
    }
}
