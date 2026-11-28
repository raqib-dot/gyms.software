<?php

namespace App\Support\MemberPortal;

use App\Models\Gym;

/**
 * Absolute member-portal links for emails sent from jobs and webhooks, where
 * there is no request to borrow a host from. A gym's portal lives on its own
 * host (custom domain once live, or subdomain/slug under the platform base domain), so
 * a plain url() would point members at the admin node.
 */
class MemberPortalUrl
{
    public static function billing(Gym $gym): string
    {
        return self::path($gym, '/member/billing');
    }

    public static function login(Gym $gym): string
    {
        return self::path($gym, '/member/login');
    }

    public static function path(Gym $gym, string $path): string
    {
        $path = '/' . ltrim($path, '/');
        $host = self::tenantHost($gym);

        if ($host !== null) {
            return 'https://' . $host . $path;
        }

        return url($path);
    }

    public static function tenantHost(Gym $gym): ?string
    {
        // Only once it is live: see Gym::liveCustomDomain().
        $customDomain = self::normalizeHost($gym->liveCustomDomain());
        if ($customDomain !== '') {
            return $customDomain;
        }

        $baseDomain = self::normalizeHost((string) config('cluster.cloudflare.base_domain', 'gyms.software'));
        if ($baseDomain === '') {
            return null;
        }

        $subdomain = self::normalizeHost((string) ($gym->subdomain ?? ''));
        if ($subdomain !== '') {
            return $subdomain . '.' . $baseDomain;
        }

        $slug = self::normalizeHost((string) ($gym->slug ?? ''));
        if ($slug !== '') {
            return $slug . '.' . $baseDomain;
        }

        return null;
    }

    private static function normalizeHost(string $value): string
    {
        $value = strtolower(trim($value));
        if ($value === '') {
            return '';
        }

        $value = preg_replace('#^https?://#i', '', $value) ?? $value;
        $value = trim($value, "/ \t\n\r\0\x0B");

        return preg_replace('#[^a-z0-9.\-]#', '', $value) ?? '';
    }
}
