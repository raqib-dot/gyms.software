<?php

namespace App\Http\Middleware;

use App\Services\MailcowInboundSettingsService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateMailcowInboundWebhook
{
    public function __construct(
        private readonly MailcowInboundSettingsService $settings,
    ) {
    }

    public function handle(Request $request, Closure $next): Response
    {
        if (! $this->settings->mailcowActive()) {
            return response()->json([
                'success' => false,
                'message' => 'Mailcow inbound is not the active inbound mail provider.',
            ], 503);
        }

        $secret = $this->settings->webhookSecret();
        if ($secret === '') {
            return response()->json([
                'success' => false,
                'message' => 'Mailcow inbound webhook secret is not configured.',
            ], 503);
        }

        $timestamp = trim((string) $request->header('X-Mailcow-Inbound-Timestamp', ''));
        $signature = trim((string) $request->header('X-Mailcow-Inbound-Signature', ''));

        if ($timestamp === '' || $signature === '') {
            return response()->json([
                'success' => false,
                'message' => 'Missing Mailcow inbound signature headers.',
            ], 401);
        }

        if (abs(time() - (int) $timestamp) > 300) {
            return response()->json([
                'success' => false,
                'message' => 'Mailcow inbound signature timestamp drift exceeds 5 minutes.',
            ], 403);
        }

        $body = (string) $request->getContent();
        $bodyHash = hash('sha256', $body);
        $path = '/'.ltrim($request->path(), '/');
        $payload = implode('.', [strtoupper($request->method()), $path, $bodyHash, $timestamp]);
        $expected = hash_hmac('sha256', $payload, $secret);

        if (! hash_equals($expected, $signature)) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid Mailcow inbound signature.',
            ], 403);
        }

        return $next($request);
    }
}
