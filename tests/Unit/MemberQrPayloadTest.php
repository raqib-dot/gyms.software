<?php

namespace Tests\Unit;

use App\Support\MemberQrPayload;
use PHPUnit\Framework\Attributes\Test;
use Tests\TestCase;

class MemberQrPayloadTest extends TestCase
{
    #[Test]
    public function decode_accepts_common_scanner_format_variants(): void
    {
        $payload = MemberQrPayload::build(
            memberId: 101,
            gymId: 202,
            generatedAt: 1700000000,
        );

        $variants = [
            'plain' => $payload,
            // OCR/camera tooling can inject whitespace/newlines.
            'with_whitespace' => chunk_split($payload, 14, " \n"),
            // Some clients URL-encode before transport.
            'urlencoded' => rawurlencode($payload),
        ];

        foreach ($variants as $variantName => $variantValue) {
            $decoded = MemberQrPayload::decode($variantValue);

            $this->assertIsArray($decoded, "Failed variant: {$variantName}");
            $this->assertSame(101, $decoded['member_id'] ?? null, "Wrong member_id for {$variantName}");
            $this->assertSame(202, $decoded['gym_id'] ?? null, "Wrong gym_id for {$variantName}");
            $this->assertSame(1700000000, $decoded['generated_at'] ?? null, "Wrong generated_at for {$variantName}");
            $this->assertNotEmpty($decoded['token_id'] ?? '', "Missing token_id for {$variantName}");
        }
    }

    #[Test]
    public function decode_rejects_tampered_signed_payload(): void
    {
        $payload = MemberQrPayload::build(
            memberId: 111,
            gymId: 222,
            generatedAt: 1700000000,
        );

        $parts = explode('.', $payload);
        $this->assertCount(5, $parts);
        $parts[1] = 'zzz'; // Modify member-id part while keeping original signature.
        $tampered = implode('.', $parts);

        $this->assertNull(MemberQrPayload::decode($tampered));
    }

    #[Test]
    public function decode_supports_previous_signed_json_payload_format(): void
    {
        $legacyPayload = $this->buildLegacySignedPayload(
            memberId: 321,
            gymId: 654,
            generatedAt: 1700000100,
            tokenId: 'legacy-token-id',
        );

        $decoded = MemberQrPayload::decode($legacyPayload);

        $this->assertIsArray($decoded);
        $this->assertSame(321, $decoded['member_id'] ?? null);
        $this->assertSame(654, $decoded['gym_id'] ?? null);
        $this->assertSame(1700000100, $decoded['generated_at'] ?? null);
        $this->assertSame('legacy-token-id', $decoded['token_id'] ?? null);
    }

    private function buildLegacySignedPayload(int $memberId, int $gymId, int $generatedAt, string $tokenId): string
    {
        $signatureMessage = implode('.', [$memberId, $gymId, $generatedAt, $tokenId]);
        $signature = hash_hmac('sha256', $signatureMessage, $this->resolveSigningKey());

        return base64_encode((string) json_encode([
            'member_id' => $memberId,
            'gym_id' => $gymId,
            'generated_at' => $generatedAt,
            'token_id' => $tokenId,
            'signature' => $signature,
        ], JSON_UNESCAPED_SLASHES));
    }

    private function resolveSigningKey(): string
    {
        $key = (string) config('kiosk.qr_signature_key', '');
        if ($key === '') {
            $key = (string) config('app.key', '');
        }

        if (\Illuminate\Support\Str::startsWith($key, 'base64:')) {
            $decoded = base64_decode(substr($key, 7), true);
            if (is_string($decoded) && $decoded !== '') {
                return $decoded;
            }
        }

        return $key;
    }
}
