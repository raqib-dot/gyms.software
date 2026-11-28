<?php

namespace App\Support;

class MemberQrPayload
{
    private const COMPACT_PREFIX = 'm1';
    private const COMPACT_TAG_BYTES = 16;

    /**
     * Build a signed member QR payload.
     */
    public static function build(int $memberId, int $gymId, ?int $generatedAt = null): string
    {
        $generatedAt ??= now()->timestamp;

        // Compact format keeps QR density low for faster scanner acquisition while
        // preserving HMAC authenticity.
        $signature = self::compactSignature($memberId, $gymId, $generatedAt);

        return implode('.', [
            self::COMPACT_PREFIX,
            self::encodeBase36($memberId),
            self::encodeBase36($gymId),
            self::encodeBase36($generatedAt),
            $signature,
        ]);
    }

    /**
     * Decode and validate a member QR payload.
     *
     * @return array{member_id:int,gym_id:int,generated_at:int,token_id:string,is_signed:bool}|null
     */
    public static function decode(string $encodedPayload): ?array
    {
        $decoded = self::decodeCompactFormat($encodedPayload)
            ?? self::decodeLegacySignedJsonFormat($encodedPayload);

        if ($decoded === null || self::replacedSince($decoded['member_id'], $decoded['gym_id'], $decoded['generated_at'])) {
            return null;
        }

        return $decoded;
    }

    /**
     * Whether staff pressed "Generate New QR" for this member after this code
     * was made. Codes are signed, not stored, so this is the only way an old
     * one stops working: a lost card or a shared screenshot kept opening the
     * door and the till otherwise. Checked here so every place that reads a
     * code (check-in, sign-out, the till) refuses it the same way.
     *
     * This is one small query on every code read. Fine for a scan at the
     * door or the till; anything that reads codes in a loop pays it each time.
     */
    private static function replacedSince(int $memberId, int $gymId, int $generatedAt): bool
    {
        try {
            $validFrom = (int) \App\Models\User::query()
                ->withoutGlobalScopes()
                ->whereKey($memberId)
                ->where('gym_id', $gymId)
                ->value('qr_codes_valid_from');
        } catch (\Illuminate\Database\QueryException $e) {
            // Most likely the column is not there yet (a deploy between code
            // and migration), so the code is let through as it was before.
            // Logged, because a replaced code let in this way cannot be told
            // apart from a good one afterwards.
            \Illuminate\Support\Facades\Log::warning('Could not check whether a member QR code was replaced, so it was accepted.', [
                'member_id' => $memberId,
                'gym_id' => $gymId,
                'error' => $e->getMessage(),
            ]);

            return false;
        }

        return $validFrom > 0 && $generatedAt < $validFrom;
    }

    /**
     * Mark every code made for this member before now as replaced, and
     * return the time new codes must carry to be accepted.
     */
    public static function replaceCodesFor(\App\Models\User $member): int
    {
        $now = now()->timestamp;

        $member->forceFill(['qr_codes_valid_from' => $now])->save();

        return $now;
    }

    /**
     * Decode legacy base64(JSON) signed payloads generated before compact format.
     *
     * @return array{member_id:int,gym_id:int,generated_at:int,token_id:string,is_signed:bool}|null
     */
    private static function decodeLegacySignedJsonFormat(string $encodedPayload): ?array
    {
        $decodedRaw = self::decodePayloadBase64($encodedPayload);
        if (!is_string($decodedRaw) || $decodedRaw === '') {
            return null;
        }

        $payload = json_decode($decodedRaw, true);
        if (!is_array($payload)) {
            return null;
        }

        $memberId = (int) ($payload['member_id'] ?? 0);
        $gymId = (int) ($payload['gym_id'] ?? 0);
        $generatedAt = (int) ($payload['generated_at'] ?? 0);

        if ($memberId <= 0 || $gymId <= 0 || $generatedAt <= 0) {
            return null;
        }

        $tokenId = isset($payload['token_id']) ? trim((string) $payload['token_id']) : '';
        $signature = isset($payload['signature']) ? trim((string) $payload['signature']) : '';

        if ($tokenId === '' || $signature === '') {
            return null;
        }

        $expected = self::signatureFor([
            'member_id' => $memberId,
            'gym_id' => $gymId,
            'generated_at' => $generatedAt,
            'token_id' => $tokenId,
        ]);

        if (!hash_equals($expected, $signature)) {
            return null;
        }

        return [
            'member_id' => $memberId,
            'gym_id' => $gymId,
            'generated_at' => $generatedAt,
            'token_id' => $tokenId,
            'is_signed' => true,
        ];
    }

