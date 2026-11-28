<?php

namespace App\Support;

use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\IpUtils;

/**
 * The address a request came from.
 *
 * Every node sits behind Cloudflare, so REMOTE_ADDR is a Cloudflare edge and the
 * visitor's address arrives in CF-Connecting-IP. The origin also answers direct
 * requests, where anyone can send that header, so it is read only when
 * REMOTE_ADDR is inside Cloudflare's published ranges. Cloudflare sets
 * CF-Connecting-IP itself on every request it relays. X-Forwarded-For is never
 * read from Cloudflare: it appends to whatever the visitor sent.
 *
 * Those ranges carry every Cloudflare customer's traffic, not only ours. A Worker
 * can send a request through its own zone to our origin with any
 * CF-Connecting-IP it likes (Cloudflare copies it from the x-real-ip the Worker
 * sets), so a request Cloudflare marks with CF-Worker counts as coming from the
 * edge. We run no Workers; putting one in front of the app means revisiting this.
 *
 * App\Http\Middleware\TrustProxies resolves this once per request and makes
 * $request->ip() return the same address.
 */
final class ClientIp
{
    public const SOURCE_CF_CONNECTING_IP = 'cf_connecting_ip';
    public const SOURCE_X_FORWARDED_FOR = 'x_forwarded_for';
    public const SOURCE_REMOTE_ADDR = 'remote_addr';

    public const PROXY_CLOUDFLARE = 'cloudflare';
    public const PROXY_CLOUDFLARE_WORKER = 'cloudflare_worker';
    public const PROXY_GENERIC = 'generic';
    public const PROXY_DIRECT = 'direct';

    private function __construct(
        public readonly ?string $address,
        public readonly ?string $source,
        public readonly string $proxyType,
        // The header as it arrived, for forensics. TrustProxies replaces it.
        public readonly ?string $forwardedFor,
    ) {}

    /**
     * The answer TrustProxies settled on for this request, or a fresh one for a
     * request that never went through it (a console command, a unit test).
     */
    public static function forRequest(Request $request): self
    {
        $resolved = $request->attributes->get(self::class);

        return $resolved instanceof self ? $resolved : self::resolve($request);
    }

    public static function resolve(Request $request): self
    {
        $forwardedFor = trim((string) $request->headers->get('X-Forwarded-For', ''));
        $forwardedFor = $forwardedFor !== '' ? $forwardedFor : null;

        $hop = self::normalize($request->server->get('REMOTE_ADDR'));
        if ($hop === null) {
            return new self(null, null, self::PROXY_DIRECT, $forwardedFor);
        }

        $cloudflareRanges = (bool) config('security.proxy.trust_cloudflare_headers', true)
            ? self::ranges(config('security.proxy.cloudflare_ranges'))
            : [];
        $trustAll = (bool) config('security.proxy.trust_all', false);
        $ownProxies = self::ranges(config('security.proxy.trusted_proxies'));

        // Step back through X-Forwarded-For, newest entry first, only while the
        // current hop is one of our own proxies. Each entry was written by the hop
        // to its right, so it is only as trustworthy as that hop.
        $earlierHops = $forwardedFor === null ? [] : array_reverse(explode(',', $forwardedFor));
        $depth = 0;

        while (true) {
            $source = $depth === 0 ? self::SOURCE_REMOTE_ADDR : self::SOURCE_X_FORWARDED_FOR;

            if ($cloudflareRanges !== [] && IpUtils::checkIp($hop, $cloudflareRanges)) {
                if ($request->headers->has('CF-Worker')) {
                    return new self($hop, $source, self::PROXY_CLOUDFLARE_WORKER, $forwardedFor);
                }

                $visitor = self::normalize($request->headers->get('CF-Connecting-IP'));

                return $visitor !== null
                    ? new self($visitor, self::SOURCE_CF_CONNECTING_IP, self::PROXY_CLOUDFLARE, $forwardedFor)
                    : new self($hop, $source, self::PROXY_CLOUDFLARE, $forwardedFor);
            }

            $ownProxy = ($depth === 0 && $trustAll)
                || ($ownProxies !== [] && IpUtils::checkIp($hop, $ownProxies));

            // An entry that is not an address stops the walk: the proxy that wrote
            // it cannot be relied on, and everything further left is less so.
            $previous = $ownProxy && $earlierHops !== [] ? self::normalize(array_shift($earlierHops)) : null;

            if ($previous === null) {
                return new self($hop, $source, $depth === 0 ? self::PROXY_DIRECT : self::PROXY_GENERIC, $forwardedFor);
            }

            $hop = $previous;
            $depth++;
        }
    }

    /**
     * True when Cloudflare relayed the request for a visitor, so its CF-* headers
     * can be believed. Not for a request a Worker sent.
     */
    public function viaCloudflare(): bool
    {
        return $this->proxyType === self::PROXY_CLOUDFLARE;
    }

    /**
     * @return list<string>
     */
    private static function ranges(mixed $configured): array
    {
        if (! is_array($configured)) {
            return [];
        }

        return array_values(array_filter(
            array_map(static fn ($range): string => is_string($range) ? trim($range) : '', $configured),
            static fn (string $range): bool => $range !== '',
        ));
    }

    /**
     * A bare IP address, or null. X-Forwarded-For entries can carry a port
     * ("203.0.113.9:4711", "[2001:db8::1]:443"), and a dual-stack listener
     * reports an IPv4 peer as "::ffff:203.0.113.9", which no IPv4 range matches.
     */
    private static function normalize(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $value = trim($value);

        if (str_starts_with($value, '[') && ($end = strpos($value, ']')) !== false) {
            $value = substr($value, 1, $end - 1);
        } elseif (substr_count($value, ':') === 1 && str_contains($value, '.')) {
            $value = strstr($value, ':', true);
        }

        if (filter_var($value, FILTER_VALIDATE_IP) === false) {
            return null;
        }

        $mapped = stripos($value, '::ffff:') === 0 ? substr($value, 7) : null;

        return $mapped !== null && filter_var($mapped, FILTER_VALIDATE_IP, FILTER_FLAG_IPV4) !== false
            ? $mapped
            : $value;
    }
}
