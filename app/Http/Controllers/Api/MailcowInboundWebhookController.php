<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\ReachInboundEmailIngestService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class MailcowInboundWebhookController extends Controller
{
    public function store(Request $request, ReachInboundEmailIngestService $ingest): JsonResponse
    {
        $validated = $request->validate([
            'provider_message_id' => ['nullable', 'string', 'max:255'],
            'raw_mime' => ['nullable', 'string'],
            'raw_mime_base64' => ['nullable', 'string'],
            'mail' => ['nullable', 'array'],
            'mail.source' => ['nullable', 'string', 'max:255'],
            'mail.destination' => ['nullable', 'array'],
            'mail.destination.*' => ['required', 'email:rfc'],
            'source_node_uuid' => ['nullable', 'string', 'max:255'],
        ]);

        $rawMime = (string) ($validated['raw_mime'] ?? '');
        if ($rawMime === '' && trim((string) ($validated['raw_mime_base64'] ?? '')) !== '') {
            $decoded = base64_decode((string) $validated['raw_mime_base64'], true);
            $rawMime = is_string($decoded) ? $decoded : '';
        }

        if ($rawMime === '') {
            return response()->json([
                'success' => false,
                'message' => 'A raw MIME message is required.',
            ], 422);
        }

        $result = $ingest->ingest($rawMime, [
            'provider_message_id' => $validated['provider_message_id'] ?? null,
            'mail' => $validated['mail'] ?? null,
            'source_node_uuid' => $validated['source_node_uuid'] ?? null,
        ]);

        if (! $result['queued']) {
            return response()->json([
                'success' => true,
                'queued' => false,
                'message' => $result['message'],
            ]);
        }

        return response()->json([
            'success' => true,
            'queued' => true,
            'ingress_event_uuid' => $result['event']->uuid,
        ]);
    }
}
