<?php

namespace App\Listeners;

use App\Mail\Transport\ClusterRelayTransport;
use App\Services\EmailNotificationSettingsService;
use Illuminate\Mail\Events\MessageSending;
use Illuminate\Support\Facades\Log;

/**
 * Cancels outbound email that the Software Admin has switched off on
 * System Settings → Email: either the whole outbound service, or one
 * notification category (welcome emails, payment receipts, marketing...).
 *
 * Returning false from a MessageSending listener makes the mailer skip
 * the send without raising an error, so callers are not disrupted.
 */
class EnforceEmailNotificationSettings
{
    public function __construct(
        private readonly EmailNotificationSettingsService $settings,
    ) {
    }

    public function handle(MessageSending $event): ?bool
    {
        if ($this->settings->outboundDisabled()) {
            Log::info('Outbound email skipped: the email service is disabled in System Settings → Email.');

            return false;
        }

        $data = is_array($event->data) ? $event->data : [];
        $sourceClass = EmailNotificationSettingsService::sourceClassFromMailData($data);

        $category = $this->settings->categoryForClass($sourceClass);
        if ($category !== null && ! $this->settings->enabled($category)) {
            Log::info('Outbound email skipped: its notification category is switched off.', [
                'category' => $category,
                'source_class' => $sourceClass,
            ]);

            return false;
        }

        // On a client node the switches live on the admin node, not here, so
        // the relay tells the admin which class this is and it checks there.
        ClusterRelayTransport::rememberSourceClass($event->message, $sourceClass);

        return null;
    }
}
