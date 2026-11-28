<?php

namespace Tests\Unit;

use App\Services\HostAddressResolver;
use App\Services\TurnstileTargetPolicy;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class TurnstileTargetPolicyTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        config()->set('turnstile.network.direct_allowed_cidrs', ['10.0.0.0/8']);
        config()->set('turnstile.network.direct_allowed_ports', [80, 443]);
        config()->set('turnstile.network.relay_allowed_origins', [
            'http://127.0.0.1:8787',
            'http://relay.example.test',
        ]);
        config()->set('turnstile.network.relay_allowed_cidrs', ['10.0.0.0/8']);
        config()->set('turnstile.network.relay_allowed_ports', [80, 443, 8787]);
    }

    public function test_approved_direct_and_exact_loopback_relay_targets_are_normalized(): void
    {
        $policy = $this->policy(['10.20.30.40']);
        $this->assertSame('http://10.20.30.40/api/unlock', $policy->directUrl('10.20.30.40', '/api/unlock'));
        $this->assertSame('http://127.0.0.1:8787/unlock', $policy->relayUrl('http://127.0.0.1:8787', '/unlock'));
    }

    #[DataProvider('forbiddenTargets')]
    public function test_forbidden_targets_are_rejected(string $kind, string $target): void
    {
        $policy = $this->policy(['10.20.30.40']);
        $this->expectException(InvalidArgumentException::class);

        $kind === 'direct'
            ? $policy->directUrl($target, '/api/unlock')
            : $policy->relayUrl($target, '/unlock');
    }

    public static function forbiddenTargets(): array
    {
        return [
            'metadata' => ['direct', '169.254.169.254'],
            'mapped metadata' => ['direct', '[::ffff:169.254.169.254]'],
            'provider metadata' => ['direct', '100.100.100.200'],
            'direct loopback' => ['direct', '127.0.0.1'],
            'direct port' => ['direct', '10.20.30.40:8080'],
            'file scheme' => ['relay', 'file:///etc/passwd'],
            'credentials' => ['relay', 'http://user:pass@example.test'],
            'relay port' => ['relay', 'http://10.20.30.40:8080'],
        ];
    }

    public function test_all_hostname_answers_are_revalidated(): void
    {
        $policy = $this->policy(['10.20.30.40', '169.254.10.20']);
        $this->expectException(InvalidArgumentException::class);
        $policy->relayUrl('http://relay.example.test', '/unlock');
    }

    private function policy(array $addresses): TurnstileTargetPolicy
    {
        $resolver = $this->createMock(HostAddressResolver::class);
        $resolver->method('resolve')->willReturn($addresses);

        return new TurnstileTargetPolicy($resolver);
    }
}
