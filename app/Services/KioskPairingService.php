<?php

namespace App\Services;

use App\Models\KioskLink;
use App\Models\KioskPairing;
use App\Support\Kiosk\PairingWords;
use Illuminate\Support\Str;

/**
 * Pairs a freshly installed kiosk app with a gym's terminal licence without
 * anyone typing a URL or secret on the kiosk.
 *
 *   1. The kiosk asks the platform for a key (start) and shows the three words.
 *   2. Staff type the words into their gym's Terminals page; the gym's node
 *      hands the platform the kiosk entry URL + secret for that licence (claim).
 *   3. The kiosk, polling with its private poll token, receives them (poll)
 *      and connects itself.
 *
 * All of this lives on the admin node (gyms.software) so a kiosk only ever
 * needs to know one address, whatever node or custom domain its gym is on.
 */
class KioskPairingService
{
    public const TTL_MINUTES = 15;

    public const POLL_INTERVAL_SECONDS = 3;

    public const RESULT_OK = 'ok';

    public const RESULT_NOT_FOUND = 'not_found';

    public const RESULT_EXPIRED = 'expired';

    public const RESULT_ALREADY_CLAIMED = 'already_claimed';

    public const RESULT_TYPE_MISMATCH = 'type_mismatch';

    /**
     * @param  array<string, mixed>  $device
     * @return array{code: string, display: string, poll_token: string, expires_at: string, poll_interval_seconds: int}
     */
    public function start(string $kioskType, array $device = []): array
    {
        $kioskType = $this->normalizeType($kioskType) ?? KioskLink::TYPE_CHECK_IN;
        $pollToken = Str::random(48);

        // A live code must be unique; retry on the (very unlikely) collision.
        for ($attempt = 0; $attempt < 10; $attempt++) {
            $code = PairingWords::generate();
            if (KioskPairing::query()->where('code', $code)->live()->exists()) {
                continue;
            }

            $pairing = KioskPairing::query()->create([
                'code' => $code,
                'poll_token_hash' => hash('sha256', $pollToken),
                'kiosk_type' => $kioskType,
                'device' => $this->sanitizeDevice($device),
                'status' => KioskPairing::STATUS_PENDING,
                'expires_at' => now()->addMinutes(self::TTL_MINUTES),
            ]);

            return [
                'code' => $pairing->code,
                'display' => PairingWords::display($pairing->code),
                'poll_token' => $pollToken,
                'expires_at' => $pairing->expires_at->toIso8601String(),
                'poll_interval_seconds' => self::POLL_INTERVAL_SECONDS,
            ];
        }

        throw new \RuntimeException('Could not allocate a kiosk pairing code.');
    }

    /**
     * @return array{status: string, expires_at?: string, kiosk?: array{url: string, secret: string, type: string, gym_name?: string}}
     */
    public function poll(string $code, string $pollToken): array
    {
        $code = PairingWords::normalize($code);
        $pairing = $code === null ? null : KioskPairing::query()->where('code', $code)->latest('id')->first();

        if (! $pairing || ! $pairing->pollTokenMatches($pollToken)) {
            return ['status' => self::RESULT_NOT_FOUND];
        }

        if ($pairing->isExpired()) {
            if ($pairing->status !== KioskPairing::STATUS_EXPIRED) {
                $pairing->forceFill(['status' => KioskPairing::STATUS_EXPIRED])->save();
            }

            return ['status' => self::RESULT_EXPIRED];
        }

        $pairing->forceFill(['last_polled_at' => now()]);

        if ($pairing->status === KioskPairing::STATUS_PENDING) {
            $pairing->save();

            return [
                'status' => KioskPairing::STATUS_PENDING,
                'expires_at' => $pairing->expires_at->toIso8601String(),
            ];
        }

        // Claimed (or already delivered once): hand the kiosk its credentials.
        // Delivered repeatedly until expiry so a dropped response is harmless.
        $payload = $pairing->payload();
        if ($payload === null) {
            $pairing->save();

            return ['status' => self::RESULT_NOT_FOUND];
        }

        if ($pairing->consumed_at === null) {
            $pairing->forceFill(['status' => KioskPairing::STATUS_CONSUMED, 'consumed_at' => now()]);
        }
        $pairing->save();

        return [
            'status' => KioskPairing::STATUS_CLAIMED,
            'kiosk' => $payload,
        ];
    }

