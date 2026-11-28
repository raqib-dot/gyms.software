<?php

namespace App\Services;

use InvalidArgumentException;
use Symfony\Component\HttpFoundation\IpUtils;

class TurnstileTargetPolicy
{
    private const ALWAYS_BLOCKED = [
        '0.0.0.0/8',
        '127.0.0.0/8',
        '169.254.0.0/16',
        '224.0.0.0/4',
        '100.100.100.200/32',
        '::/128',
        '::1/128',
        'fe80::/10',
        'ff00::/8',
        'fd00:ec2::254/128',
    ];

    public function __construct(private readonly HostAddressResolver $resolver) {}

    public function directUrl(string $target, string $endpoint): string
    {
        $this->assertRelativeEndpoint($endpoint);
        $parts = $this->parseAuthority('http://'.$target);
        $ip = $this->policyIp($parts['host']);

        if (filter_var($ip, FILTER_VALIDATE_IP) === false) {
            throw new InvalidArgumentException('Direct turnstile targets must use an IP literal.');
        }

        if ($this->isAlwaysBlocked($ip)) {
            throw new InvalidArgumentException('The direct turnstile target is always blocked.');
        }

        if (! $this->inAnyCidr($ip, $this->configuredList('turnstile.network.direct_allowed_cidrs'))) {
            throw new InvalidArgumentException('The direct turnstile target is outside approved networks.');
        }

        if (! $this->portAllowed($parts['port'], 'turnstile.network.direct_allowed_ports')) {
            throw new InvalidArgumentException('The direct turnstile port is not approved.');
        }

        return $this->origin('http', $ip, $parts['port']).$endpoint;
    }

    public function relayUrl(string $baseUrl, string $endpoint): string
    {
        $this->assertRelativeEndpoint($endpoint);
        $parts = $this->parseAuthority($baseUrl, true);
        $origin = $this->origin($parts['scheme'], $parts['host'], $parts['port']);
        $exact = in_array($origin, $this->configuredOrigins(), true);
        $ip = $this->policyIp($parts['host']);
        $isIp = filter_var($ip, FILTER_VALIDATE_IP) !== false;

        if ($exact) {
            if ($isIp) {
                if ($this->isAlwaysBlocked($ip) && ! $this->isLoopback($ip)) {
                    throw new InvalidArgumentException('The relay target is always blocked.');
                }
            } else {
                $this->assertSafeHostnameAnswers($parts['host']);
            }

            return $origin.$endpoint;
        }

        if (! $isIp) {
            throw new InvalidArgumentException('The relay origin is not approved.');
        }

        if ($this->isAlwaysBlocked($ip)) {
            throw new InvalidArgumentException('The relay target is always blocked.');
        }

        if (! $this->inAnyCidr($ip, $this->configuredList('turnstile.network.relay_allowed_cidrs'))) {
            throw new InvalidArgumentException('The relay target is outside approved networks.');
        }

        if (! $this->portAllowed($parts['port'], 'turnstile.network.relay_allowed_ports')) {
            throw new InvalidArgumentException('The relay port is not approved.');
        }

        return $this->origin($parts['scheme'], $ip, $parts['port']).$endpoint;
    }

    /** @return array{scheme:string,host:string,port:int} */
    private function parseAuthority(string $url, bool $requireExplicitScheme = false): array
    {
        if ($requireExplicitScheme && str_starts_with($url, '//')) {
            throw new InvalidArgumentException('Protocol-relative relay URLs are not allowed.');
        }

        $parts = parse_url($url);
        if (! is_array($parts)) {
            throw new InvalidArgumentException('The turnstile target is not a valid URL authority.');
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (! in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException('Only HTTP and HTTPS turnstile targets are allowed.');
        }

        if (
            isset($parts['user'])
            || isset($parts['pass'])
            || isset($parts['query'])
            || isset($parts['fragment'])
            || (isset($parts['path']) && $parts['path'] !== '' && $parts['path'] !== '/')
        ) {
            throw new InvalidArgumentException('Turnstile targets must contain only an origin.');
        }

        $host = strtolower(trim((string) ($parts['host'] ?? ''), '[]'));
        if ($host === '') {
            throw new InvalidArgumentException('The turnstile target host is required.');
        }

        $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('The turnstile target port is invalid.');
        }

        return ['scheme' => $scheme, 'host' => $host, 'port' => $port];
    }

    private function assertSafeHostnameAnswers(string $host): void
    {
        $addresses = $this->resolver->resolve($host);
        if ($addresses === []) {
            throw new InvalidArgumentException('The relay hostname did not resolve.');
        }

        foreach ($addresses as $address) {
            $ip = $this->policyIp($address);
            if (filter_var($ip, FILTER_VALIDATE_IP) === false || $this->isAlwaysBlocked($ip)) {
                throw new InvalidArgumentException('The relay hostname resolved to a forbidden address.');
            }
        }
    }

    private function assertRelativeEndpoint(string $endpoint): void
    {
        if (! str_starts_with($endpoint, '/') || str_starts_with($endpoint, '//')) {
            throw new InvalidArgumentException('The turnstile endpoint must be a relative path.');
        }
    }

    private function origin(string $scheme, string $host, int $port): string
    {
        $host = $this->policyIp($host);
        $formattedHost = str_contains($host, ':') ? '['.$host.']' : strtolower($host);
        $defaultPort = $scheme === 'https' ? 443 : 80;

        return $scheme.'://'.$formattedHost.($port === $defaultPort ? '' : ':'.$port);
    }

    /** @return list<string> */
    private function configuredOrigins(): array
    {
        $origins = [];

        foreach ($this->configuredList('turnstile.network.relay_allowed_origins') as $origin) {
            try {
                $parts = $this->parseAuthority($origin, true);
                $origins[] = $this->origin($parts['scheme'], $parts['host'], $parts['port']);
            } catch (InvalidArgumentException) {
                continue;
            }
        }

        return array_values(array_unique($origins));
    }

    private function portAllowed(int $port, string $key): bool
    {
        $ports = array_map('intval', $this->configuredList($key));

        return in_array($port, $ports, true);
    }

    private function inAnyCidr(string $ip, array $cidrs): bool
    {
        return $cidrs !== [] && IpUtils::checkIp($this->policyIp($ip), $cidrs);
    }

    private function isAlwaysBlocked(string $ip): bool
    {
        return IpUtils::checkIp($this->policyIp($ip), self::ALWAYS_BLOCKED);
    }

    private function isLoopback(string $ip): bool
    {
        return IpUtils::checkIp($this->policyIp($ip), ['127.0.0.0/8', '::1/128']);
    }

    private function policyIp(string $ip): string
    {
        if (preg_match('/\A::ffff:(\d{1,3}(?:\.\d{1,3}){3})\z/i', trim($ip, '[]'), $match) === 1) {
            return $match[1];
        }

        return trim($ip, '[]');
    }

    private function configuredList(string $key): array
    {
        return array_values(array_filter(array_map('trim', (array) config($key, []))));
    }
}
