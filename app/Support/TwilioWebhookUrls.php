<?php

namespace App\Support;

use App\Services\TwilioConfigService;

/**
 * Where Twilio sends member replies and delivery reports for this node's
 * gyms. Only the node that hosts a gym holds its SMS numbers, messages and
 * credit, and nothing passes Twilio's calls on between nodes.
 */
final class TwilioWebhookUrls
{
    /**
     * @return array{sms_url: string, status_callback: string}
     */
    public static function forThisNode(TwilioConfigService $config): array
    {
        $baseUrl = self::baseUrl($config);

        return [
            'sms_url' => $baseUrl . route('webhooks.twilio.inbound', [], false),
            'status_callback' => $baseUrl . route('webhooks.twilio.status', [], false),
        ];
    }

    public static function baseUrl(TwilioConfigService $config): string
    {
        $baseUrl = '';

        if ((string) config('cluster.node_role', 'admin') !== 'client') {
            $resolvedConfig = $config->resolveConfig();
            $baseUrl = rtrim(trim((string) ($resolvedConfig['webhook_base_url'] ?? '')), '/');
        }

        // The platform's Webhook Base URL is shared with every node and
        // points at the admin node, which has none of a client node's SMS
        // records: replies and STOPs were dropped there and failed texts were
        // never refunded. A client node gives Twilio its own address. An
        // admin node with no Webhook Base URL does too, rather than the host
        // of the request: that can be a gym's address, which redirects to the
        // gym's own domain.
        if ($baseUrl === '') {
            $baseUrl = rtrim(trim((string) config('app.url', '')), '/');
        }

        return $baseUrl !== '' ? $baseUrl : rtrim(url('/'), '/');
    }
}
