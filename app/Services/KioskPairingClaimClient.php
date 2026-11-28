<?php

namespace App\Services;

use App\Models\Gym;
use App\Models\KioskLink;
use Illuminate\Support\Facades\Log;

/**
 * The gym side of kiosk pairing. The Terminals page runs on whichever node
 * hosts the gym; the pairing record lives on the admin node (gyms.software).
 * On the admin node the claim is applied directly, on a client node it is
 * relayed over the signed internal API.
 */
class KioskPairingClaimClient
{
    public function __construct(
        private readonly ServerConnector $serverConnector,
        private readonly KioskPairingService $pairings,
    ) {}

    /**
     * @param  array<string, mixed>|null  $relay  Turnstile relay settings for this kiosk (see KioskPairingService::sanitizeRelay).
     * @return array{ok: bool, result: string, message: string}
     */
    public function claim(Gym $gym, KioskLink $link, string $code, string $entryUrl, string $secret, ?array $relay = null): array
    {
        $attrs = [
            'gym_id' => (int) $gym->id,
            'gym_uuid' => (string) ($gym->uuid ?? ''),
            'gym_name' => (string) $gym->name,
            'kiosk_link_id' => (int) $link->id,
            'kiosk_type' => (string) $link->type,
            'url' => $entryUrl,
            'secret' => $secret,
            'relay' => $relay,
        ];

        if ($this->isAdminNode()) {
            $result = $this->pairings->claim($code, $attrs);

            return [
                'ok' => $result['result'] === KioskPairingService::RESULT_OK,
                'result' => $result['result'],
                'message' => $result['message'],
            ];
        }

        try {
            $response = $this->serverConnector
                ->toAdmin()
                ->timeout(15)
                ->post('/api/internal/kiosk-pairings/claim', ['code' => $code] + $attrs);
        } catch (\Throwable $e) {
            Log::warning('Kiosk pairing claim could not reach the admin node', [
                'gym_id' => $gym->id,
                'message' => $e->getMessage(),
            ]);

            return [
                'ok' => false,
                'result' => 'unreachable',
                'message' => 'Could not reach Gyms.Software to link the kiosk. Please try again in a moment.',
            ];
        }

        $result = (string) ($response->json('result') ?? '');
        $message = (string) ($response->json('message') ?? '');

        if (! $response->successful() || $result === '') {
            Log::warning('Kiosk pairing claim rejected by the admin node', [
                'gym_id' => $gym->id,
                'status' => $response->status(),
                'body' => mb_substr((string) $response->body(), 0, 500),
            ]);

            return [
                'ok' => false,
                'result' => 'error',
                'message' => $message !== '' ? $message : 'Gyms.Software could not link the kiosk right now. Please try again.',
            ];
        }

        return [
            'ok' => $result === KioskPairingService::RESULT_OK,
            'result' => $result,
            'message' => $message,
        ];
    }

    private function isAdminNode(): bool
    {
        return (string) config('cluster.node_role', 'admin') === 'admin';
    }
}