    /**
     * Decode compact signed format `m1.<member>.<gym>.<generated_at>.<tag>`.
     *
     * @return array{member_id:int,gym_id:int,generated_at:int,token_id:string,is_signed:bool}|null
     */
    private static function decodeCompactFormat(string $encodedPayload): ?array
    {
        $attempts = [trim($encodedPayload)];

        if (str_contains($encodedPayload, '%')) {
            $decodedUrl = trim(rawurldecode($encodedPayload));
            if ($decodedUrl !== '' && $decodedUrl !== trim($encodedPayload)) {
                $attempts[] = $decodedUrl;
            }
        }

        foreach ($attempts as $candidate) {
            if ($candidate === '') {
                continue;
            }

            $candidate = preg_replace('/\s+/', '', $candidate) ?? $candidate;
            $parts = explode('.', $candidate);
            if (count($parts) !== 5 || $parts[0] !== self::COMPACT_PREFIX) {
                continue;
            }

            [$prefix, $memberPart, $gymPart, $generatedPart, $signature] = $parts;
            unset($prefix);

            $memberId = self::decodeBase36($memberPart);
            $gymId = self::decodeBase36($gymPart);
            $generatedAt = self::decodeBase36($generatedPart);
            $normalizedSignature = trim((string) $signature);

            if ($memberId <= 0 || $gymId <= 0 || $generatedAt <= 0 || $normalizedSignature === '') {
                continue;
            }

            $expected = self::compactSignature($memberId, $gymId, $generatedAt);
            if (!hash_equals($expected, $normalizedSignature)) {
                continue;
            }

            return [
                'member_id' => $memberId,
                'gym_id' => $gymId,
                'generated_at' => $generatedAt,
                // Keep a token_id-like value for uniform downstream logging/typing.
                'token_id' => $normalizedSignature,
                'is_signed' => true,
            ];
        }

        return null;
    }

    private static function decodePayloadBase64(string $encodedPayload): ?string
    {
        $attempts = [$encodedPayload];

        // Some QR scanners return URL-encoded content (for example `%2B` for `+`).
        if (str_contains($encodedPayload, '%')) {
            $decodedUrl = rawurldecode($encodedPayload);
            if ($decodedUrl !== $encodedPayload) {
                $attempts[] = $decodedUrl;
            }
        }

        foreach ($attempts as $candidate) {
            $normalized = trim($candidate);
            if ($normalized === '') {
                continue;
            }

            // Tolerate scanner formatting artifacts while keeping signature validation strict.
            $normalized = preg_replace('/\s+/', '', $normalized) ?? $normalized;
            $normalized = strtr($normalized, '-_', '+/');

            $padding = strlen($normalized) % 4;
            if ($padding !== 0) {
                $normalized .= str_repeat('=', 4 - $padding);
            }

            $decodedRaw = base64_decode($normalized, true);
            if (is_string($decodedRaw) && $decodedRaw !== '') {
                return $decodedRaw;
            }
        }

        return null;
    }

    /**
     * Build deterministic signature from payload core fields.
     *
     * @param  array{member_id:int,gym_id:int,generated_at:int,token_id:string}  $payload
     */
    private static function signatureFor(array $payload): string
    {
        $message = implode('.', [
            (int) $payload['member_id'],
            (int) $payload['gym_id'],
            (int) $payload['generated_at'],
            (string) $payload['token_id'],
        ]);

        return hash_hmac('sha256', $message, self::resolveSigningKey());
    }

    private static function compactSignature(int $memberId, int $gymId, int $generatedAt): string
    {
        $message = implode('|', [
            self::COMPACT_PREFIX,
            $memberId,
            $gymId,
            $generatedAt,
        ]);

        $fullMac = hash_hmac('sha256', $message, self::resolveSigningKey(), true);
        $tag = substr($fullMac, 0, self::COMPACT_TAG_BYTES);

        return rtrim(strtr(base64_encode($tag), '+/', '-_'), '=');
    }

    private static function encodeBase36(int $value): string
    {
        return strtolower(base_convert((string) $value, 10, 36));
    }

    private static function decodeBase36(string $value): int
    {
        $normalized = strtolower(trim($value));
        if ($normalized === '' || preg_match('/^[0-9a-z]+$/', $normalized) !== 1) {
            return 0;
        }

        return (int) base_convert($normalized, 36, 10);
    }

    private static function resolveSigningKey(): string
    {
        $key = (string) config('kiosk.qr_signature_key', '');
        if ($key === '') {
            $key = (string) config('app.key', '');
        }

        if (\Illuminate\Support\Str::startsWith($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                $key = $decoded;
            }
        }

        // On the PC in a gym, only a code that PC made may be honoured. A
        // code names the member by row id, and ids are not shared between
        // the gym's server and the PC: the server's member 123 is somebody
        // else on the PC. So the PC signs with a key of its own, and a code
        // from the server is refused even if somebody copies the server's
        // key onto the PC, instead of signing in the wrong member.
        if (app(\App\Services\Offline\OfflineMode::class)->isHub()) {
            return hash_hmac('sha256', 'offline-hub-member-qr', $key, true);
        }

        return $key;
    }
}
