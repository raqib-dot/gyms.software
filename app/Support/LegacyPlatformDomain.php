<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * The domains the platform used to run on (cluster.legacy_base_domains, e.g.
 * gym.software after the move to gyms.software).
 *
 * TenantHostResolver treats <gym>.<legacy domain> as that gym and the legacy
 * apex as the platform, and CanonicalHostRedirect sends browser page visits on
 * to the current domain. Requests that cannot follow a redirect are served
 * where they landed instead: see servesInPlace().
 */
final class LegacyPlatformDomain
{
    /**
     * @return list<string>
     */
    public static function domains(): array
    {
        $current = strtolower(trim((string) config('cluster.cloudflare.base_domain', ''), '.'));

        return array_values(array_filter(
            (array) config('cluster.legacy_base_domains', []),
            static fn ($domain): bool => is_string($domain) && $domain !== '' && $domain !== $current
        ));
    }

    /**
     * The legacy domain a host belongs to (apex, www or any subdomain), or null.
     */
    public static function domainOf(string $host): ?string
    {
        $host = strtolower(trim($host, '.'));

        foreach (self::domains() as $domain) {
            if ($host === $domain || str_ends_with($host, '.'.$domain)) {
                return $domain;
            }
        }

        return null;
    }

    /**
     * Whether the host is a legacy apex, or www in front of one.
     */
    public static function isApex(string $host): bool
    {
        $host = strtolower(trim($host, '.'));
        $domain = self::domainOf($host);

        return $domain !== null && ($host === $domain || $host === 'www.'.$domain);
    }

    /**
     * Requests on a legacy host that are answered there rather than
     * redirected: anything other than GET/HEAD (webhooks and form posts, which
     * would lose their body or are never retried at the new address) and the
     * kiosk app's /api/* calls, which use the address the tablet was linked to.
     */
    public static function servesInPlace(Request $request): bool
    {
        if (! in_array($request->getMethod(), ['GET', 'HEAD'], true)) {
            return true;
        }

        return $request->is('api', 'api/*');
    }
}
