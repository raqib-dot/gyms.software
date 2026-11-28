<?php

namespace Tests\Unit;

use App\Services\ServerConnector;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ServerConnectorReplayProtectionTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        config()->set('cluster.replay.cache_store', 'array');
        config()->set('cluster.replay.ttl_seconds', 600);
        config()->set('cluster.replay.timestamp_window_seconds', 300);
        config()->set('cluster.replay.nonce_pattern', '/\A[A-Za-z0-9._:-]{16,128}\z/');
        Cache::store('array')->flush();
    }

    public function test_nonce_is_required_and_a_valid_request_can_be_used_only_once(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-1234567890abcdef';
        $signature = $this->signature($timestamp, $nonce);

        $this->assertFalse($this->verify($this->signature($timestamp, ''), $timestamp, ''));
        $this->assertTrue($this->verify($signature, $timestamp, $nonce));
        $this->assertFalse($this->verify($signature, $timestamp, $nonce));
    }

    public function test_invalid_signature_does_not_poison_the_nonce(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-abcdef1234567890';

        $this->assertFalse($this->verify(str_repeat('0', 64), $timestamp, $nonce));
        $this->assertTrue($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
    }

    public function test_the_same_nonce_is_scoped_by_node(): void
    {
        $timestamp = (string) time();
        $nonce = 'nonce-shared-12345678';
        $signature = $this->signature($timestamp, $nonce);

        $this->assertTrue($this->verify($signature, $timestamp, $nonce, 'node-a'));
        $this->assertTrue($this->verify($signature, $timestamp, $nonce, 'node-b'));
    }

    public function test_unavailable_replay_store_fails_closed(): void
    {
        config()->set('cluster.replay.cache_store', 'store-that-does-not-exist');
        $timestamp = (string) time();
        $nonce = 'nonce-store-123456789';

        $this->assertFalse($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
    }

    public function test_expired_and_future_timestamps_are_rejected(): void
    {
        foreach ([time() - 301, time() + 301] as $outsideWindow) {
            $timestamp = (string) $outsideWindow;
            $nonce = 'nonce-window-'.$outsideWindow;
            $this->assertFalse($this->verify($this->signature($timestamp, $nonce), $timestamp, $nonce));
        }
    }

    private function verify(string $signature, string $timestamp, string $nonce, string $nodeId = 'node-a'): bool
    {
        return ServerConnector::verifySignature(
            $signature,
            $timestamp,
            '{"ok":true}',
            'shared-secret',
            'POST',
            '/api/internal/example',
            $nonce,
            $nodeId,
        );
    }

    private function signature(string $timestamp, string $nonce): string
    {
        $payload = implode('.', [
            'POST',
            '/api/internal/example',
            hash('sha256', '{"ok":true}'),
            $timestamp,
            $nonce,
        ]);

        return hash_hmac('sha256', $payload, 'shared-secret');
    }
}