    /**
     * Called on the admin node when a gym links a kiosk to one of its licences.
     *
     * @param  array{gym_id?: int|null, gym_uuid?: string|null, gym_name?: string|null, kiosk_link_id?: int|null, kiosk_type: string, url: string, secret: string}  $attrs
     * @return array{result: string, message: string, pairing?: KioskPairing}
     */
    public function claim(string $code, array $attrs): array
    {
        $normalized = PairingWords::normalize($code);
        if ($normalized === null) {
            return ['result' => self::RESULT_NOT_FOUND, 'message' => 'That is not a kiosk key. Check the three words shown on the kiosk.'];
        }

        $pairing = KioskPairing::query()->where('code', $normalized)->latest('id')->first();
        if (! $pairing) {
            return ['result' => self::RESULT_NOT_FOUND, 'message' => 'No kiosk is showing that key. Check the words and try again.'];
        }

        if ($pairing->isExpired()) {
            return ['result' => self::RESULT_EXPIRED, 'message' => 'That kiosk key has expired. Tap "New key" on the kiosk and enter the new one.'];
        }

        if ($pairing->status !== KioskPairing::STATUS_PENDING) {
            return ['result' => self::RESULT_ALREADY_CLAIMED, 'message' => 'That kiosk has already been linked.'];
        }

        $requestedType = $this->normalizeType((string) ($attrs['kiosk_type'] ?? ''));
        if ($requestedType !== null && $pairing->kiosk_type !== $requestedType) {
            return [
                'result' => self::RESULT_TYPE_MISMATCH,
                'message' => sprintf(
                    'That kiosk is running the %s app, so link it from a %s licence.',
                    KioskLink::typeLabel($pairing->kiosk_type),
                    KioskLink::typeLabel($pairing->kiosk_type)
                ),
            ];
        }

        $url = trim((string) ($attrs['url'] ?? ''));
        $secret = trim((string) ($attrs['secret'] ?? ''));
        if ($url === '' || $secret === '') {
            return ['result' => self::RESULT_NOT_FOUND, 'message' => 'This licence has no terminal URL or secret to hand to the kiosk.'];
        }

        $relay = is_array($attrs['relay'] ?? null) ? $this->sanitizeRelay($attrs['relay']) : null;

        $pairing->storePayload(array_filter([
            'url' => $url,
            'secret' => $secret,
            'type' => $pairing->kiosk_type,
            'gym_name' => trim((string) ($attrs['gym_name'] ?? '')) ?: null,
            // Turnstile relay settings configured on the Terminals page, so the
            // kiosk needs nothing typed into it for the door either.
            'relay' => $relay,
        ], static fn ($value) => $value !== null));

        $pairing->forceFill([
            'status' => KioskPairing::STATUS_CLAIMED,
            'gym_id' => isset($attrs['gym_id']) ? (int) $attrs['gym_id'] : null,
            'gym_uuid' => isset($attrs['gym_uuid']) ? (string) $attrs['gym_uuid'] : null,
            'kiosk_link_id' => isset($attrs['kiosk_link_id']) ? (int) $attrs['kiosk_link_id'] : null,
            'claimed_at' => now(),
            // Give the kiosk a fresh window to collect its credentials.
            'expires_at' => now()->addMinutes(self::TTL_MINUTES),
        ])->save();

        return ['result' => self::RESULT_OK, 'message' => 'Kiosk linked. It will connect itself in a few seconds.', 'pairing' => $pairing];
    }

    public function normalizeType(string $type): ?string
    {
        $type = strtolower(trim($type));
        $aliases = [
            'checkin' => KioskLink::TYPE_CHECK_IN,
            'check-in' => KioskLink::TYPE_CHECK_IN,
            'signin' => KioskLink::TYPE_CHECK_IN,
            'checkout' => KioskLink::TYPE_CHECK_OUT,
            'check-out' => KioskLink::TYPE_CHECK_OUT,
        ];
        $type = $aliases[$type] ?? $type;

        return in_array($type, KioskLink::validTypes(), true) ? $type : null;
    }

    /**
     * The subset of the gym's turnstile relay settings a kiosk needs, with the
     * kiosk's own terminal id. Null when the gym has no relay gateway set.
     *
     * @param  array<string, mixed>  $relay
     * @return array{gateway_url: string, gateway_token: string, device_id: string, topic_prefix: string, channel: int, pulse_ms: int, contact_mode: string}|null
     */
    private function sanitizeRelay(array $relay): ?array
    {
        $gatewayUrl = trim((string) ($relay['gateway_url'] ?? ''));
        if ($gatewayUrl === '') {
            return null;
        }

        return [
            'gateway_url' => Str::limit($gatewayUrl, 255, ''),
            'gateway_token' => Str::limit(trim((string) ($relay['gateway_token'] ?? '')), 500, ''),
            'device_id' => Str::limit(trim((string) ($relay['device_id'] ?? '')), 120, ''),
            'topic_prefix' => Str::limit(trim((string) ($relay['topic_prefix'] ?? '')), 255, ''),
            'channel' => max(1, (int) ($relay['channel'] ?? 1)),
            'pulse_ms' => max(100, (int) ($relay['pulse_ms'] ?? 1000)),
            'contact_mode' => in_array($relay['contact_mode'] ?? null, ['normally_open', 'normally_closed'], true)
                ? (string) $relay['contact_mode']
                : 'normally_open',
        ];
    }

    /**
     * @param  array<string, mixed>  $device
     * @return array<string, string>
     */
    private function sanitizeDevice(array $device): array
    {
        $clean = [];
        foreach (['model', 'manufacturer', 'serial', 'android_version', 'app_version', 'app_id'] as $key) {
            $value = $device[$key] ?? null;
            if (is_scalar($value) && trim((string) $value) !== '') {
                $clean[$key] = Str::limit(trim((string) $value), 120, '');
            }
        }

        return $clean;
    }
}
